<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;
use RuntimeException;

/**
 * Decides whether a verified Event belongs to this installation, then deduplicates it after
 * matching its shop/cart Payment intent. Every active Endpoint of the TLY Store receives every
 * Payment's Events, so Events of other installations or unknown Payments are acknowledged unsaved.
 * An Event of this installation whose Payment is unknown is reported as `no_intent`; the intake
 * service then replays the creating intents of its Order reference before acknowledging it.
 * An own Event whose Payment differs from the frozen cart (Store, Order reference, source currency,
 * amount or decimals, all as saved with the intent, so a later change of the Store's pricing currency
 * does not affect Payments created before it) can never match later, so it is saved once in the
 * terminal `review` state with the `payment_association_mismatch` diagnostic instead of being
 * retried. An Event ID saved with other content is a permanent anomaly too: the saved Event is kept
 * and the new one is reported as `event_id_conflict` for the log.
 */
final class WebhookEventRepository
{
    /** Diagnostic of an own Event whose Payment permanently differs from its frozen cart. */
    public const ASSOCIATION_MISMATCH = 'payment_association_mismatch';
    /** Reason of an Event whose ID is saved with other content; it is logged and acknowledged unsaved. */
    public const EVENT_CONFLICT = 'event_id_conflict';

    public function install(): bool
    {
        return \Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'tlypay_webhook_event` ('
            . '`id_event` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,'
            . '`id_shop` INT UNSIGNED NOT NULL,'
            . '`id_cart` INT UNSIGNED NOT NULL,'
            . '`event_id` CHAR(22) NOT NULL,'
            . '`payment_id` CHAR(22) NOT NULL,'
            . '`body_digest` CHAR(64) NOT NULL,'
            . '`signed_version` BIGINT UNSIGNED NOT NULL,'
            . '`signed_status` VARCHAR(32) NOT NULL,'
            . '`processing_state` VARCHAR(32) NOT NULL,'
            . '`retry_count` INT UNSIGNED NOT NULL DEFAULT 0,'
            . '`next_retry_at` DATETIME NULL,'
            . '`outcome` VARCHAR(32) NULL,'
            . '`diag_code` VARCHAR(64) NULL,'
            . '`received_at` DATETIME NOT NULL,'
            . '`updated_at` DATETIME NULL,'
            . 'PRIMARY KEY (`id_event`),'
            . 'UNIQUE KEY `uniq_tlypay_shop_event` (`id_shop`, `event_id`),'
            . 'KEY `idx_tlypay_cart_event` (`id_shop`, `id_cart`),'
            . 'KEY `idx_tlypay_retry` (`processing_state`, `next_retry_at`)'
            . ') ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
    }

