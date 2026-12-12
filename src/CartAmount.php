<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;

/** Converts a native rounded cart total to one exact Store source amount. */
final class CartAmount
{
    private const MAX_SAFE_MINOR_UNITS = 9007199254740991;

    /** @return array{currency: string, amount_raw: string, rounded_total: float} */
    public static function read(\Cart $cart, \Currency $currency, int $sourceDecimals): array
    {
        $precision = filter_var($currency->precision, FILTER_VALIDATE_INT);
        if ($sourceDecimals < 0 || $sourceDecimals > 18
            || $precision === false || $precision !== $sourceDecimals
            || (int) $cart->id_currency !== (int) $currency->id
            || !is_string($currency->iso_code)
            || preg_match('/\A[A-Z]{3}\z/D', $currency->iso_code) !== 1) {
            throw new InvalidArgumentException('Cart currency does not match the Store source');
        }
        $total = $cart->getOrderTotal(true, \Cart::BOTH);
        if ((!is_float($total) && !is_int($total)) || !is_finite((float) $total) || $total <= 0) {
            throw new InvalidArgumentException('Cart total is invalid');
        }
        $rounded = (float) \Tools::ps_round((float) $total, $precision);
        $minor = $rounded * (10 ** $precision);
        if (!is_finite($minor) || $minor <= 0 || $minor > self::MAX_SAFE_MINOR_UNITS) {
            throw new InvalidArgumentException('Cart total exceeds exact Payment precision');
        }
        $decimal = number_format($rounded, $precision, '.', '');
        $raw = ltrim(str_replace('.', '', $decimal), '0');
        if ($raw === '' || strlen($raw) > 78) {
            throw new InvalidArgumentException('Cart total is invalid after rounding');
        }
        return ['currency' => $currency->iso_code, 'amount_raw' => $raw, 'rounded_total' => $rounded];
    }
}
