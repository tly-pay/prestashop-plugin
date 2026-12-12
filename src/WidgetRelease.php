<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;

/** Resolves the fixed Widget v1 script from release configuration. */
final class WidgetRelease
{
    public static function scriptUrl(string $origin): string
    {
        $url = parse_url($origin);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || !is_string($url['host'] ?? null)
            || filter_var($url['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($url['host'], FILTER_VALIDATE_IP) !== false
            || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || (isset($url['path']) && $url['path'] !== '' && $url['path'] !== '/')
            || (isset($url['port']) && $url['port'] !== 443)) {
            throw new InvalidArgumentException('Invalid Widget release Origin');
        }
        return 'https://' . strtolower($url['host']) . '/widget/crypto-pay.js';
    }
}
