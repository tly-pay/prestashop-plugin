<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;
use RuntimeException;

/**
 * Keeps one shop's Webhook Endpoint binding: the Endpoint the account connection registered for the
 * shop's Webhook URL, its current signing Secret and the pending Secret of a rotation in progress.
 * Secrets are encrypted with shop, Store, URL and Endpoint bound authenticated data.
 */
final class EndpointRepository
{
    private SecretBox $box;

    public function __construct()
    {
        $this->box = SecretBox::fromEnvironment();
    }

    public function install(): bool
    {
        return \Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'tlypay_endpoint` ('
            . '`id_shop` INT UNSIGNED NOT NULL,'
            . '`store_id` CHAR(18) NOT NULL,'
            . '`endpoint_url` VARCHAR(2048) NOT NULL,'
            . '`endpoint_id` CHAR(18) NOT NULL,'
            . '`secret` VARCHAR(512) NOT NULL,'
            . '`pending_secret` VARCHAR(512) NULL,'
            . '`repair_key` CHAR(64) NULL,'
            . 'PRIMARY KEY (`id_shop`)'
            . ') ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4'
        );
    }

    /**
     * The shop's bound Endpoint, or null without one.
     * @return array{shop_id: int, store_id: string, url: string, endpoint_id: string, secret: string, pending_secret: ?string}|null
     */
    public function get(int $shopId): ?array
    {
        if ($shopId < 1) {
            throw new InvalidArgumentException('A concrete shop is required');
        }
        $row = \Db::getInstance()->getRow(
            'SELECT `id_shop`, `store_id`, `endpoint_url`, `endpoint_id`, `secret`, `pending_secret`'
            . ' FROM `' . _DB_PREFIX_ . 'tlypay_endpoint` WHERE `id_shop` = ' . $shopId,
            false
        );
        if ($row === false || $row === null) {
            return null;
        }
        if (!is_array($row) || (int) ($row['id_shop'] ?? 0) !== $shopId
            || !is_string($row['store_id'] ?? null) || preg_match('/\As[0-9a-z]{16}t\z/D', $row['store_id']) !== 1
            || !is_string($row['endpoint_url'] ?? null) || $row['endpoint_url'] === ''
            || !is_string($row['endpoint_id'] ?? null) || preg_match('/\Aw[0-9a-z]{16}e\z/D', $row['endpoint_id']) !== 1
            || !is_string($row['secret'] ?? null) || strlen($row['secret']) > 512
            || !array_key_exists('pending_secret', $row)
            || ($row['pending_secret'] !== null && (!is_string($row['pending_secret'])
                || strlen($row['pending_secret']) > 512))) {
            throw new RuntimeException('Stored Webhook Endpoint is invalid');
        }
        $scope = self::scope($shopId, $row['store_id'], $row['endpoint_url'], $row['endpoint_id']);
        try {
            $secret = $this->box->open($row['secret'], $scope);
            $pending = $row['pending_secret'] === null ? null
                : $this->box->open($row['pending_secret'], $scope . ':pending');
        } catch (\UnexpectedValueException) {
            return null;
        }
        if (preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $secret) !== 1
            || ($pending !== null && (preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $pending) !== 1
                || $pending === $secret))) {
            throw new RuntimeException('Stored Webhook Endpoint is invalid');
        }
        return [
            'shop_id' => $shopId,
            'store_id' => $row['store_id'],
            'url' => $row['endpoint_url'],
            'endpoint_id' => $row['endpoint_id'],
            'secret' => $secret,
            'pending_secret' => $pending,
        ];
    }

    public function repairKey(int $shopId): ?string
    {
        $row = \Db::getInstance()->getRow('SELECT `repair_key` FROM `' . _DB_PREFIX_
            . 'tlypay_endpoint` WHERE `id_shop` = ' . $shopId, false);
        return $row['repair_key'] ?? null;
    }

    /** Called under the same shop lock as the connection change. */
    public function setRepairKey(int $shopId, ?string $key): void
    {
        if (!\Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'tlypay_endpoint` SET `repair_key` = '
            . ($key === null ? 'NULL' : "'" . pSQL($key) . "'") . ' WHERE `id_shop` = ' . $shopId)
            || $this->repairKey($shopId) !== $key) {
            throw new RuntimeException('Endpoint repair could not be saved');
        }
    }

    /** Binds the Endpoint the account connection returned, replacing any earlier binding of the shop. */
    public function bind(int $shopId, string $storeId, string $url, string $endpointId, string $secret,
        string $pendingSecret): void
    {
        if ($shopId < 1 || preg_match('/\As[0-9a-z]{16}t\z/D', $storeId) !== 1
            || $url === '' || strlen($url) > 2048
            || preg_match('/\Aw[0-9a-z]{16}e\z/D', $endpointId) !== 1) {
            throw new InvalidArgumentException('Invalid Webhook Endpoint');
        }
        [$sealed, $sealedPending] = $this->seal($shopId, $storeId, $url, $endpointId, $secret, $pendingSecret);
        $db = \Db::getInstance();
        if (!$db->execute('DELETE FROM `' . _DB_PREFIX_ . 'tlypay_endpoint` WHERE `id_shop` = ' . $shopId)
            || !$db->execute('INSERT INTO `' . _DB_PREFIX_ . 'tlypay_endpoint`'
                . ' (`id_shop`, `store_id`, `endpoint_url`, `endpoint_id`, `secret`, `pending_secret`)'
                . ' VALUES (' . $shopId . ", '" . pSQL($storeId) . "', '" . pSQL($url) . "', '"
                . pSQL($endpointId) . "', '" . pSQL($sealed) . "', " . $sealedPending . ')')) {
            throw new RuntimeException('Webhook Endpoint could not be saved');
        }
        $this->confirm($shopId, $endpointId, $secret, $pendingSecret);
    }

    /** Replaces the Secrets of the bound Endpoint after a synchronization. */
    public function updateSecrets(int $shopId, string $secret, string $pendingSecret): void
    {
        $saved = $this->get($shopId);
        if ($saved === null) {
            throw new RuntimeException('Shop Webhook Endpoint is unavailable');
        }
        if ($saved['secret'] === $secret && ($saved['pending_secret'] ?? '') === $pendingSecret) {
            return;
        }
        [$sealed, $sealedPending] = $this->seal($shopId, $saved['store_id'], $saved['url'],
            $saved['endpoint_id'], $secret, $pendingSecret);
        if (!\Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . "tlypay_endpoint` SET `secret` = '"
            . pSQL($sealed) . "', `pending_secret` = " . $sealedPending . ' WHERE `id_shop` = ' . $shopId
            . " AND `endpoint_id` = '" . pSQL($saved['endpoint_id']) . "'")) {
            throw new RuntimeException('Webhook Secret could not be saved');
        }
        $this->confirm($shopId, $saved['endpoint_id'], $secret, $pendingSecret);
    }

    /** @return array{0: string, 1: string} The sealed Secret and the SQL literal of the sealed pending Secret. */
    private function seal(int $shopId, string $storeId, string $url, string $endpointId, string $secret,
        string $pendingSecret): array
    {
        if (preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $secret) !== 1
            || ($pendingSecret !== '' && (preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $pendingSecret) !== 1
                || $pendingSecret === $secret))) {
            throw new InvalidArgumentException('Invalid Webhook Secret');
        }
        $scope = self::scope($shopId, $storeId, $url, $endpointId);
        $sealed = $this->box->seal($secret, $scope);
        $sealedPending = $pendingSecret === '' ? null : $this->box->seal($pendingSecret, $scope . ':pending');
        if (strlen($sealed) > 512 || strlen((string) $sealedPending) > 512) {
            throw new RuntimeException('Protected Webhook Secret exceeds storage');
        }
        return [$sealed, $sealedPending === null ? 'NULL' : "'" . pSQL($sealedPending) . "'"];
    }

    private function confirm(int $shopId, string $endpointId, string $secret, string $pendingSecret): void
    {
        $stored = $this->get($shopId);
        if ($stored === null || $stored['endpoint_id'] !== $endpointId || $stored['secret'] !== $secret
            || ($stored['pending_secret'] ?? '') !== $pendingSecret) {
            throw new RuntimeException('Webhook Endpoint could not be confirmed');
        }
    }

    private static function scope(int $shopId, string $storeId, string $url, string $endpointId): string
    {
        return json_encode([$shopId, $storeId, $url, $endpointId], JSON_THROW_ON_ERROR);
    }
}
