<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use RuntimeException;

/** A connection step that failed with a public feedback code and a retry classification. */
final class ValidationError extends RuntimeException
{
    private bool $rejected = false;

    public function __construct(
        public readonly string $publicCode,
        public readonly bool $retryable = false,
        public readonly ?int $retryAfterSecs = null
    ) {
        parent::__construct('Connection validation failed: ' . $publicCode);
    }

    public static function fromApi(ApiError $err, ?string $publicCode = null): self
    {
        $failure = new self($publicCode ?? $err->publicCode, $err->retryable, $err->retryAfterSecs);
        $failure->rejected = !$err->retryable && $err->httpStatus >= 400 && $err->httpStatus < 500;
        return $failure;
    }

    /**
     * Whether another attempt with the same authorization can succeed: a lost response, an outage or
     * a Store problem the merchant can correct keeps the retry; a rejected authorization, binding or
     * platform rule is final.
     */
    public function worthRetrying(): bool
    {
        if ($this->rejected || str_starts_with($this->publicCode, 'platform_')
            || in_array($this->publicCode, ['unauthorized', 'forbidden', 'not_found'], true)) {
            return false;
        }
        return $this->retryable || in_array($this->publicCode, [
            'store_inactive', 'currency_mismatch', 'persistence_failed',
        ], true);
    }
}
