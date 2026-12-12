<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Stores one verified connection per concrete shop without inheriting group or global credentials,
 * for the API Origin of the site in effect.
 * The record keeps the Store facts of the last check (`payments_ready`, `payment_assets`), whether the
 * credentials are still accepted (`ready`), the code of the last failed check (`last_err`) and when
 * the next check is due after a transient failure (`next_check_at`).
 */
final class ConnectionRepository
{
    private const CONFIG_KEY = 'TLYPAY_CONNECTION';
    private const PENDING_KEY = 'TLYPAY_CONNECT_PENDING';
    /** Fields a check may change on a saved connection. */
    private const CHECK_FIELDS = [
        'display_name', 'merchant_domain', 'decimals', 'payments_ready', 'payment_assets', 'ready',
        'last_err', 'validated_at', 'next_check_at',
    ];

    private SecretBox $box;

    public function __construct()
    {
        $this->box = SecretBox::fromEnvironment();
    }

    /** @return array<string, mixed>|null */
    public function get(int $shopId): ?array
    {
        if ($shopId < 1) {
            throw new InvalidArgumentException('A concrete shop is required');
        }
        $raw = self::shopValue($shopId, self::CONFIG_KEY);
        if ($raw === null) {
            return null;
        }
        try {
            $stored = json_decode($this->box->open($raw, 'connection:' . $shopId),
                true, 16, JSON_THROW_ON_ERROR);
        } catch (\UnexpectedValueException) {
            return null;
        } catch (JsonException $e) {
            throw new RuntimeException('Stored shop connection is invalid', 0, $e);
        }
        if (!is_array($stored) || !self::valid($stored, $shopId)) {
            throw new RuntimeException('Stored shop connection is invalid');
        }
        // A connection saved for the other TLY Pay site (Settings > Advanced, or a release with another
        // API Origin) is kept but not used here; connecting again replaces it.
        return ReleaseConfig::current()->apiOrigin === rtrim($stored['api_origin'], '/') ? $stored : null;
    }

    /**
     * Saves a verified connection. A shop stays bound to its TLY Store: reconnecting the same Store
     * replaces the credentials, another Store is rejected until the shop is disconnected.
     */
    public function save(int $shopId, string $apiOrigin, string $apiKey, string $shopUrl, StoreView $store,
        int $nowSecs): void
    {
        $this->saveBound($shopId, $apiOrigin, $apiKey, $shopUrl, $store, $nowSecs, static function (): void {});
    }

    /** Install the Endpoint and credentials in the same shop transaction. */
    public function saveBound(int $shopId, string $apiOrigin, string $apiKey, string $shopUrl, StoreView $store,
        int $nowSecs, callable $bind): void
    {
        self::requireReleaseOrigin($apiOrigin);
        $record = [
            'shop_id' => $shopId,
            'store_id' => $store->storeId,
            'api_origin' => $apiOrigin,
            'api_key' => $apiKey,
            'shop_url' => $shopUrl,
            'currency' => $store->sourceCurrency,
            'decimals' => $store->sourceDecimals,
            'merchant_domain' => $store->merchantDomain,
            'display_name' => $store->displayName,
            'payments_ready' => $store->paymentsReady,
            'payment_assets' => $store->paymentAssets,
            'ready' => true,
            'last_err' => '',
            'validated_at' => $nowSecs,
            'next_check_at' => 0,
        ];
        $this->write($shopId, static function (?array $previous) use ($record, $bind): array {
            if ($previous !== null && $previous['store_id'] !== $record['store_id']) {
                throw new RuntimeException('Existing shop connection is bound to another TLY Pay store');
            }
            $bind();
            return $record;
        });
    }

    /**
     * Records the outcome of a connection check on the saved connection.
     * @param array<string, mixed> $patch Check fields only.
     */
    public function record(int $shopId, array $patch): void
    {
        if (array_diff(array_keys($patch), self::CHECK_FIELDS) !== []) {
            throw new InvalidArgumentException('Invalid connection check record');
        }
        $this->write($shopId, static function (?array $previous) use ($patch): array {
            if ($previous === null) {
                throw new RuntimeException('Shop connection is unavailable');
            }
            return array_replace($previous, $patch);
        });
    }

    /** A stale check cannot replace a newer check, connection or signing Secret. */
    public function checked(array $expected, ?array $endpoint, array $patch, ?callable $change = null): bool
    {
        if (array_diff(array_keys($patch), self::CHECK_FIELDS) !== []) {
            throw new InvalidArgumentException('Invalid connection check record');
        }
        return $this->write($expected['shop_id'], static function (?array $current) use (
            $expected, $endpoint, $patch, $change
        ): ?array {
            if ($current !== $expected || (new EndpointRepository())->get($expected['shop_id']) !== $endpoint) {
                return null;
            }
            if ($change !== null) {
                $change();
            }
            return array_replace($current, $patch);
        });
    }

    public function delete(int $shopId): void
    {
        self::atomic($shopId, static function () use ($shopId): void {
            $db = \Db::getInstance();
            if (!$db->execute('DELETE FROM `' . _DB_PREFIX_ . "configuration` WHERE `name` IN ('"
                    . self::CONFIG_KEY . "', '" . self::PENDING_KEY . "') AND `id_shop` = " . $shopId)
                || !$db->execute('DELETE FROM `' . _DB_PREFIX_ . 'tlypay_endpoint` WHERE `id_shop` = ' . $shopId)
                || $db->executeS('SELECT `value` FROM `' . _DB_PREFIX_ . "configuration` WHERE `name` = '"
                    . self::CONFIG_KEY . "' AND `id_shop` = " . $shopId . ' LIMIT 2', true, false) !== []) {
                throw new RuntimeException('Shop connection could not be removed');
            }
        });
    }

