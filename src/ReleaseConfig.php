<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;
use RuntimeException;

/**
 * Public release constants that tools/package.py writes into the module package. They are the
 * same for every merchant of one release. The package
 * carries the standard Origins and the shared test site Origins; the instance exposes the Origins of
 * the site chosen in SiteMode, so every API call, link and Widget URL follows that choice.
 */
final class ReleaseConfig
{
    /** Generated at packaging time; absent from the source tree. */
    public const FILE = __DIR__ . '/../release.php';
    /** HTTPS Origins without a path: the standard site, then the shared test site. */
    public const ORIGINS = [
        'api_origin', 'console_origin', 'widget_origin',
        'test_api_origin', 'test_console_origin', 'test_widget_origin',
    ];
    /** Integer constants and their inclusive ranges, mirrored by tools/package.py. */
    public const LIMITS = [
        'connection_ttl_secs' => [60, 3600],
        'payment_recovery_delay_secs' => [30, 86400],
        'widget_action_timeout_secs' => [5, 120],
    ];

    /** @var array<string, string|int>|null The validated packaged values. */
    private static ?array $packaged = null;

    private function __construct(
        public readonly string $apiOrigin,
        /** The registered TLY Pay app Origin: connect flow and Payment links. */
        public readonly string $consoleOrigin,
        /** Checkout Origin: Widget script and Hosted Checkout page. */
        public readonly string $widgetOrigin,
        /** Lifetime of a pending account connection. */
        public readonly int $connectionTtlSecs,
        /** Age after which a scheduled recovery replays a creating Payment intent. */
        public readonly int $paymentRecoveryDelaySecs,
        /** Deadline for loading and opening the Widget before the Hosted fallback. */
        public readonly int $widgetActionTimeoutSecs
    ) {
    }

    /**
     * The release constants with the Origins of the stored site; a missing or invalid file means an
     * incomplete installation.
     */
    public static function current(): self
    {
        $values = self::$packaged ??= self::read(self::FILE);
        $prefix = SiteMode::get() === SiteMode::TEST ? 'test_' : '';
        return new self($values[$prefix . 'api_origin'], $values[$prefix . 'console_origin'],
            $values[$prefix . 'widget_origin'], $values['connection_ttl_secs'],
            $values['payment_recovery_delay_secs'], $values['widget_action_timeout_secs']);
    }

    /** Validates a generated release file and makes it current; tests load a fixture this way. */
    public static function load(string $file): void
    {
        self::$packaged = self::read($file);
    }

    /** @return array<string, string|int> */
    private static function read(string $file): array
    {
        $values = is_file($file) ? require $file : null;
        $names = array_merge(self::ORIGINS, array_keys(self::LIMITS));
        $keys = is_array($values) ? array_keys($values) : [];
        sort($keys);
        $expected = $names;
        sort($expected);
        if ($keys !== $expected) {
            throw new RuntimeException('PrestaShop release configuration is unavailable');
        }
        foreach (self::ORIGINS as $name) {
            if (!self::origin($values[$name])) {
                throw new RuntimeException('PrestaShop release configuration is unavailable');
            }
        }
        foreach (self::LIMITS as $name => [$min, $max]) {
            if (!is_int($values[$name]) || $values[$name] < $min || $values[$name] > $max) {
                throw new RuntimeException('PrestaShop release configuration is unavailable');
            }
        }
        return $values;
    }

    /** The fixed Widget v1 script URL of this release. */
    public function widgetScriptUrl(): string
    {
        return WidgetRelease::scriptUrl($this->widgetOrigin);
    }

    /** The exact Hosted Checkout URL `<widget origin>/#payment_id=<id>` of one Payment. */
    public function hostedCheckoutUrl(string $paymentId): string
    {
        if (preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
        return $this->widgetOrigin . '/#payment_id=' . rawurlencode($paymentId);
    }

    /** The Payment detail URL in the merchant's TLY Pay. */
    public function consolePaymentUrl(string $paymentId): string
    {
        if (preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
        return $this->consoleOrigin . '/payments/detail?resource=payments&ref=' . rawurlencode($paymentId);
    }

    /** The TLY Pay consent page of this platform. */
    public function connectUrl(): string
    {
        return $this->consoleOrigin . '/connect/prestashop';
    }

    /** An exact https Origin with a public host name and nothing after it. */
    private static function origin(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $url = parse_url($value);
        try {
            WidgetRelease::scriptUrl($value);
        } catch (InvalidArgumentException) {
            return false;
        }
        return is_array($url) && is_string($url['host'] ?? null) && $value === 'https://' . $url['host'];
    }
}