    /**
     * @param array<string, mixed> $event
     * @param ?string $clientRef This installation's saved reference, null before its first Payment.
     * @return array{event_id: string, cart_id: int, state: string, reason?: string}
     *   `state` is `ignored` with a `reason` when the Event is acknowledged without saving it, and
     *   `review` with the mismatch `reason` when it was saved for review.
     */
    public function receive(int $shopId, StoreView $store, array $event, string $raw,
        ?string $clientRef): array
    {
        $eventId = $event['event_id'] ?? null;
        $data = $event['data'] ?? null;
        if ($shopId < 1 || !is_string($eventId)
            || preg_match('/\Ae[0-9a-z]{20}v\z/D', $eventId) !== 1
            || !is_array($data) || $raw === '' || strlen($raw) > 65536
            || json_decode($raw, true) !== $event) {
            throw new InvalidArgumentException('Verified Webhook Event is invalid');
        }
        $paymentId = $data['payment_id'] ?? null;
        if (!is_string($paymentId) || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Verified Webhook Payment is invalid');
        }
        $eventRef = $data['client_ref'] ?? null;
        if ($eventRef !== null && $eventRef !== $clientRef) {
            return self::ignored($eventId, 'foreign');
        }
        $intent = \Db::getInstance()->getRow(
            'SELECT `id_cart`, `store_id`, `order_ref`, `currency`, `amount_raw`, `decimals`'
            . ' FROM `' . _DB_PREFIX_ . 'tlypay_payment_intent` WHERE `id_shop` = ' . $shopId
            . " AND `payment_id` = '" . pSQL($paymentId) . "'",
            false
        );
        if ($intent === false || $intent === null) {
            return self::ignored($eventId, $eventRef === null ? 'unknown_payment' : 'no_intent');
        }
        WebhookVerifier::payment($event);
        $cartId = (int) ($intent['id_cart'] ?? 0);
        if ($cartId < 1) {
            throw new RuntimeException('Webhook Payment intent is invalid');
        }
        $source = $data['source_amount'];
        $state = ($intent['store_id'] ?? null) === $store->storeId
            && ($intent['order_ref'] ?? null) === $data['order_ref']
            && $source['currency'] === ($intent['currency'] ?? null)
            && $source['amount_raw'] === ($intent['amount_raw'] ?? null)
            && $source['decimals'] === filter_var($intent['decimals'] ?? null, FILTER_VALIDATE_INT) ? 'pending' : 'review';
        $diag = $state === 'review' ? "'" . self::ASSOCIATION_MISMATCH . "'" : 'NULL';
        $digest = hash('sha256', $raw);
        if (!\Db::getInstance()->execute(
            'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'tlypay_webhook_event`'
            . ' (`id_shop`, `id_cart`, `event_id`, `payment_id`, `body_digest`,'
            . ' `signed_version`, `signed_status`, `processing_state`, `diag_code`, `received_at`) VALUES ('
            . $shopId . ', ' . $cartId . ", '" . $eventId . "', '" . $paymentId
            . "', '" . $digest . "', '" . $data['status_version']
            . "', '" . pSQL($data['status'])
            . "', '" . $state . "', " . $diag . ', UTC_TIMESTAMP())'
        )) {
            throw new RuntimeException('Webhook Event could not be saved');
        }
        $saved = \Db::getInstance()->getRow(
            'SELECT `id_cart`, `payment_id`, `body_digest`, `signed_version`, `signed_status`, `processing_state`'
            . ' FROM `' . _DB_PREFIX_ . 'tlypay_webhook_event` WHERE `id_shop` = ' . $shopId
            . " AND `event_id` = '" . $eventId . "'",
            false
        );
        if (!is_array($saved) || !in_array($saved['processing_state'] ?? null,
                ['pending', 'processing', 'succeeded', 'failed', 'review'], true)) {
            throw new RuntimeException('Webhook Event could not be read back');
        }
        if ((int) ($saved['id_cart'] ?? 0) !== $cartId
            || ($saved['payment_id'] ?? null) !== $paymentId
            || ($saved['body_digest'] ?? null) !== $digest
            || (int) ($saved['signed_version'] ?? 0) !== $data['status_version']
            || ($saved['signed_status'] ?? null) !== $data['status']) {
            return ['event_id' => $eventId, 'cart_id' => $cartId, 'state' => 'ignored',
                'reason' => self::EVENT_CONFLICT];
        }
        $result = ['event_id' => $eventId, 'cart_id' => $cartId, 'state' => $saved['processing_state']];
        return $saved['processing_state'] === 'review'
            ? $result + ['reason' => self::ASSOCIATION_MISMATCH] : $result;
    }

    /** Recover lost deliveries and failed jobs without retaining the original request body. */
    public function due(int $shop, int $now, int $limit): array
    {
        $rows = \Db::getInstance()->executeS('SELECT e.`id_cart`, e.`event_id`, e.`signed_status`, e.`signed_version`'
            . ' FROM `' . _DB_PREFIX_ . 'tlypay_webhook_event` e JOIN `' . _DB_PREFIX_
            . 'tlypay_payment_intent` i ON i.`id_shop` = e.`id_shop` AND i.`id_cart` = e.`id_cart`'
            . ' AND i.`payment_id` = e.`payment_id` WHERE e.`id_shop` = ' . $shop
            . " AND e.`processing_state` IN ('pending', 'failed') AND i.`retry_after` <= " . $now
            . " AND (e.`next_retry_at` IS NULL OR e.`next_retry_at` <= '" . gmdate('Y-m-d H:i:s', $now) . "')"
            . ' ORDER BY COALESCE(e.`next_retry_at`, e.`received_at`), e.`id_event` LIMIT ' . $limit, true, false);
        if (!is_array($rows)) {
            throw new RuntimeException('Webhook recovery batch could not be read');
        }
        return $rows;
    }

    public function postpone(int $shopId, string $eventId, int $until): void
    {
        if (!\Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . "tlypay_webhook_event` SET `next_retry_at` = '"
            . gmdate('Y-m-d H:i:s', $until) . "' WHERE `id_shop` = " . $shopId . " AND `event_id` = '" . pSQL($eventId)
            . "' AND `processing_state` IN ('pending', 'failed')")) {
            throw new RuntimeException('Webhook retry could not be scheduled');
        }
    }

