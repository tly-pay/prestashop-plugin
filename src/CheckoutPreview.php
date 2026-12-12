<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use RuntimeException;

/**
 * The storefront preview of the "Crypto payment" option for the Checkout appearance panel. The back
 * office and the storefront keep separate sessions, so the Settings tab signs a short-lived token for
 * the employee and the shop with a key derived from the installation secret; the `preview` front
 * controller accepts only such a token. The row repeats the payment option markup of the shop's theme
 * (classic and the two Hummingbird generations; any other theme uses the classic markup, which
 * classic-based themes share), so the theme's own styles apply to it. Only saved settings and the
 * stored connection are read: there is no cart, no order and no TLY Pay request, and nothing is saved.
 */
final class CheckoutPreview
{
    /** Lifetime of a preview token. */
    public const TTL_SECS = 3600;
    /** Sent with every preview answer, refusals included. */
    public const HEADERS = ['Cache-Control: no-store', 'X-Robots-Tag: noindex, nofollow', 'X-Frame-Options: SAMEORIGIN'];
    /** The element the settings script looks for and measures in the frame. */
    public const MARKER_ID = 'tlypay-ps-preview';
    public const CLASSIC = 'classic';
    public const HUMMINGBIRD_1 = 'hummingbird-1';
    public const HUMMINGBIRD_2 = 'hummingbird-2';
    private const PURPOSE = 'tlypay-prestashop-checkout-preview-v1';
    private const TOKEN_PATTERN = '/\A([1-9][0-9]{0,11})\.([1-9][0-9]{0,9})\.([0-9a-f]{64})\z/D';
    private const OPTION_ID = 'payment-option-1';

    /**
     * A token for one employee and shop: `<expiry>.<employee>.<mac>`.
     * @throws RuntimeException When the installation secret is unavailable.
     */
    public static function token(int $shopId, int $employeeId, int $nowSecs): string
    {
        if ($shopId < 1 || $employeeId < 1) {
            throw new RuntimeException('Preview token needs a shop and an employee');
        }
        $expiresAt = $nowSecs + self::TTL_SECS;
        return $expiresAt . '.' . $employeeId . '.' . self::mac($shopId, $employeeId, $expiresAt);
    }

    /** The employee a valid, unexpired token of this shop was signed for; null otherwise. */
    public static function employee(string $token, int $shopId, int $nowSecs): ?int
    {
        if ($shopId < 1 || preg_match(self::TOKEN_PATTERN, $token, $parts) !== 1) {
            return null;
        }
        $expiresAt = (int) $parts[1];
        $employeeId = (int) $parts[2];
        if ($expiresAt < $nowSecs || $expiresAt > $nowSecs + self::TTL_SECS) {
            return null;
        }
        try {
            $expected = self::mac($shopId, $employeeId, $expiresAt);
        } catch (RuntimeException) {
            return null;
        }
        return hash_equals($expected, $parts[3]) ? $employeeId : null;
    }

    /**
     * The payment option markup to repeat for a theme: Hummingbird 1.x, Hummingbird 2.x (also for a
     * child theme of Hummingbird), or classic for every other theme.
     */
    public static function variant(string $theme, string $parent, string $version): string
    {
        if ($theme !== 'hummingbird' && $parent !== 'hummingbird') {
            return self::CLASSIC;
        }
        return $theme === 'hummingbird' && $version !== '' && version_compare($version, '2.0.0', '<')
            ? self::HUMMINGBIRD_1 : self::HUMMINGBIRD_2;
    }

    /**
     * The selected option as the theme's payment step renders it: title, logo (the icon row) and the
     * additional information, each left out when empty. `$title` is plain text; `$logo` is the option
     * logo URL; `$information` is the option's additional information markup.
     */
    public static function row(string $variant, string $title, string $logo, string $information): string
    {
        $id = self::OPTION_ID;
        $title = self::esc($title);
        $src = self::esc($logo);
        $radio = 'type="radio" name="payment-option" data-module-name="tlypay" id="' . $id . '" checked';
        $option = match ($variant) {
            self::HUMMINGBIRD_1 => '<section id="checkout-payment-step" class="step tab-pane collapse step--current step--reachable js-current-step active show">'
                . '<div class="step__content"><div class="payment__list"><div id="' . $id . '-container" class="payment__option">'
                . '<label class="form-check-label mb-3 d-flex align-items-center"><input class="form-check-input flex-shrink-0 my-0 me-2" ' . $radio . '>'
                . '<span class="d-flex flex-wrap gap-1 align-items-center flex-grow-1">'
                . ($logo === '' ? '' : '<img class="flex-shrink-0 me-2" src="' . $src . '" loading="lazy">') . $title . '</span></label></div>'
                . ($information === '' ? '' : '<div id="' . $id . '-additional-information" class="js-additional-information payment__definitions ps-sm-4 mt-2 additional-information">'
                    . $information . '</div>')
                . '</div></div></section>',
            self::HUMMINGBIRD_2 => '<section id="checkout-payment-step" class="step tab-pane collapse step--current js-current-step active show step--reachable">'
                . '<div class="step__content"><div class="payment-options__list"><div id="' . $id . '-container" class="payment-option">'
                . '<div class="payment-option__form-check form-check"><input class="payment-option__input form-check-input" ' . $radio . '>'
                . '<label class="payment-option__label form-check-label" for="' . $id . '">'
                . ($logo === '' ? '' : '<img class="img-fluid" src="' . $src . '" loading="lazy" alt=""> ') . $title . '</label></div>'
                . ($information === '' ? '' : '<div id="' . $id . '-additional-information" class="payment-option__additional-information js-additional-information">'
                    . $information . '</div>')
                . '</div></div></div></section>',
            default => '<section id="checkout-payment-step" class="checkout-step -current -reachable js-current-step">'
                . '<div class="content"><div class="payment-options"><div><div id="' . $id . '-container" class="payment-option clearfix">'
                . '<span class="custom-radio float-xs-left"><input ' . $radio . '><span></span></span>'
                . '<label for="' . $id . '"><span>' . $title . '</span>'
                . ($logo === '' ? '' : ' <img src="' . $src . '" loading="lazy">') . '</label></div></div>'
                . ($information === '' ? '' : '<div id="' . $id . '-additional-information" class="js-additional-information definition-list additional-information">'
                    . $information . '</div>')
                . '</div></div></section>',
        };
        // The panel sizes the frame to this row; a theme style that arrives late must not flash a scrollbar meanwhile.
        return '<style>html, body { overflow: hidden !important; }</style>'
            . '<div id="' . self::MARKER_ID . '" data-theme="' . self::esc($variant)
            . '" style="box-sizing:border-box;max-width:720px;margin:0 auto;padding:16px;">' . $option . '</div>';
    }

    private static function mac(int $shopId, int $employeeId, int $expiresAt): string
    {
        return SecretBox::fromEnvironment()->mac($shopId . '.' . $employeeId . '.' . $expiresAt, self::PURPOSE);
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
