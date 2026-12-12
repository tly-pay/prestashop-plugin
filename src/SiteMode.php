<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;
use RuntimeException;

/**
 * The TLY Pay site of this installation, chosen under Settings > Advanced: the packaged site
 * (`standard`, default) or the packaged shared test site (`test`). Changing it keeps the saved
 * connection; the shop reconnects to the other site.
 */
final class SiteMode
{
    public const STANDARD = 'standard';
    public const TEST = 'test';
    public const MODES = [self::STANDARD, self::TEST];
    private const CONFIG_KEY = 'TLYPAY_SITE_MODE';

    /** The stored site; standard when missing, unknown or without PrestaShop settings (CLI, verifiers). */
    public static function get(): string
    {
        if (!class_exists(\Configuration::class)) {
            return self::STANDARD;
        }
        $mode = \Configuration::getGlobalValue(self::CONFIG_KEY);
        return in_array($mode, self::MODES, true) ? $mode : self::STANDARD;
    }

    public static function set(string $mode): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Invalid site mode');
        }
        if (!\Configuration::updateGlobalValue(self::CONFIG_KEY, $mode)) {
            throw new RuntimeException('Site mode could not be saved');
        }
    }
}
