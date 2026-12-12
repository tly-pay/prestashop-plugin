<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * The one pending account authorization of a shop: browser state, PKCE verifier, the employee who
 * started it, the back office URL the public callback returns to, and later the authorization code
 * and exchanged credentials, so a lost response is recovered without another code. Starting again
 * supersedes the previous authorization. The record is encrypted and expires after the packaged
 * connection TTL.
 */
final class PendingAuthorization
{
    private const CONFIG_KEY = 'TLYPAY_CONNECT_PENDING';

    private SecretBox $box;

    public function __construct()
    {
        $this->box = SecretBox::fromEnvironment();
    }

    /** @return array<string, mixed>|null The pending authorization, or null when none or expired. */
    public function get(int $shopId, int $nowSecs): ?array
    {
        if ($shopId < 1) {
            throw new InvalidArgumentException('A concrete shop is required');
        }
        $raw = ConnectionRepository::shopValue($shopId, self::CONFIG_KEY);
        if ($raw === null) {
            return null;
        }
        try {
            $record = json_decode($this->box->open($raw, 'connect:' . $shopId), true, 8,
                JSON_THROW_ON_ERROR);
        } catch (\UnexpectedValueException) {
            return null;
        } catch (JsonException $e) {
            throw new RuntimeException('Pending authorization is invalid', 0, $e);
        }
        if (!is_array($record) || !self::valid($record)) {
            throw new RuntimeException('Pending authorization is invalid');
        }
        return $record['expires_at'] <= $nowSecs ? null : $record;
    }

    /** @param array<string, mixed> $record */
    public function put(int $shopId, array $record): void
    {
        ConnectionRepository::atomic($shopId, fn() => $this->store($shopId, $record));
    }

    public function replace(int $shopId, array $expected, ?array $next): bool
    {
        return ConnectionRepository::atomic($shopId, function () use ($shopId, $expected, $next): bool {
            if ($this->get($shopId, 0) !== $expected) {
                return false;
            }
            if ($next === null) {
                $this->clear($shopId);
            } else {
                $this->store($shopId, $next);
            }
            return true;
        });
    }

    private function store(int $shopId, array $record): void
    {
        if ($shopId < 1 || !self::valid($record)) {
            throw new InvalidArgumentException('Invalid pending authorization');
        }
        ConnectionRepository::storeShopValue($shopId, self::CONFIG_KEY, $this->box->seal(
            json_encode($record, JSON_THROW_ON_ERROR), 'connect:' . $shopId));
        if ($this->get($shopId, 0) !== $record) {
            throw new RuntimeException('Pending authorization could not be saved');
        }
    }

    public function clear(int $shopId): void
    {
        if (!\Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . "configuration` WHERE `name` = '"
            . self::CONFIG_KEY . "' AND `id_shop` = " . $shopId)) {
            throw new RuntimeException('Pending authorization could not be removed');
        }
    }

    /** @param array<mixed> $record */
    private static function valid(array $record): bool
    {
        $keys = array_keys($record);
        sort($keys);
        $token = '/\A[A-Za-z0-9_-]{43}\z/D';
        return $keys === ['admin_url', 'api_origin', 'code', 'credentials', 'employee_id', 'expires_at',
                'popup', 'redirect_uri', 'retry_at', 'state', 'verifier']
            && is_string($record['api_origin']) && is_string($record['redirect_uri']) && is_int($record['retry_at'])
            && is_string($record['state']) && preg_match($token, $record['state']) === 1
            && is_string($record['verifier']) && preg_match($token, $record['verifier']) === 1
            && is_int($record['employee_id']) && $record['employee_id'] > 0
            && is_int($record['expires_at']) && $record['expires_at'] > 0
            && is_bool($record['popup'])
            && is_string($record['admin_url']) && $record['admin_url'] !== '' && strlen($record['admin_url']) <= 2048
            && is_string($record['code']) && strlen($record['code']) <= 520
            && ($record['credentials'] === null || (is_array($record['credentials'])
                && is_string($record['credentials']['api_key'] ?? null)
                && is_string($record['credentials']['webhook_endpoint_id'] ?? null)
                && is_string($record['credentials']['webhook_secret'] ?? null)
                && is_string($record['credentials']['pending_webhook_secret'] ?? null)));
    }
}