    private function write(int $shopId, callable $change): bool
    {
        return self::atomic($shopId, function () use ($shopId, $change): bool {
            $previous = $this->get($shopId);
            $record = $change($previous);
            if ($record === null) {
                return false;
            }
            if ($record === $previous) {
                return true;
            }
            if (!self::valid($record, $shopId)) {
                throw new InvalidArgumentException('Invalid shop connection');
            }
            self::storeShopValue($shopId, self::CONFIG_KEY,
                $this->box->seal(json_encode($record, JSON_THROW_ON_ERROR), 'connection:' . $shopId));
            if ($this->get($shopId) !== $record) {
                throw new RuntimeException('Shop connection could not be saved');
            }
            return true;
        });
    }

    /** Serialize short local changes only. No API request runs inside this transaction. */
    public static function atomic(int $shopId, callable $change): mixed
    {
        if ($shopId < 1) {
            throw new InvalidArgumentException('A concrete shop is required');
        }
        $db = \Db::getInstance();
        if (!$db->execute('START TRANSACTION')) {
            throw new RuntimeException('Shop connection could not be locked');
        }
        try {
            if (!self::lockShop($db, $shopId)) {
                throw new RuntimeException('Shop connection could not be locked');
            }
            $result = $change();
            if (!$db->execute('COMMIT')) {
                throw new RuntimeException('Shop connection could not be saved');
            }
            return $result;
        } catch (\Throwable $e) {
            $db->execute('ROLLBACK');
            throw $e;
        }
    }

    /**
     * The shop's own row of a configuration key, never a group or global value.
     * @throws RuntimeException When the rows are not one readable value.
     */
    public static function shopValue(int $shopId, string $key): ?string
    {
        $rows = \Db::getInstance()->executeS('SELECT `value` FROM `' . _DB_PREFIX_ . "configuration` WHERE `name` = '"
            . pSQL($key) . "' AND `id_shop` = " . $shopId . ' LIMIT 2', true, false);
        if (!is_array($rows) || count($rows) > 1 || ($rows !== [] && !is_string($rows[0]['value'] ?? null))) {
            throw new RuntimeException('Stored shop value is invalid');
        }
        return $rows === [] ? null : $rows[0]['value'];
    }

    /**
     * Writes the shop's own row of a configuration key. Configuration::updateValue() writes the global
     * row instead while multistore is off, which every shop would inherit once it is turned on.
     * Runs inside atomic().
     */
    public static function storeShopValue(int $shopId, string $key, string $value): void
    {
        $db = \Db::getInstance();
        $now = date('Y-m-d H:i:s');
        if (!$db->execute('DELETE FROM `' . _DB_PREFIX_ . "configuration` WHERE `name` = '" . pSQL($key)
                . "' AND `id_shop` = " . $shopId)
            || !$db->execute('INSERT INTO `' . _DB_PREFIX_ . 'configuration` (`id_shop_group`, `id_shop`, `name`,'
                . ' `value`, `date_add`, `date_upd`) SELECT `id_shop_group`, `id_shop`, \'' . pSQL($key) . "', '"
                . pSQL($value) . "', '" . $now . "', '" . $now . "' FROM `" . _DB_PREFIX_ . 'shop` WHERE `id_shop` = '
                . $shopId)) {
            throw new RuntimeException('Shop value could not be saved');
        }
    }

    private static function lockShop(\Db $db, int $shopId): bool
    {
        $shops = $db->executeS('SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'shop` WHERE `id_shop` = '
            . $shopId . ' FOR UPDATE', true, false);
        return is_array($shops) && count($shops) === 1 && (int) ($shops[0]['id_shop'] ?? 0) === $shopId;
    }

    /** @param array<mixed> $stored */
    private static function valid(array $stored, int $shopId): bool
    {
        $keys = array_keys($stored);
        sort($keys);
        $fields = ['shop_id', 'store_id', 'api_origin', 'api_key', 'shop_url', 'currency', 'decimals',
            'merchant_domain', 'display_name', 'payments_ready', 'payment_assets', 'ready', 'last_err',
            'validated_at', 'next_check_at'];
        sort($fields);
        return $keys === $fields
            && $stored['shop_id'] === $shopId
            && is_string($stored['store_id'])
            && preg_match('/\As[0-9a-z]{16}t\z/D', $stored['store_id']) === 1
            && is_string($stored['api_origin']) && is_string($stored['api_key'])
            && $stored['api_key'] !== '' && is_string($stored['shop_url'])
            && is_string($stored['currency']) && preg_match('/\A[A-Z]{3}\z/D', $stored['currency']) === 1
            && is_int($stored['decimals']) && $stored['decimals'] >= 0 && $stored['decimals'] <= 18
            && is_string($stored['merchant_domain']) && is_string($stored['display_name'])
            && $stored['display_name'] !== ''
            && is_bool($stored['payments_ready'])
            && StoreView::normalizeAssets($stored['payment_assets']) === $stored['payment_assets']
            && is_bool($stored['ready'])
            && is_string($stored['last_err']) && preg_match('/\A[a-z0-9_]{0,64}\z/D', $stored['last_err']) === 1
            && is_int($stored['validated_at']) && $stored['validated_at'] >= 0
            && is_int($stored['next_check_at']) && $stored['next_check_at'] >= 0;
    }

    private static function requireReleaseOrigin(string $origin): void
    {
        if (ReleaseConfig::current()->apiOrigin !== rtrim($origin, '/')) {
            throw new RuntimeException('Release API Origin differs from saved shop connection');
        }
    }
}
