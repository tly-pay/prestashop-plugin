<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use RuntimeException;

/**
 * A failed Public API request: a stable public code (the `err` of the response body when present),
 * whether the request may be retried, and the wait the server announced. The legacy ERR_* code of
 * PublicApiClient stays in getCode().
 */
final class ApiError extends RuntimeException
{
    public function storeUnavailable(): bool
    {
        return $this->publicCode === 'store_unavailable' || in_array($this->httpStatus, [401, 403], true);
    }

    public function retryDelay(): int
    {
        return max($this->storeUnavailable() ? 3600 : 0, min(86400, $this->retryAfterSecs ?? 0));
    }

    public function __construct(
        public readonly string $publicCode,
        public readonly bool $retryable,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfterSecs = null,
        int $code = 0,
        string $msg = 'Public API request failed'
    ) {
        parent::__construct($msg, $code);
    }
}
