<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

/**
 * The text of the "Crypto payment" option beside its checkout icons. The title is the merchant's plain
 * text (`TLYPAY_CHECKOUT_TITLE` per shop, at most 40 characters) or the translated default while none
 * is saved. The sentence that names the coins under the title is off unless the merchant turns it on
 * (`TLYPAY_CHECKOUT_COIN_NAMES` per shop); it always agrees with the icons: the labels of the icons
 * shown, or of the coins the Store accepts while no icon is selected, and the generic sentence while
 * the Store accepts none either. `$text` holds the translated patterns of the module's shop domain
 * (`Tlypay::checkoutText()`), so this class and the settings script compose the same sentence.
 */
final class CheckoutAppearance
{
    /** Longest checkout title a merchant may set, in characters. */
    public const TITLE_MAX_LENGTH = 40;
    private const TITLE_KEY = 'TLYPAY_CHECKOUT_TITLE';
    private const NAMES_KEY = 'TLYPAY_CHECKOUT_COIN_NAMES';

    /**
     * The custom title to store for a merchant's text: plain text on one line of at most
     * TITLE_MAX_LENGTH characters, or '' when it is empty or equals the default title, which then stays
     * translated.
     */
    public static function sanitizeTitle(string $title, string $default): string
    {
        $plain = preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', strip_tags($title));
        $plain = trim(mb_substr(trim((string) $plain), 0, self::TITLE_MAX_LENGTH, 'UTF-8'));
        return $plain === $default ? '' : $plain;
    }

    /** The title of the option: the merchant's text as entered, or the translated default. */
    public static function title(int $shopId, string $default): string
    {
        $saved = \Configuration::get(self::TITLE_KEY, null, null, $shopId);
        $custom = is_string($saved) ? self::sanitizeTitle($saved, $default) : '';
        return $custom === '' ? $default : $custom;
    }

    /** Saves the merchant's title; an empty or default title stores no text. */
    public static function saveTitle(int $shopId, string $title, string $default): void
    {
        if (!\Configuration::updateValue(self::TITLE_KEY, self::sanitizeTitle($title, $default), false, null, $shopId)) {
            throw new \RuntimeException('Checkout title could not be saved');
        }
    }

    /** Whether the coin names are shown under the title; off unless saved on. */
    public static function showsCoinNames(int $shopId): bool
    {
        return \Configuration::get(self::NAMES_KEY, null, null, $shopId) === '1';
    }

    public static function saveCoinNames(int $shopId, bool $shown): void
    {
        if (!\Configuration::updateValue(self::NAMES_KEY, $shown ? '1' : '0', false, null, $shopId)) {
            throw new \RuntimeException('Checkout coin names could not be saved');
        }
    }

    /**
     * Joins labels with the translated list patterns: "USDT", "USDT and USDC", "USDT, USDC and DAI".
     * @param list<string> $labels
     * @param array{listBetween: string, listLast: string} $text
     */
    public static function join(array $labels, array $text): string
    {
        $list = (string) array_shift($labels);
        foreach ($labels as $index => $label) {
            $list = $index === count($labels) - 1
                ? strtr($text['listLast'], ['%list%' => $list, '%last%' => $label])
                : strtr($text['listBetween'], ['%list%' => $list, '%next%' => $label]);
        }
        return $list;
    }

    /**
     * The sentence that names the coins: every icon shown, in icon order; the coins the Store accepts
     * while no icon is selected; the generic sentence while it accepts none.
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param list<string> $selection
     * @param array{coinNames: string, generic: string, listBetween: string, listLast: string} $text
     */
    public static function coinNames(array $assets, array $selection, array $text): string
    {
        $labels = array_column(AssetIcons::shown($assets, $selection), 'label');
        if ($labels === []) {
            $labels = array_map('strtoupper', AssetIcons::accepted($assets));
        }
        return $labels === [] ? $text['generic'] : strtr($text['coinNames'], ['%coins%' => self::join($labels, $text)]);
    }
}
