<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;

/** Where customers pay: the Widget on the checkout page (default) or the hosted TLY Pay page. */
final class CheckoutMode
{
    public const EMBEDDED = 'embedded';
    public const HOSTED = 'hosted';
    public const MODES = [self::EMBEDDED, self::HOSTED];
    private const CONFIG_KEY = 'TLYPAY_CHECKOUT_MODE';

    public static function get(int $shopId): string
    {
        $mode = \Configuration::get(self::CONFIG_KEY, null, null, $shopId);
        return in_array($mode, self::MODES, true) ? $mode : self::EMBEDDED;
    }

    public static function set(int $shopId, string $mode): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Invalid checkout mode');
        }
        if (!\Configuration::updateValue(self::CONFIG_KEY, $mode, false, null, $shopId)) {
            throw new \RuntimeException('Checkout mode could not be saved');
        }
    }
}
