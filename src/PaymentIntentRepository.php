<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;
use RuntimeException;

/**
 * Saves one cart's Payment request as a durable intent before calling the Public API. The intent keeps
 * its Idempotency-Key, TLY Store and exact request (canonical fields plus `client_ref`) for life, so a
 * lost creation response is recovered by replaying it. State is `creating` until a Payment ID is
 * bound, `bound` afterwards, or `failed` after a definitive rejection. A cart binds exactly one
 * Payment: a changed amount, currency or Store fails closed. An intent stores the checkout Origin
 * and return URL of its request (a hosted one stores an empty Origin, and no return URL when it was
 * saved before hosted requests had one), so it keeps the mode and return page it was created with.
 * The source decimals the amount was computed with are kept beside it, so the Payment is checked
 * against its own source after the Store's pricing currency changes. The last applied Payment status
 * and version are recorded on the intent.
 */
final class PaymentIntentRepository
{
    private const COLUMNS = '`id_shop`, `id_cart`, `store_id`, `order_ref`, `currency`, `amount_raw`, `decimals`,'
        . ' `checkout_origin`, `return_url`, `client_ref`, `idempotency_key`, `request_hash`, `payment_id`,'
        . ' `state`, `last_err`, `status`, `status_version`, `created_at`, `updated_at`';
    public const STATUSES = [
        'open', 'partially_paid', 'paid', 'overpaid', 'expired', 'cancelled', 'review_required',
    ];

    public function install(): bool
    {
        return \Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'tlypay_payment_intent` ('
            . '`id_shop` INT UNSIGNED NOT NULL,'
            . '`id_cart` INT UNSIGNED NOT NULL,'
            . '`store_id` CHAR(18) NOT NULL,'
            . '`order_ref` VARCHAR(64) NOT NULL,'
            . '`currency` CHAR(3) NOT NULL,'
            . '`amount_raw` VARCHAR(78) NOT NULL,'
            . '`decimals` TINYINT UNSIGNED NOT NULL,'
            . '`checkout_origin` VARCHAR(512) NOT NULL,'
            . '`return_url` VARCHAR(2048) NULL,'
            . '`client_ref` CHAR(23) NULL,'
            . '`idempotency_key` CHAR(32) NOT NULL,'
            . '`request_hash` CHAR(64) NOT NULL,'
            . '`payment_id` CHAR(22) NULL,'
            . "`state` VARCHAR(16) NOT NULL DEFAULT 'creating',"
            . '`last_err` VARCHAR(64) NULL,'
            . '`status` VARCHAR(32) NULL,'
            . '`status_version` INT UNSIGNED NULL,'
            . '`retry_after` BIGINT UNSIGNED NOT NULL DEFAULT 0,'
            . '`next_poll` BIGINT UNSIGNED NOT NULL DEFAULT 0,'
            . '`created_at` DATETIME NOT NULL,'
            . '`updated_at` DATETIME NULL,'
            . 'PRIMARY KEY (`id_shop`, `id_cart`),'
            . 'UNIQUE KEY `uniq_tlypay_order_ref` (`order_ref`),'
            . 'UNIQUE KEY `uniq_tlypay_payment_id` (`payment_id`),'
            . 'KEY `idx_tlypay_poll` (`id_shop`, `state`, `next_poll`),'
            . 'KEY `idx_tlypay_intent_state` (`state`, `created_at`)'
            . ') ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
    }

    /** @return array<string, mixed>|null */
    public function get(int $shopId, int $cartId): ?array
    {
        if ($shopId < 1 || $cartId < 1) {
            throw new InvalidArgumentException('A concrete shop and cart are required');
        }
        $rows = \Db::getInstance()->executeS('SELECT ' . self::COLUMNS . ' FROM `' . _DB_PREFIX_
            . 'tlypay_payment_intent` WHERE `id_shop` = ' . $shopId . ' AND `id_cart` = ' . $cartId, true, false);
        if (!is_array($rows)) {
            throw new RuntimeException('Payment intents could not be read');
        }
        return $rows === [] ? null : self::intent($rows[0], $shopId, $cartId);
    }

