<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;
use RuntimeException;

/**
 * Installs exchanged credentials, rechecks a saved connection and keeps its Endpoint Secrets in sync.
 * Only a definitive rejection (credentials, Store, currency, Endpoint binding) withdraws checkout; a
 * transient API failure (rate limit, 5xx, timeout, network) keeps the stored readiness, records the
 * code for the Settings page and asks for an earlier check after the announced Retry-After.
 */
final class ConnectionService
{
    /** Age of a check after which the next checkout render or page open rechecks the connection. */
    public const CHECK_INTERVAL_SECS = 3600;
    private const MIN_EARLY_CHECK_SECS = 30;
    private const MAX_EARLY_CHECK_SECS = 3600;
    private const WEBHOOK_PATH = 'tlypay/webhook';
    private const CALLBACK_QUERY = 'fc=module&module=tlypay&controller=connect';

    /** @var callable(string, string, int): PublicApiClient */
    private $apiFactory;

    /** @param callable(string, string, int): PublicApiClient|null $apiFactory Test transport. */
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly EndpointRepository $endpoints,
        ?callable $apiFactory = null
    ) {
        $this->apiFactory = $apiFactory ?? static fn(string $origin, string $key, int $timeout): PublicApiClient =>
            new PublicApiClient($origin, $key, $timeout);
    }

    /** The queryless HTTPS Webhook URL of the shop, as the frozen registry entry requires. */
    public static function webhookUrl(string $shopUrl): string
    {
        return self::base($shopUrl) . self::WEBHOOK_PATH;
    }

    /** The registry callback: `<base>index.php?fc=module&module=tlypay&controller=connect`. */
    public static function callbackUrl(string $shopUrl): string
    {
        return self::base($shopUrl) . 'index.php?' . self::CALLBACK_QUERY;
    }

    private static function base(string $shopUrl): string
    {
        $parts = parse_url($shopUrl);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || !is_string($parts['host'] ?? null)
            || filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($parts['host'], FILTER_VALIDATE_IP) !== false || !str_contains($parts['host'], '.')
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw new ValidationError('https_required');
        }
        return 'https://' . strtolower($parts['host']) . rtrim($parts['path'] ?? '/', '/') . '/';
    }

    /**
     * Validates the Store behind exchanged credentials, saves the connection and binds the Endpoint.
     * @param array{api_key: string, webhook_endpoint_id: string, webhook_secret: string, pending_webhook_secret: string} $credentials
     */
    public function install(int $shopId, string $shopUrl, string $currency, array $credentials, int $nowSecs): void
    {
        $this->installAuthorized($shopId, $shopUrl, $currency, $credentials, $nowSecs, static function (): void {});
    }

    public function installAuthorized(int $shopId, string $shopUrl, string $currency, array $credentials,
        int $nowSecs, callable $guard): void
    {
        $release = ReleaseConfig::current();
        $previous = $this->connections->get($shopId);
        $store = $this->readStore($release->apiOrigin, $credentials['api_key'], $shopUrl, $currency, 20,
            $previous['store_id'] ?? null);
        try {
            $this->connections->saveBound($shopId, $release->apiOrigin, $credentials['api_key'], $shopUrl, $store,
                $nowSecs, function () use ($guard, $shopId, $store, $shopUrl, $credentials): void {
                    $guard();
                    $this->endpoints->bind($shopId, $store->storeId, self::webhookUrl($shopUrl),
                        $credentials['webhook_endpoint_id'], $credentials['webhook_secret'],
                        $credentials['pending_webhook_secret']);
                });
        } catch (ValidationError $err) {
            throw $err;
        } catch (InvalidArgumentException) {
            throw new ValidationError('invalid_response');
        } catch (RuntimeException) {
            throw new ValidationError('persistence_failed');
        }
        $this->syncInstalled($shopId, $shopUrl, 20, $nowSecs);
    }

    public function refresh(int $shopId, string $shopUrl, int $nowSecs, bool $force = false, int $timeoutSecs = 20): void
    {
        $current = $this->connections->get($shopId);
        if ($current === null || (!$force && !self::due($current, $nowSecs))) {
            return;
        }
        $endpoint = $this->endpoints->get($shopId);
        try {
            $this->requireBinding($current, $endpoint, $shopUrl);
            try {
                $store = $this->readStore($current['api_origin'], $current['api_key'], $shopUrl,
                    $current['currency'], $timeoutSecs, $current['store_id']);
                $patch = [
                    'display_name' => $store->displayName, 'merchant_domain' => $store->merchantDomain,
                    'decimals' => $store->sourceDecimals, 'payments_ready' => $store->paymentsReady,
                    'payment_assets' => $store->paymentAssets, 'ready' => true, 'last_err' => '',
                    'validated_at' => $nowSecs, 'next_check_at' => 0,
                ];
            } catch (ValidationError $err) {
                if ($err->publicCode !== 'currency_mismatch') {
                    throw $err;
                }
                // Old Payments still need signed updates in their original currency.
                $patch = ['ready' => false, 'last_err' => 'currency_mismatch',
                    'next_check_at' => $nowSecs + self::CHECK_INTERVAL_SECS];
                if (!$this->connections->checked($current, $endpoint, $patch)) {
                    return;
                }
                $current = array_replace($current, $patch);
            }
            $api = ($this->apiFactory)($current['api_origin'], $current['api_key'], $timeoutSecs);
            $key = $this->endpoints->repairKey($shopId);
            if ($key !== null || !$this->active($api, $endpoint)) {
                $this->repair($api, $current, $endpoint, $key, $nowSecs);
                return;
            }
            if ($this->syncChecked($api, $current, $endpoint) && $patch['ready']) {
                $this->connections->checked($current, $endpoint, $patch);
            }
        } catch (ApiError $err) {
            $this->recordFailure($current, $endpoint, self::endpointError($err), $nowSecs);
        } catch (ValidationError $err) {
            $this->recordFailure($current, $endpoint, $err, $nowSecs);
        }
    }

    public static function due(array $connection, int $nowSecs): bool
    {
        return ($connection['next_check_at'] ?: $connection['validated_at'] + self::CHECK_INTERVAL_SECS) <= $nowSecs;
    }

    private function requireBinding(?array $connection, ?array $endpoint, string $shopUrl): void
    {
        if ($connection === null || $endpoint === null || $endpoint['store_id'] !== $connection['store_id']) {
            throw new ValidationError('webhook_endpoint_id_required');
        }
        if ($endpoint['url'] !== self::webhookUrl($shopUrl) || $connection['shop_url'] !== $shopUrl) {
            throw new ValidationError('webhook_endpoint_mismatch');
        }
    }

    /** Promote a confirmed rotation only after the saved pending Secret verifies as active. */
    private function active(PublicApiClient $api, array $endpoint): bool
    {
        $id = $endpoint['endpoint_id'];
        try {
            $verified = $api->verifySecret($id, $endpoint['secret']);
        } catch (ApiError $err) {
            if ($err->httpStatus !== 401 || $err->publicCode !== 'webhook_secret_invalid'
                || $endpoint['pending_secret'] === null) {
                throw $err;
            }
            $verified = $api->verifySecret($id, $endpoint['pending_secret']);
            if ($verified['secret_kind'] !== 'active') {
                throw new ValidationError('invalid_webhook_binding');
            }
            return $verified['status'] === 'active';
        }
        if ($verified['secret_kind'] !== 'active') {
            throw new ValidationError('invalid_webhook_binding');
        }
        if ($verified['status'] !== 'active') {
            return false;
        }
        if ($endpoint['pending_secret'] !== null) {
            $pending = $api->verifySecret($id, $endpoint['pending_secret']);
            if ($pending['secret_kind'] !== 'pending') {
                throw new ValidationError('invalid_webhook_binding');
            }
            return $pending['status'] === 'active';
        }
        return true;
    }

    private function repair(PublicApiClient $api, array &$current, array $endpoint, ?string $key, int $now): void
    {
        $shop = $current['shop_id'];
        $patch = ['ready' => false, 'last_err' => 'webhook_endpoint_inactive', 'next_check_at' => $now + 3600];
        $requestKey = $key ?? bin2hex(random_bytes(32));
        if (!$this->connections->checked($current, $endpoint, $patch, function () use ($shop, $key, $requestKey): void {
            if ($this->endpoints->repairKey($shop) !== $key) {
                throw new ValidationError('connection_expired');
            }
            $this->endpoints->setRepairKey($shop, $requestKey);
        })) {
            return;
        }
        $current = array_replace($current, $patch);
        $result = $api->repairEndpoint($endpoint['url'], $requestKey);
        $same = $result['resource_id'] === $endpoint['endpoint_id'];
        $patch = $same ? ['next_check_at' => $now] : ['last_err' => 'webhook_endpoint_mismatch'];
        $this->connections->checked($current, $endpoint, $patch, function () use ($shop, $requestKey, $result, $same): void {
            if ($this->endpoints->repairKey($shop) !== $requestKey) {
                throw new ValidationError('connection_expired');
            }
            if ($same && isset($result['secret'])) {
                $this->endpoints->updateSecrets($shop, $result['secret'], '');
            }
            $this->endpoints->setRepairKey($shop, $same && !isset($result['secret']) ? bin2hex(random_bytes(32)) : null);
        });
    }

    public function synchronize(int $shopId, string $shopUrl, int $timeoutSecs = 20): void
    {
        $this->syncInstalled($shopId, $shopUrl, $timeoutSecs, null);
    }

    private function syncInstalled(int $shopId, string $shopUrl, int $timeoutSecs, ?int $installedAt): void
    {
        $connection = $this->connections->get($shopId);
        $endpoint = $this->endpoints->get($shopId);
        $this->requireBinding($connection, $endpoint, $shopUrl);
        try {
            $api = ($this->apiFactory)($connection['api_origin'], $connection['api_key'], $timeoutSecs);
            $this->syncChecked($api, $connection, $endpoint);
        } catch (ApiError|ValidationError $err) {
            $error = $err instanceof ApiError ? self::endpointError($err) : $err;
            if ($installedAt !== null) {
                $this->recordFailure($connection, $endpoint, $error, $installedAt);
            }
            throw $error;
        }
    }

    private static function endpointError(ApiError $err): ValidationError
    {
        return ValidationError::fromApi($err, match ($err->publicCode) {
            'not_found' => 'webhook_endpoint_mismatch',
            'webhook_endpoint_inactive' => 'invalid_webhook_binding',
            default => null,
        });
    }

    private function syncChecked(PublicApiClient $api, array $connection, array &$endpoint): bool
    {
        $shop = $connection['shop_id'];
        try {
            $result = $api->synchronizeConnection($endpoint['endpoint_id'], $endpoint['url'],
                $endpoint['pending_secret'] ?? $endpoint['secret'], false);
            if (!$this->connections->checked($connection, $endpoint, [], function () use ($shop, $result): void {
                $this->endpoints->updateSecrets($shop, $result['webhook_secret'], $result['pending_webhook_secret']);
            })) {
                return false;
            }
            $endpoint['secret'] = $result['webhook_secret'];
            $endpoint['pending_secret'] = $result['pending_webhook_secret'] ?: null;
            $api->synchronizeConnection($endpoint['endpoint_id'], $endpoint['url'],
                $endpoint['pending_secret'] ?? $endpoint['secret'], true);
            return true;
        } catch (ApiError $err) {
            throw $err;
        } catch (RuntimeException) {
            throw new ValidationError('invalid_webhook_response');
        }
    }

    public function disconnect(int $shopId): void
    {
        try {
            $this->connections->delete($shopId);
        } catch (RuntimeException) {
            throw new ValidationError('persistence_failed');
        }
    }

    /** Whether saved credentials are accepted and the Endpoint is bound; the wallet may still be missing. */
    public static function gatewayReady(?array $connection, ?array $endpoint): bool
    {
        return $connection !== null && $endpoint !== null && $connection['ready'] === true
            && $endpoint['store_id'] === $connection['store_id'];
    }

    /** Whether the Store may create Payments for a cart in `$currency`: ready, wallet set up, same currency. */
    public static function paymentsReady(?array $connection, ?array $endpoint, string $currency): bool
    {
        return self::gatewayReady($connection, $endpoint) && $connection['payments_ready'] === true
            && $connection['currency'] === $currency;
    }

    /**
     * Whether a cart may reopen the Payment its intent is creating or bound to: the gates of
     * paymentsReady() without the currency, because a Payment keeps the currency it was created in.
     * A connection whose check found only `currency_mismatch` (the Store changed its pricing currency)
     * keeps its credentials and Endpoint, so it still reopens; any other rejection does not.
     */
    public static function reopenReady(?array $connection, ?array $endpoint): bool
    {
        return $connection !== null && $endpoint !== null && $endpoint['store_id'] === $connection['store_id']
            && ($connection['ready'] === true || $connection['last_err'] === 'currency_mismatch')
            && $connection['payments_ready'] === true;
    }

    private function readStore(string $apiOrigin, string $apiKey, string $shopUrl, string $currency,
        int $timeoutSecs, ?string $expected): StoreView
    {
        try {
            return ($this->apiFactory)($apiOrigin, $apiKey, $timeoutSecs)->getBoundStore($shopUrl, $currency, $expected);
        } catch (ValidationError $err) {
            throw $err;
        } catch (ApiError $err) {
            throw ValidationError::fromApi($err);
        } catch (InvalidArgumentException $err) {
            throw new ValidationError(match ($err->getCode()) {
                StoreView::ERR_INACTIVE => 'store_inactive',
                StoreView::ERR_CURRENCY => 'currency_mismatch',
                StoreView::ERR_HTTPS => 'https_required',
                default => 'invalid_store_context',
            });
        } catch (RuntimeException) {
            throw new ValidationError('invalid_response');
        }
    }

    /**
     * A definitive rejection withdraws checkout; a transient failure keeps it and schedules the next
     * check after the announced wait (30 s to 1 h) or the packaged recovery delay.
     * @param array<string, mixed>|null $connection
     */
    private function recordFailure(array $connection, ?array $endpoint, ValidationError $err, int $nowSecs): void
    {
        $delay = $err->retryAfterSecs === null ? ReleaseConfig::current()->paymentRecoveryDelaySecs
            : min(max($err->retryAfterSecs, self::MIN_EARLY_CHECK_SECS), self::MAX_EARLY_CHECK_SECS);
        $patch = ['last_err' => $err->publicCode, 'next_check_at' => $nowSecs + $delay];
        if (!$err->retryable) {
            $patch['ready'] = false;
        }
        if ($err->retryable && in_array($connection['last_err'], ['currency_mismatch', 'store_identity_mismatch'], true)) {
            unset($patch['last_err']);
        }
        $this->connections->checked($connection, $endpoint, $patch);
    }
}