    /** Records the processing outcome of a saved Event; a failure counts one retry. */
    public function finish(int $shopId, string $eventId, string $state, ?string $outcome): void
    {
        if (!in_array($state, ['succeeded', 'failed'], true)
            || ($outcome !== null && preg_match('/\A[a-z_]{1,32}\z/D', $outcome) !== 1)
            || preg_match('/\Ae[0-9a-z]{20}v\z/D', $eventId) !== 1) {
            throw new InvalidArgumentException('Invalid Webhook Event outcome');
        }
        if (!\Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . "tlypay_webhook_event` SET `processing_state` = '"
            . $state . "', `outcome` = " . ($outcome === null ? 'NULL' : "'" . $outcome . "'")
            . ($state === 'failed' ? ', `retry_count` = `retry_count` + 1' : '')
            . ', `updated_at` = UTC_TIMESTAMP() WHERE `id_shop` = ' . $shopId . " AND `event_id` = '" . $eventId
            . "' AND `processing_state` IN ('pending', 'failed')")) {
            throw new RuntimeException('Webhook Event outcome could not be saved');
        }
    }

    /**
     * The notifications received for one Payment, newest signed version first.
     * @return list<array{event_id: string, signed_status: string, signed_version: int, processing_state: string, outcome: ?string, diag_code: ?string, received_at: string}>
     */
    public function history(int $shopId, string $paymentId): array
    {
        if ($shopId < 1 || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('A concrete shop and Payment are required');
        }
        $rows = \Db::getInstance()->executeS('SELECT `event_id`, `signed_status`, `signed_version`, `processing_state`,'
            . ' `outcome`, `diag_code`, `received_at` FROM `' . _DB_PREFIX_ . 'tlypay_webhook_event` WHERE `id_shop` = '
            . $shopId . " AND `payment_id` = '" . $paymentId . "' ORDER BY `signed_version` DESC, `id_event` DESC", true, false);
        if (!is_array($rows)) {
            throw new RuntimeException('Webhook Events could not be read');
        }
        return array_map(static fn(array $row): array => [
            'event_id' => (string) $row['event_id'],
            'signed_status' => (string) $row['signed_status'],
            'signed_version' => (int) $row['signed_version'],
            'processing_state' => (string) $row['processing_state'],
            'outcome' => is_string($row['outcome'] ?? null) ? $row['outcome'] : null,
            'diag_code' => is_string($row['diag_code'] ?? null) ? $row['diag_code'] : null,
            'received_at' => (string) $row['received_at'],
        ], $rows);
    }

    /** @return array{event_id: string, cart_id: int, state: string, reason: string} */
    private static function ignored(string $eventId, string $reason): array
    {
        return ['event_id' => $eventId, 'cart_id' => 0, 'state' => 'ignored', 'reason' => $reason];
    }
}