    /** @return array<string, mixed>|null The shop's intent bound to one Payment. */
    public function getByPayment(int $shopId, string $paymentId): ?array
    {
        if ($shopId < 1 || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('A concrete shop and Payment are required');
        }
        $rows = $this->select('`id_shop` = ' . $shopId . " AND `payment_id` = '" . $paymentId . "'");
        return $rows[0] ?? null;
    }

    /** @return list<array<string, mixed>> Creating intents of one TLY Store and Order reference, newest first. */
    public function creating(int $shopId, string $storeId, string $orderRef): array
    {
        if ($shopId < 1 || preg_match('/\As[0-9a-z]{16}t\z/D', $storeId) !== 1
            || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $orderRef) !== 1) {
            return [];
        }
        return $this->select('`id_shop` = ' . $shopId . " AND `store_id` = '" . $storeId
            . "' AND `order_ref` = '" . $orderRef . "' AND `state` = 'creating' ORDER BY `created_at` DESC");
    }

    /**
     * @return list<array<string, mixed>> Creating intents of a shop saved at or before `$before`,
     *   least recently attempted first, so intents that keep failing do not hold back the others.
     */
    public function due(int $shopId, string $before, int $limit): array
    {
        return $this->dueAt($shopId, $before, $limit, time());
    }

    public function dueAt(int $shopId, string $before, int $limit, int $now): array
    {
        if ($shopId < 1 || $limit < 1
            || preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $before) !== 1) {
            throw new InvalidArgumentException('Invalid Payment recovery batch');
        }
        return $this->select('`id_shop` = ' . $shopId . " AND `state` = 'creating' AND `created_at` <= '"
            . $before . "' AND `retry_after` <= " . $now . ' ORDER BY COALESCE(`updated_at`, `created_at`), `id_cart` LIMIT ' . $limit);
    }

    /** The wait belongs to the intent, shared by all automatic recovery paths. */
    public function defer(array $intent, int $until): void
    {
        if (!\Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'tlypay_payment_intent` SET `retry_after` = '
            . $until . ' WHERE `id_shop` = ' . (int) $intent['shop_id'] . ' AND `id_cart` = ' . (int) $intent['cart_id']
            . ' AND `retry_after` < ' . $until)) {
            throw new RuntimeException('Payment retry could not be deferred');
        }
    }

    public function waiting(array $intent, int $now): bool
    {
        return (int) \Db::getInstance()->getValue('SELECT `retry_after` FROM `' . _DB_PREFIX_
            . 'tlypay_payment_intent` WHERE `id_shop` = ' . (int) $intent['shop_id'] . ' AND `id_cart` = '
            . (int) $intent['cart_id'], false) > $now;
    }

    /** Status changes anchor the late-funds window. Checks never move that anchor. */
    public function pollDue(int $shopId, int $now, int $limit): iterable
    {
        $where = '`id_shop` = ' . $shopId . " AND `state` = 'bound' AND `retry_after` <= " . $now
            . ' AND `next_poll` <= ' . $now;
        $cancelled = HostOrders::stateId('cancelled');
        $rows = $this->select($where . " AND (`created_at` <= '" . gmdate('Y-m-d H:i:s', $now - 300)
            . "' OR `id_cart` IN (SELECT `id_cart` FROM `" . _DB_PREFIX_ . 'orders` WHERE `current_state` = ' . $cancelled . '))'
            . " AND (`status` IS NULL OR `status` IN ('open','partially_paid','review_required')"
            . " OR `updated_at` >= '" . gmdate('Y-m-d H:i:s', $now - 7 * 86400) . "')"
            . ' ORDER BY `next_poll`, `created_at`, `id_cart` LIMIT ' . $limit);
        $db = \Db::getInstance();
        foreach ($rows as $intent) {
            $closed = in_array($intent['status'], ['expired', 'cancelled', 'paid', 'overpaid'], true);
            $age = $now - strtotime(($intent['updated_at'] ?? $intent['created_at']) . ' UTC');
            $delay = $closed ? min(86400, max(3600, intdiv($age, 4))) : 300;
            if ($db->execute('UPDATE `' . _DB_PREFIX_ . 'tlypay_payment_intent` SET `next_poll` = '
                . ($now + $delay) . ' WHERE ' . $where . ' AND `id_cart` = ' . $intent['cart_id'])
                && $db->Affected_Rows() === 1) {
                yield $intent;
            }
        }
    }

    /**
     * One page of the shop's intents for the Orders view, newest first, with the first PrestaShop
     * order of the cart when one exists.
     * @param list<string> $buckets Status buckets (see `bucket()`); empty for every intent.
     * @return list<array<string, mixed>>
     */
    public function page(int $shopId, array $buckets, int $page, int $perPage): array
    {
        if ($shopId < 1 || $page < 1 || $perPage < 1) {
            throw new InvalidArgumentException('Invalid Orders page');
        }
        $where = 'i.`id_shop` = ' . $shopId . self::bucketCondition($buckets);
        $rows = \Db::getInstance()->executeS('SELECT i.`id_cart`, o.`id_order`, o.`reference` FROM `' . _DB_PREFIX_
            . 'tlypay_payment_intent` i LEFT JOIN (SELECT `id_cart`, MIN(`id_order`) AS `id_order`,'
            . ' MIN(`reference`) AS `reference` FROM `' . _DB_PREFIX_ . 'orders` GROUP BY `id_cart`) o'
            . ' ON o.`id_cart` = i.`id_cart` WHERE ' . $where . ' ORDER BY i.`created_at` DESC, i.`id_cart` DESC'
            . ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage), true, false);
        if (!is_array($rows)) {
            throw new RuntimeException('Payment intents could not be read');
        }
        $result = [];
        foreach ($rows as $row) {
            $intent = $this->get($shopId, (int) ($row['id_cart'] ?? 0));
            if ($intent === null) {
                continue;
            }
            $intent['id_order'] = isset($row['id_order']) ? (int) $row['id_order'] : null;
            $intent['order_reference'] = is_string($row['reference'] ?? null) ? $row['reference'] : null;
            $result[] = $intent;
        }
        return $result;
    }

    /** @return array<string, int> Intents of the shop per status bucket. */
    public function countByBucket(int $shopId): array
    {
        $rows = \Db::getInstance()->executeS('SELECT `state`, `status`, `last_err`, COUNT(*) AS `total` FROM `' . _DB_PREFIX_
            . 'tlypay_payment_intent` WHERE `id_shop` = ' . $shopId . ' GROUP BY `state`, `status`, `last_err`', true, false);
        if (!is_array($rows)) {
            throw new RuntimeException('Payment intents could not be counted');
        }
        $counts = [];
        foreach ($rows as $row) {
            $bucket = $row['last_err'] === 'manual_review' ? 'review_required' : self::bucket((string) $row['state'], $row['status'] ?? null);
            $counts[$bucket] = ($counts[$bucket] ?? 0) + (int) $row['total'];
        }
        return $counts;
    }

    /** The Orders view bucket of an intent: `creating` until bound, else its applied status (`open` before any). */
    public static function bucket(string $state, ?string $status): string
    {
        return $state === 'bound' ? ($status ?? 'open') : 'creating';
    }

    /** @param list<string> $buckets */
    private static function bucketCondition(array $buckets): string
    {
        if ($buckets === []) {
            return '';
        }
        $parts = [];
        foreach ($buckets as $bucket) {
            if ($bucket === 'creating') {
                $parts[] = "i.`state` <> 'bound'";
            } elseif ($bucket === 'open') {
                $parts[] = "(i.`state` = 'bound' AND (i.`status` IS NULL OR i.`status` = 'open'))";
            } elseif (in_array($bucket, self::STATUSES, true)) {
                $parts[] = "(i.`state` = 'bound' AND i.`status` = '" . $bucket . "')";
            } else {
                throw new InvalidArgumentException('Invalid Orders filter');
            }
        }
        $normal = "(COALESCE(i.`last_err`, '') <> 'manual_review' AND (" . implode(' OR ', $parts) . '))';
        $held = in_array('review_required', $buckets, true) ? " OR i.`last_err` = 'manual_review'" : '';
        return ' AND (' . $normal . $held . ')';
    }

    /**
     * Saves the cart's intent with a fresh key once and returns it on every retry with the same
     * request. A retry keeps the first Order reference and checkout mode; a changed amount, currency,
     * decimals or Store is rejected.
     *
     * @param int $decimals The Store source decimals `$amountRaw` is expressed in.
     * @param string $checkoutOrigin The shop Origin of an embedded intent, '' for a hosted one.
     * @return array<string, mixed>
     */
    public function reserve(
        int $shopId,
        int $cartId,
        string $storeId,
        string $candidateOrderRef,
        string $currency,
        string $amountRaw,
        int $decimals,
        string $checkoutOrigin,
        string $clientRef,
        ?string $returnUrl = null
    ): array {
        if ($shopId < 1 || $cartId < 1 || $decimals < 0 || $decimals > 18
            || preg_match('/\As[0-9a-z]{16}t\z/D', $storeId) !== 1
            || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $candidateOrderRef) !== 1) {
            throw new InvalidArgumentException('Invalid Payment intent');
        }
        // Validates the outbound body, including this installation's client_ref, before saving it.
        PublicApiClient::paymentRequestJson($candidateOrderRef, $currency, $amountRaw, $checkoutOrigin, $clientRef, $returnUrl);
        $request = PublicApiClient::paymentRequestJson($candidateOrderRef, $currency, $amountRaw, $checkoutOrigin, null, $returnUrl);
        if (!\Db::getInstance()->execute(
            'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'tlypay_payment_intent`'
            . ' (`id_shop`, `id_cart`, `store_id`, `order_ref`, `currency`, `amount_raw`, `decimals`,'
            . ' `checkout_origin`, `return_url`, `client_ref`, `idempotency_key`, `request_hash`, `state`, `created_at`)'
            . ' VALUES (' . $shopId . ', ' . $cartId . ", '" . $storeId . "', '" . $candidateOrderRef
            . "', '" . $currency . "', '" . $amountRaw . "', " . $decimals . ", '" . pSQL($checkoutOrigin) . "', "
            . ($returnUrl === null ? 'NULL' : "'" . pSQL($returnUrl) . "'") . ", '" . $clientRef
            . "', '" . bin2hex(random_bytes(16)) . "', '" . hash('sha256', $request) . "', 'creating', '"
            . gmdate('Y-m-d H:i:s') . "')"
        )) {
            throw new RuntimeException('Payment intent could not be saved');
        }
        $saved = $this->get($shopId, $cartId);
        if ($saved === null || $saved['store_id'] !== $storeId
            || $saved['currency'] !== $currency || $saved['amount_raw'] !== $amountRaw
            || $saved['decimals'] !== $decimals) {
            throw new RuntimeException('Cart Payment intent conflicts with current checkout');
        }
        return $saved;
    }

    /**
     * Binds the Payment ID returned for the intent's key. A different saved Payment ID is an integrity
     * error and is never overwritten.
     *
     * @param array<string, mixed> $intent
     */
    public function bind(array $intent, string $paymentId): void
    {
        if (preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Invalid Payment association');
        }
        if (!\Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . "tlypay_payment_intent` SET `retry_after` = 0, `payment_id` = '"
            . $paymentId . "', `state` = 'bound', `last_err` = NULL, `updated_at` = '" . gmdate('Y-m-d H:i:s')
            . "' WHERE `id_shop` = " . (int) $intent['shop_id'] . ' AND `id_cart` = ' . (int) $intent['cart_id']
            . " AND `idempotency_key` = '" . $intent['key'] . "' AND `payment_id` IS NULL")) {
            throw new RuntimeException('Payment association could not be saved');
        }
        $stored = $this->get((int) $intent['shop_id'], (int) $intent['cart_id']);
        if ($stored === null || $stored['payment_id'] !== $paymentId) {
            throw new RuntimeException('Payment association conflicts with another Payment');
        }
    }

    /**
     * Records the authoritative Payment status this shop applied. Only a newer version is recorded.
     * @param array<string, mixed> $intent
     */
    public function applied(array $intent, string $status, int $version): bool
    {
        return $this->recordStatus($intent, $status, $version, false);
    }

    /** Persist review independently from the authoritative status. */
    public function recordStatus(array $intent, string $status, int $version, bool $review): bool
    {
        if (!in_array($status, self::STATUSES, true) || $version < 1 || $intent['payment_id'] === null) {
            throw new InvalidArgumentException('Invalid applied Payment status');
        }
        $db = \Db::getInstance();
        $expiry = $status === 'expired' ? " OR (`status` = 'open' AND `status_version` = " . $version . ')' : '';
        $marker = $review ? "`last_err` = 'manual_review', " : '';
        if (!$db->execute('UPDATE `' . _DB_PREFIX_ . "tlypay_payment_intent` SET " . $marker . "`status` = '" . $status
            . "', `status_version` = " . $version . ", `updated_at` = '" . gmdate('Y-m-d H:i:s')
            . "' WHERE `id_shop` = " . (int) $intent['shop_id'] . ' AND `id_cart` = ' . (int) $intent['cart_id']
            . " AND `payment_id` = '" . $intent['payment_id'] . "' AND (`status_version` IS NULL OR `status_version` < "
            . $version . $expiry . ')')) {
            throw new RuntimeException('Applied Payment status could not be saved');
        }
        $stored = $this->get((int) $intent['shop_id'], (int) $intent['cart_id']);
        return $stored !== null && $stored['status'] === $status && $stored['status_version'] === $version;
    }

    /** Marks a creating intent failed for good. @param array<string, mixed> $intent */
    public function fail(array $intent, string $err): void
    {
        $this->note($intent, 'creating', 'failed', $err);
    }

    /** Records why a recovery attempt left the intent creating. @param array<string, mixed> $intent */
    public function attempted(array $intent, string $err): void
    {
        $this->note($intent, 'creating', 'creating', $err);
    }

    /**
     * A buyer retry sends a rejected intent once more with the same key and body, because TLY Pay
     * saved nothing for it; it is creating again until that outcome is known.
     *
     * @param array<string, mixed> $intent @return array<string, mixed>
     */
    public function reopen(array $intent): array
    {
        $this->note($intent, 'failed', 'creating', null);
        return ['state' => 'creating', 'last_err' => null] + $intent;
    }

    /** @param array<string, mixed> $intent */
    private function note(array $intent, string $from, string $to, ?string $err): void
    {
        if ($err !== null && preg_match('/\A[a-z_]{1,64}\z/D', $err) !== 1) {
            throw new InvalidArgumentException('Invalid Payment intent error');
        }
        if (!\Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . "tlypay_payment_intent` SET `state` = '"
            . $to . "', `last_err` = " . ($err === null ? 'NULL' : "'" . $err . "'") . ", `updated_at` = '"
            . gmdate('Y-m-d H:i:s') . "' WHERE `id_shop` = " . (int) $intent['shop_id'] . ' AND `id_cart` = '
            . (int) $intent['cart_id'] . " AND `idempotency_key` = '" . $intent['key'] . "' AND `state` = '"
            . $from . "'")) {
            throw new RuntimeException('Payment intent could not be updated');
        }
    }

    /** @return list<array<string, mixed>> */
    private function select(string $where): array
    {
        $rows = \Db::getInstance()->executeS('SELECT ' . self::COLUMNS . ' FROM `' . _DB_PREFIX_
            . 'tlypay_payment_intent` WHERE ' . $where, true, false);
        if (!is_array($rows)) {
            throw new RuntimeException('Payment intents could not be read');
        }
        return array_map(static fn (mixed $row): array => self::intent($row,
            (int) ($row['id_shop'] ?? 0), (int) ($row['id_cart'] ?? 0)), $rows);
    }

    /** @return array<string, mixed> */
    private static function intent(mixed $row, int $shopId, int $cartId): array
    {
        if (!is_array($row) || $shopId < 1 || $cartId < 1
            || (int) ($row['id_shop'] ?? 0) !== $shopId
            || (int) ($row['id_cart'] ?? 0) !== $cartId
            || !is_string($row['store_id'] ?? null)
            || preg_match('/\As[0-9a-z]{16}t\z/D', $row['store_id']) !== 1
            || !is_string($row['order_ref'] ?? null)
            || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $row['order_ref']) !== 1
            || !is_string($row['currency'] ?? null)
            || !is_string($row['amount_raw'] ?? null)
            || filter_var($row['decimals'] ?? null, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0, 'max_range' => 18]]) === false
            || !is_string($row['checkout_origin'] ?? null)
            || !array_key_exists('return_url', $row)
            || ($row['return_url'] !== null && !is_string($row['return_url']))
            || !array_key_exists('client_ref', $row)
            || ($row['client_ref'] !== null && !is_string($row['client_ref']))
            || !is_string($row['idempotency_key'] ?? null)
            || preg_match('/\A[0-9a-f]{32}\z/D', $row['idempotency_key']) !== 1
            || !is_string($row['request_hash'] ?? null)
            || preg_match('/\A[0-9a-f]{64}\z/D', $row['request_hash']) !== 1
            || !array_key_exists('payment_id', $row)
            || ($row['payment_id'] !== null && (!is_string($row['payment_id'])
                || preg_match('/\Ac[0-9a-z]{20}o\z/D', $row['payment_id']) !== 1))
            || !in_array($row['state'] ?? null, ['creating', 'bound', 'failed'], true)
            || ($row['state'] === 'bound') !== ($row['payment_id'] !== null)
            || !array_key_exists('last_err', $row)
            || ($row['last_err'] !== null && !is_string($row['last_err']))
            || !array_key_exists('status', $row)
            || ($row['status'] !== null && !in_array($row['status'], self::STATUSES, true))
            || !array_key_exists('status_version', $row)
            || ($row['status'] === null) !== ($row['status_version'] === null)
            || !is_string($row['created_at'] ?? null)) {
            throw new RuntimeException('Stored Payment intent is invalid');
        }
        try {
            $requestJson = PublicApiClient::paymentRequestJson(
                $row['order_ref'], $row['currency'], $row['amount_raw'], $row['checkout_origin'], null, $row['return_url']
            );
            PublicApiClient::paymentRequestJson($row['order_ref'], $row['currency'], $row['amount_raw'],
                $row['checkout_origin'], $row['client_ref'], $row['return_url']);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Stored Payment intent is invalid', 0, $e);
        }
        if (!hash_equals($row['request_hash'], hash('sha256', $requestJson))) {
            throw new RuntimeException('Stored Payment intent changed');
        }
        return [
            'shop_id' => $shopId,
            'cart_id' => $cartId,
            'store_id' => $row['store_id'],
            'order_ref' => $row['order_ref'],
            'currency' => $row['currency'],
            'amount_raw' => $row['amount_raw'],
            'decimals' => (int) $row['decimals'],
            'checkout_origin' => $row['checkout_origin'],
            'return_url' => $row['return_url'],
            'client_ref' => $row['client_ref'],
            'key' => $row['idempotency_key'],
            'request_hash' => $row['request_hash'],
            'payment_id' => $row['payment_id'],
            'state' => $row['state'],
            'last_err' => $row['last_err'],
            'status' => $row['status'],
            'status_version' => $row['status_version'] === null ? null : (int) $row['status_version'],
            'created_at' => $row['created_at'],
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }
}
