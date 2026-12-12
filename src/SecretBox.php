<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use RuntimeException;

/** Encrypts shop-scoped settings with a key derived from PrestaShop's installation secret. */
final readonly class SecretBox
{
    private function __construct(private string $key)
    {
    }

    public static function fromEnvironment(): self
    {
        if (!defined('_COOKIE_KEY_') || !is_string(\_COOKIE_KEY_) || strlen(\_COOKIE_KEY_) < 16) {
            throw new RuntimeException('PrestaShop installation secret is unavailable');
        }
        return new self(hash_hkdf('sha256', \_COOKIE_KEY_, 32, 'TlyPay.PrestaShop.settings.v1'));
    }

    /**
     * Lowercase hex HMAC-SHA256 of a message under a key derived for one purpose, so a signed value
     * never uses the encryption key itself.
     */
    public function mac(string $message, string $purpose): string
    {
        if ($purpose === '') {
            throw new RuntimeException('Signing purpose is invalid');
        }
        return hash_hmac('sha256', $message, hash_hmac('sha256', $purpose, $this->key, true));
    }

    public function seal(string $value, string $scope): string
    {
        if ($value === '' || $scope === '') {
            throw new RuntimeException('Protected setting is invalid');
        }
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($value, 'aes-256-gcm', $this->key,
            OPENSSL_RAW_DATA, $nonce, $tag, $scope, 16);
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('Protected setting could not be encrypted');
        }
        return 'v1:' . base64_encode($nonce . $tag . $ciphertext);
    }

    public function open(string $value, string $scope): string
    {
        if ($scope === '' || !str_starts_with($value, 'v1:')) {
            throw new RuntimeException('Protected setting is invalid');
        }
        $encoded = substr($value, 3);
        $payload = base64_decode($encoded, true);
        if (!is_string($payload) || base64_encode($payload) !== $encoded
            || strlen($payload) <= 28) {
            throw new RuntimeException('Protected setting is invalid');
        }
        $plaintext = openssl_decrypt(substr($payload, 28), 'aes-256-gcm', $this->key,
            OPENSSL_RAW_DATA, substr($payload, 0, 12), substr($payload, 12, 16), $scope);
        if (!is_string($plaintext) || $plaintext === '') {
            // A changed installation secret and a mismatched shop scope both fail authentication.
            throw new \UnexpectedValueException('Protected setting could not be decrypted');
        }
        return $plaintext;
    }
}
