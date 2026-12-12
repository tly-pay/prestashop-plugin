<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

/**
 * The checkout icons of the "Crypto payment" option. The options are the fixed catalog of coins TLY
 * Pay supports, followed by any other mark the connected Store accepts (Store order) and any other
 * saved mark. Each asset maps to a mark (`USDT0` uses `usdt`, any other symbol its lowercase symbol),
 * so assets sharing a mark show one icon. The setting `TLYPAY_CHECKOUT_ICONS` (per shop, JSON list of
 * marks) is the merchant's selection; while never saved it is every mark the Store accepts, and an
 * explicit empty list shows no icons. Checkout shows every selected mark in option order, whether or
 * not the Store accepts it. PrestaShop renders exactly one logo image per payment option, so the row
 * is composed into one SVG data URI that embeds the bundled artwork.
 */
final class AssetIcons
{
    /** Coins TLY Pay supports, in the order checkout shows their icons; USDT0 shares `usdt`. */
    public const CATALOG = ['usdt', 'usdc', 'dai', 'eth', 'btc', 'bnb', 'pol', 'trx', 'ltc'];
    public const DIR = __DIR__ . '/../views/img/coins/';
    private const SIZE = 24;
    private const GAP = 4;
    private const CONFIG_KEY = 'TLYPAY_CHECKOUT_ICONS';
    private const MARK_PATTERN = '/\A[a-z0-9_]{1,32}\z/D';
    /** Symbols that use another asset's mark, as the platform's icon keys do: USDT0 (Arbitrum One) is Tether USD. */
    private const ASSET_MARKS = ['USDT0' => 'usdt'];

    public static function mark(string $symbol): string
    {
        return self::ASSET_MARKS[strtoupper($symbol)] ?? strtolower($symbol);
    }

    /**
     * The icon options in the order checkout shows them: the catalog, then the Store's other marks in
     * Store order, then other chosen marks, so every chosen mark stays listed and can be unchecked.
     * `label` is the uppercase mark (USDT also covers USDT0), `file` the bundled `<mark>.svg` or the
     * generic `coin.svg`, and `accepted` whether the Store accepts the mark now.
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param array<mixed> $chosen
     * @return list<array{mark: string, label: string, file: string, accepted: bool}>
     */
    public static function options(array $assets, array $chosen = []): array
    {
        $accepted = self::storeMarks($assets);
        $options = [];
        foreach (array_unique(array_merge(self::CATALOG, $accepted, self::sanitize($chosen))) as $mark) {
            $options[] = ['mark' => $mark, 'label' => strtoupper($mark),
                'file' => is_file(self::DIR . $mark . '.svg') ? $mark . '.svg' : 'coin.svg',
                'accepted' => in_array($mark, $accepted, true)];
        }
        return $options;
    }

    /**
     * The marks the Store accepts now, in option order: the selection while none was saved and the one
     * "Sync with TLY Pay store" saves.
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    public static function accepted(array $assets): array
    {
        return array_column(array_filter(self::options($assets),
            static fn(array $option): bool => $option['accepted']), 'mark');
    }

    /**
     * The icons shown at checkout: every selected option, accepted by the Store or not, in option order.
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param list<string> $selection
     * @return list<array{mark: string, label: string, file: string, accepted: bool}>
     */
    public static function shown(array $assets, array $selection): array
    {
        return array_values(array_filter(self::options($assets, $selection),
            static fn(array $option): bool => in_array($option['mark'], $selection, true)));
    }

    /**
     * The saved marks of a shop, which may be none, or every mark the Store accepts while never saved.
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    public static function selection(int $shopId, array $assets): array
    {
        $saved = \Configuration::get(self::CONFIG_KEY, null, null, $shopId);
        $marks = is_string($saved) ? json_decode($saved, true) : null;
        return is_array($marks) && array_is_list($marks) ? self::sanitize($marks) : self::accepted($assets);
    }

    /**
     * Saves the sanitized marks of a shop; they replace the selection, and an empty list is kept as an
     * explicit choice.
     * @param array<mixed> $marks
     */
    public static function save(int $shopId, array $marks): void
    {
        if (!\Configuration::updateValue(self::CONFIG_KEY, json_encode(self::sanitize($marks), JSON_THROW_ON_ERROR),
            false, null, $shopId)) {
            throw new \RuntimeException('Checkout icons could not be saved');
        }
    }

    /**
     * Lowercase marks of `[a-z0-9_]{1,32}` in their order, without duplicates; other entries are dropped.
     * @param array<mixed> $marks
     * @return list<string>
     */
    public static function sanitize(array $marks): array
    {
        $clean = [];
        foreach ($marks as $mark) {
            $mark = is_string($mark) ? strtolower(trim($mark)) : '';
            if (preg_match(self::MARK_PATTERN, $mark) === 1 && !in_array($mark, $clean, true)) {
                $clean[] = $mark;
            }
        }
        return $clean;
    }

    /**
     * One SVG data URI with the icon row, or '' without icons.
     * @param list<array{mark: string, label: string, file: string, accepted: bool}> $icons
     */
    public static function logo(array $icons): string
    {
        if ($icons === []) {
            return '';
        }
        $width = count($icons) * (self::SIZE + self::GAP) - self::GAP;
        $parts = [];
        foreach ($icons as $index => $icon) {
            $parts[] = '<image x="' . ($index * (self::SIZE + self::GAP)) . '" y="0" width="' . self::SIZE
                . '" height="' . self::SIZE . '" href="data:image/svg+xml;base64,'
                . base64_encode((string) file_get_contents(self::DIR . $icon['file'])) . '"/>';
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . self::SIZE
            . '" viewBox="0 0 ' . $width . ' ' . self::SIZE . '" role="img" aria-label="'
            . htmlspecialchars(implode(', ', array_column($icons, 'label')), ENT_QUOTES, 'UTF-8') . '">'
            . implode('', $parts) . '</svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Marks of the payable assets, deduplicated in Store order. A mark outside `[a-z0-9_]{1,32}` cannot
     * be saved and would name a file outside the coins directory, so it is left out.
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    private static function storeMarks(array $assets): array
    {
        $marks = [];
        foreach ($assets as $asset) {
            $mark = self::mark($asset['symbol']);
            if (preg_match(self::MARK_PATTERN, $mark) === 1 && !in_array($mark, $marks, true)) {
                $marks[] = $mark;
            }
        }
        return $marks;
    }
}
