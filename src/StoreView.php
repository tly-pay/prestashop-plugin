<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;

/**
 * Validates the Store response against one concrete PrestaShop shop and source currency. The
 * merchant website domain is recorded for display only; the consent page already verified the
 * website, and Core records the checkout Origin without enforcing it.
 */
final readonly class StoreView
{
    public const ERR_INACTIVE = 7101;
    public const ERR_CURRENCY = 7102;
    public const ERR_HTTPS = 7104;

    /** @param list<array{symbol: string, name: string, networks: list<string>}> $paymentAssets */
    private function __construct(
        public string $storeId,
        public string $displayName,
        public string $sourceCurrency,
        public int $sourceDecimals,
        public string $merchantDomain,
        /** Whether the Store has a verified wallet and may create Payments. */
        public bool $paymentsReady,
        /** Assets customers can pay with now; empty while payments are not ready. */
        public array $paymentAssets
    ) {
    }

    /** @param array<string, mixed> $view */
    public static function forShop(array $view, string $shopUrl, string $currency): self
    {
        $assets = self::normalizeAssets($view['payment_assets'] ?? null);
        if (!self::hasFields($view, [
            'store_id', 'display_name', 'primary_source', 'merchant_site_registrable_domain', 'status',
            'payments_ready',
        ]) || !is_string($view['store_id'])
            || preg_match('/\As[0-9a-z]{16}t\z/D', $view['store_id']) !== 1
            || !is_string($view['display_name']) || $view['display_name'] === ''
            || !is_string($view['status'])
            || !is_array($view['primary_source'])
            || !self::hasFields($view['primary_source'], ['kind', 'ref', 'decimals'])
            || !is_string($view['primary_source']['ref'])
            || !is_int($view['primary_source']['decimals'])
            || $view['primary_source']['decimals'] < 0
            || $view['primary_source']['decimals'] > 18
            || ($view['merchant_site_registrable_domain'] !== null
                && !is_string($view['merchant_site_registrable_domain']))
            || !is_bool($view['payments_ready']) || $assets === null) {
            throw new InvalidArgumentException('Store is not ready for this shop');
        }
        if ($view['status'] !== 'active') {
            throw new InvalidArgumentException('Store is not ready for this shop', self::ERR_INACTIVE);
        }
        if ($view['primary_source']['kind'] !== 'fiat'
            || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
            || $view['primary_source']['ref'] !== $currency) {
            throw new InvalidArgumentException('Store is not ready for this shop', self::ERR_CURRENCY);
        }
        self::shopHost($shopUrl);
        $domain = strtolower(rtrim((string) $view['merchant_site_registrable_domain'], '.'));
        return new self($view['store_id'], $view['display_name'], $currency,
            $view['primary_source']['decimals'], $domain, $view['payments_ready'], $assets);
    }

    public static function checkoutOrigin(string $shopUrl): string
    {
        return 'https://' . self::shopHost($shopUrl);
    }

    /** @param array<string, mixed> $binding A saved shop connection. */
    public static function fromSavedConnection(array $binding): self
    {
        return self::forShop([
            'store_id' => $binding['store_id'],
            'display_name' => $binding['display_name'],
            'primary_source' => [
                'kind' => 'fiat', 'ref' => $binding['currency'], 'decimals' => $binding['decimals'],
            ],
            'merchant_site_registrable_domain' => $binding['merchant_domain'],
            'status' => 'active',
            'payments_ready' => $binding['payments_ready'],
            'payment_assets' => $binding['payment_assets'],
        ], $binding['shop_url'], $binding['currency']);
    }

    /**
     * The exact `payment_assets` list of the Store Contract, or null when its shape is wrong. Every
     * entry needs a non-empty `symbol`, a `name` and a `networks` list of strings; unknown keys are
     * dropped. An empty list is valid and means no asset is payable yet.
     *
     * @return list<array{symbol: string, name: string, networks: list<string>}>|null
     */
    public static function normalizeAssets(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $assets = [];
        foreach ($value as $asset) {
            if (!is_array($asset) || !is_string($asset['symbol'] ?? null) || $asset['symbol'] === ''
                || strlen($asset['symbol']) > 32 || !is_string($asset['name'] ?? null)
                || !is_array($asset['networks'] ?? null) || !array_is_list($asset['networks'])) {
                return null;
            }
            foreach ($asset['networks'] as $network) {
                if (!is_string($network)) {
                    return null;
                }
            }
            $assets[] = ['symbol' => $asset['symbol'], 'name' => $asset['name'], 'networks' => $asset['networks']];
        }
        return $assets;
    }

    private static function shopHost(string $shopUrl): string
    {
        $url = parse_url($shopUrl);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || !is_string($url['host'] ?? null)
            || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || (isset($url['port']) && $url['port'] !== 443)) {
            throw new InvalidArgumentException('Shop URL must use HTTPS', self::ERR_HTTPS);
        }
        $host = strtolower(rtrim($url['host'], '.'));
        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($host, FILTER_VALIDATE_IP) !== false || !str_contains($host, '.')) {
            throw new InvalidArgumentException('Shop URL host is invalid', self::ERR_HTTPS);
        }
        return $host;
    }

    /**
     * Required Store fields must be present; unknown additional fields are ignored.
     * @param array<mixed> $value @param list<string> $fields
     */
    private static function hasFields(array $value, array $fields): bool
    {
        foreach ($fields as $field) {
            if (!array_key_exists($field, $value)) {
                return false;
            }
        }
        return true;
    }
}
