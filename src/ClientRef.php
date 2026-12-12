<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use RuntimeException;

/**
 * This installation's Payment reference: `ps_` and 20 random [0-9a-z] characters. It is generated on
 * the first Payment creation and saved as a global setting apart from shop connections, so
 * Disconnect and reconnect keep it. Signed Events carrying another reference belong to another
 * installation of the same TLY Store.
 */
final class ClientRef
{
    private const CONFIG_KEY = 'TLYPAY_CLIENT_REF';
    private const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyz';

    /** Returns the saved reference without creating one. */
    public static function saved(): ?string
    {
        $rows = \Db::getInstance()->executeS('SELECT `value` FROM `' . _DB_PREFIX_
            . "configuration` WHERE `name` = '" . self::CONFIG_KEY
            . "' AND `id_shop` IS NULL AND `id_shop_group` IS NULL LIMIT 2", true, false);
        if (!is_array($rows) || count($rows) > 1) {
            throw new RuntimeException('Stored client reference is invalid');
        }
        if ($rows === []) {
            return null;
        }
        $value = $rows[0]['value'] ?? null;
        if (!is_string($value) || preg_match('/\Aps_[0-9a-z]{20}\z/D', $value) !== 1) {
            throw new RuntimeException('Stored client reference is invalid');
        }
        return $value;
    }

    /** Returns the saved reference, creating it once under a database lock on first use. */
    public static function current(): string
    {
        $saved = self::saved();
        if ($saved !== null) {
            return $saved;
        }
        $db = \Db::getInstance();
        $lock = "'" . _DB_PREFIX_ . "tlypay_client_ref'";
        if ((string) $db->getValue('SELECT GET_LOCK(' . $lock . ', 10)', false) !== '1') {
            throw new RuntimeException('Client reference could not be locked');
        }
        try {
            $saved = self::saved();
            if ($saved === null) {
                $value = 'ps_';
                for ($i = 0; $i < 20; $i++) {
                    $value .= self::ALPHABET[random_int(0, 35)];
                }
                if (!\Configuration::updateGlobalValue(self::CONFIG_KEY, $value)
                    || ($saved = self::saved()) !== $value) {
                    throw new RuntimeException('Client reference could not be saved');
                }
            }
            return $saved;
        } finally {
            $db->execute('DO RELEASE_LOCK(' . $lock . ')');
        }
    }
}
