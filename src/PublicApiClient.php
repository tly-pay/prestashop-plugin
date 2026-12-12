<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;
use RuntimeException;

/**
 * Performs bounded Public API requests: Store-scoped ones with the API Key and the unauthenticated
 * platform exchange. Responses must carry their required fields; unknown additional fields are
 * ignored for forward compatibility. Failures are ApiError with a public code and retry class.
 */
final class PublicApiClient
{
    public const ERR_CREDENTIALS = 7111;
    public const ERR_PERMISSIONS = 7112;
    public const ERR_UNAVAILABLE = 7113;
    public const ERR_NETWORK = 7114;
    /** A definitive rejection: any 4xx other than 401, 403, 408, 425 and 429. */
    public const ERR_REJECTED = 7115;
    public const PLATFORM = 'prestashop';
    private const MAX_RESPONSE_BYTES = 65536;

    /** @var callable(string, string, array<string, string>, ?string): array{status: int, body: string, headers?: array<string, string>} */
    private $send;

    /**
     * @param string $apiKey Store API Key, or '' for the unauthenticated exchange only.
     * @param callable(string, string, array<string, string>, ?string): array{status: int, body: string, headers?: array<string, string>}|null $send Test transport.
     */
    public function __construct(
        string $apiOrigin,
        private readonly string $apiKey = '',
        private readonly int $timeoutSecs = 20,
        ?callable $send = null
    ) {
        $url = parse_url($apiOrigin);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || !is_string($url['host'] ?? null)
            || filter_var($url['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($url['host'], FILTER_VALIDATE_IP) !== false
            || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || (isset($url['path']) && $url['path'] !== '/' && $url['path'] !== '')
            || (isset($url['port']) && $url['port'] !== 443)
            || ($apiKey !== '' && preg_match('/\A[\x21-\x7e]+\z/D', $apiKey) !== 1)
            || $timeoutSecs < 1) {
            throw new InvalidArgumentException('Invalid Store API connection');
        }
        $origin = rtrim($apiOrigin, '/');
        $this->send = $send ?? fn(string $method, string $path, array $headers, ?string $body): array =>
            $this->sendCurl($method, $origin . $path, $headers, $body);
    }

    public function getForShop(string $shopUrl, string $currency): StoreView
    {
        return $this->getBoundStore($shopUrl, $currency, null);
    }

    public function getBoundStore(string $shopUrl, string $currency, ?string $expected): StoreView
    {
        $view = $this->requestJson('GET', '/v1/store');
        if ($expected !== null && ($view['store_id'] ?? null) !== $expected) {
            throw new ValidationError('store_identity_mismatch');
        }
        return StoreView::forShop($view, $shopUrl, $currency);
    }

    /** Only a verified binding can establish that this Endpoint is disabled. */
    public function verifySecret(string $id, string $secret): array
    {
        if (preg_match('/\Aw[0-9a-z]{16}e\z/D', $id) !== 1 || !self::validSecrets($secret, '')) {
            throw new InvalidArgumentException('Invalid Webhook Secret verification request');
        }
        $view = $this->requestJson('POST', '/v1/webhook-endpoints/' . $id . '/verify', ['secret' => $secret]);
        if (($view['resource_id'] ?? null) !== $id || !in_array($view['status'] ?? null, ['active', 'disabled'], true)
            || !in_array($view['secret_kind'] ?? null, ['active', 'pending'], true)) {
            throw new ValidationError('invalid_webhook_binding');
        }
        return $view;
    }

    public function repairEndpoint(string $url, string $key): array
    {
        self::validateEndpointUrl($url);
        if (preg_match('/\A[0-9a-f]{64}\z/D', $key) !== 1) {
            throw new InvalidArgumentException('Invalid Webhook repair key');
        }
        $view = $this->requestJson('POST', '/v1/webhook-endpoints', ['url' => $url], $key);
        if (!is_string($view['resource_id'] ?? null) || preg_match('/\Aw[0-9a-z]{16}e\z/D', $view['resource_id']) !== 1
            || (array_key_exists('secret', $view) && !self::validSecrets($view['secret'], ''))) {
            throw new ValidationError('invalid_webhook_response');
        }
        return $view;
    }

    /**
     * Exchanges a one-time authorization code with the server-held PKCE verifier. The installed API
     * Key is offered so a lost response can be recovered without issuing another one.
     * @return array{api_key: string, webhook_endpoint_id: string, webhook_secret: string, pending_webhook_secret: string}
     */
    public function exchange(string $code, string $verifier, string $redirectUri, string $existingApiKey): array
    {
        if (preg_match('/\Apca1\.[A-Za-z0-9_.-]{1,512}\z/D', $code) !== 1
            || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $verifier) !== 1
            || ($existingApiKey !== '' && preg_match('/\A[\x21-\x7e]+\z/D', $existingApiKey) !== 1)) {
            throw new InvalidArgumentException('Invalid connection exchange request');
        }
        $view = $this->requestJson('POST', '/v1/plugins/' . self::PLATFORM . '/exchange', [
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => $redirectUri,
            'existing_api_key' => $existingApiKey,
        ]);
        if (!self::hasFields($view, ['api_key', 'webhook_endpoint_id', 'webhook_secret', 'pending_webhook_secret'])
            || !is_string($view['api_key']) || preg_match('/\A[\x21-\x7e]{16,255}\z/D', $view['api_key']) !== 1
            || !is_string($view['webhook_endpoint_id'])
            || preg_match('/\Aw[0-9a-z]{16}e\z/D', $view['webhook_endpoint_id']) !== 1
            || !self::validSecrets($view['webhook_secret'], $view['pending_webhook_secret'])) {
            throw new RuntimeException('Invalid connection exchange response');
        }
        return [
            'api_key' => $view['api_key'],
            'webhook_endpoint_id' => $view['webhook_endpoint_id'],
            'webhook_secret' => $view['webhook_secret'],
            'pending_webhook_secret' => $view['pending_webhook_secret'],
        ];
    }

    /**
     * Synchronizes the Endpoint signing Secrets, or acknowledges their durable local installation so
     * the app may confirm a rotation.
     * @return array{webhook_secret: string, pending_webhook_secret: string}
     */
    public function synchronizeConnection(string $endpointId, string $webhookUrl, string $secret, bool $acknowledge): array
    {
        if (preg_match('/\Aw[0-9a-z]{16}e\z/D', $endpointId) !== 1
            || preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $secret) !== 1) {
            throw new InvalidArgumentException('Invalid connection synchronization request');
        }
        self::validateEndpointUrl($webhookUrl);
        $view = $this->requestJson('POST', '/v1/plugins/' . self::PLATFORM . '/connection', [
            'webhook_endpoint_id' => $endpointId,
            'webhook_url' => $webhookUrl,
            'secret' => $secret,
            'acknowledge' => $acknowledge,
        ]);
        if (!self::hasFields($view, ['webhook_secret', 'pending_webhook_secret'])
            || !self::validSecrets($view['webhook_secret'], $view['pending_webhook_secret'])) {
            throw new RuntimeException('Invalid connection synchronization response');
        }
        return ['webhook_secret' => $view['webhook_secret'],
            'pending_webhook_secret' => $view['pending_webhook_secret']];
    }

    /** A null `client_ref` replays an intent saved before it was stored, unchanged. */
    public function createPayment(
        string $orderRef,
        string $currency,
        string $amountRaw,
        string $checkoutOrigin,
        ?string $clientRef,
        string $idempotencyKey,
        ?string $returnUrl = null
    ): string
    {
        $body = self::paymentRequestJson($orderRef, $currency, $amountRaw, $checkoutOrigin, $clientRef, $returnUrl);
        if (preg_match('/\A[0-9a-f]{32}\z/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Invalid Payment idempotency key');
        }
        $view = $this->requestJson('POST', '/v1/payments', $body, $idempotencyKey);
        if (!self::hasFields($view, ['payment_id'])
            || !is_string($view['payment_id'])
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $view['payment_id']) !== 1) {
            throw new RuntimeException('Invalid Payment creation response');
        }
        return $view['payment_id'];
    }

    /**
     * Frozen cart request; the installation `client_ref` is added only to the outbound body. An
     * embedded intent carries the shop Origin the Widget opens from and the buyer's return URL on that
     * host; a hosted intent (empty Origin) carries the return URL the Hosted page links back to, or
     * none when it was saved before hosted requests had one.
     */
    public static function paymentRequestJson(
        string $orderRef,
        string $currency,
        string $amountRaw,
        string $checkoutOrigin,
        ?string $clientRef = null,
        ?string $returnUrl = null
    ): string {
        if ($orderRef === '' || trim($orderRef) === '' || strlen($orderRef) > 255
            || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
            || preg_match('/\A[1-9][0-9]{0,77}\z/D', $amountRaw) !== 1
            || ($clientRef !== null && preg_match('/\Aps_[0-9a-z]{20}\z/D', $clientRef) !== 1)
            || ($checkoutOrigin !== '' && $returnUrl === null)) {
            throw new InvalidArgumentException('Invalid Payment creation request');
        }
        $request = [
            'order_ref' => $orderRef,
            'source_amount' => [
                'kind' => 'fiat',
                'currency' => $currency,
                'amount_raw' => $amountRaw,
            ],
        ];
        if ($returnUrl !== null) {
            $return = parse_url($returnUrl);
            if (!is_array($return) || ($return['scheme'] ?? null) !== 'https'
                || !is_string($return['host'] ?? null) || $return['host'] === ''
                || isset($return['user']) || isset($return['pass']) || isset($return['fragment'])
                || strlen($returnUrl) > 2048) {
                throw new InvalidArgumentException('Invalid Payment creation request');
            }
        }
        if ($checkoutOrigin !== '') {
            $origin = parse_url($checkoutOrigin);
            if (!is_array($origin) || ($origin['scheme'] ?? null) !== 'https'
                || !is_string($origin['host'] ?? null)
                || filter_var($origin['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
                || filter_var($origin['host'], FILTER_VALIDATE_IP) !== false
                || isset($origin['user']) || isset($origin['pass'])
                || isset($origin['query']) || isset($origin['fragment'])
                || (isset($origin['path']) && $origin['path'] !== '')
                || (isset($origin['port']) && $origin['port'] !== 443)
                || ($return['host'] ?? null) !== $origin['host']) {
                throw new InvalidArgumentException('Invalid Payment creation request');
            }
            $request['checkout_origin'] = $checkoutOrigin;
        }
        if ($returnUrl !== null) {
            $request['return_url'] = $returnUrl;
        }
        if ($clientRef !== null) {
            $request['client_ref'] = $clientRef;
        }
        return json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> */
    public function getPayment(string $paymentId): array
    {
        if (preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
        $view = $this->requestJson('GET', '/v1/payments/' . $paymentId);
        return self::validatePaymentView($view, $paymentId);
    }

    /** @return array<string, mixed> */
    public function cancelPayment(string $paymentId): array
    {
        if (preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
        $view = $this->requestJson('POST', '/v1/payments/' . $paymentId . '/cancel');
        $payment = self::validatePaymentView($view, $paymentId);
        if (!in_array($payment['status'], ['cancelled', 'expired'], true)) {
            throw new RuntimeException('Payment cancellation was not confirmed');
        }
        return $payment;
    }

    /** @param array<string, mixed> $view @return array<string, mixed> */
    private static function validatePaymentView(array $view, string $paymentId): array
    {
        if (!self::hasFields($view, [
            'payment_id', 'order_ref', 'status', 'status_version', 'source_amount',
            'created_at', 'activated_at', 'payment_expires_at', 'updated_at',
        ]) || $view['payment_id'] !== $paymentId
            || ($view['order_ref'] !== null && !is_string($view['order_ref']))
            || !in_array($view['status'], [
                'open', 'partially_paid', 'paid', 'overpaid', 'expired', 'cancelled', 'review_required',
            ], true)
            || !is_int($view['status_version']) || $view['status_version'] < 1
            || !is_array($view['source_amount']) || array_is_list($view['source_amount'])
            || !self::hasFields($view['source_amount'], ['kind', 'currency', 'amount_raw', 'decimals'])
            || $view['source_amount']['kind'] !== 'fiat'
            || !is_string($view['source_amount']['currency'])
            || preg_match('/\A[A-Z]{3}\z/D', $view['source_amount']['currency']) !== 1
            || !is_string($view['source_amount']['amount_raw'])
            || preg_match('/\A[1-9][0-9]{0,77}\z/D', $view['source_amount']['amount_raw']) !== 1
            || !is_int($view['source_amount']['decimals'])
            || $view['source_amount']['decimals'] < 0 || $view['source_amount']['decimals'] > 18
            || !self::validTime($view['created_at'])
            || ($view['activated_at'] !== null && !self::validTime($view['activated_at']))
            || !self::validTime($view['payment_expires_at'])
            || !self::validTime($view['updated_at'])
            || !array_key_exists('client_ref', $view)
            || ($view['client_ref'] !== null && (!is_string($view['client_ref'])
                || preg_match('/\A[a-z]{2}_[0-9a-z]{20}\z/D', $view['client_ref']) !== 1))) {
            throw new RuntimeException('Invalid Payment query response');
        }
        return $view;
    }

    private static function validTime(mixed $value): bool
    {
        if (!is_string($value) || preg_match(
            '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]+)?(?:Z|[+-][0-9]{2}:[0-9]{2})\z/D',
            $value
        ) !== 1) {
            return false;
        }
        try {
            new \DateTimeImmutable($value);
            $errors = \DateTimeImmutable::getLastErrors();
            return $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
        } catch (\Exception) {
            return false;
        }
    }

    private static function validSecrets(mixed $secret, mixed $pending): bool
    {
        return is_string($secret) && preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $secret) === 1
            && is_string($pending)
            && ($pending === '' || (preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $pending) === 1
                && $pending !== $secret));
    }

    public static function validateEndpointUrl(string $url): void
    {
        $parsed = parse_url($url);
        if (!is_array($parsed) || ($parsed['scheme'] ?? null) !== 'https'
            || !is_string($parsed['host'] ?? null)
            || filter_var($parsed['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($parsed['host'], FILTER_VALIDATE_IP) !== false
            || isset($parsed['user']) || isset($parsed['pass'])
            || isset($parsed['query']) || isset($parsed['fragment'])
            || (isset($parsed['port']) && $parsed['port'] !== 443)
            || strlen($url) > 2048) {
            throw new InvalidArgumentException('Invalid Webhook Endpoint request');
        }
    }

    /** @param array<mixed> $view @param list<string> $fields */
    private static function hasFields(array $view, array $fields): bool
    {
        foreach ($fields as $field) {
            if (!array_key_exists($field, $view)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, mixed>|string|null $payload @return array<string, mixed> */
    private function requestJson(string $method, string $path, array|string|null $payload = null, ?string $idempotencyKey = null): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($this->apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        } elseif (!str_ends_with($path, '/exchange')) {
            throw new ApiError('unauthorized', false, null, null, self::ERR_CREDENTIALS);
        }
        $body = null;
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
            $body = is_string($payload) ? $payload : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $response = ($this->send)($method, $path, $headers, $body);
        $status = is_array($response) ? ($response['status'] ?? null) : null;
        $responseBody = is_array($response) && is_string($response['body'] ?? null) ? $response['body'] : '';
        $retryable = in_array($status, [408, 425, 429], true) || (is_int($status) && $status >= 500);
        $retryAfter = $retryable ? self::retryAfterSecs($response['headers']['retry-after'] ?? null) : null;
        if ($status !== 200 || strlen($responseBody) > self::MAX_RESPONSE_BYTES) {
            $decoded = json_decode($responseBody, true);
            $publicCode = is_array($decoded) && is_string($decoded['err'] ?? null)
                && preg_match('/\A[a-z0-9_]{1,64}\z/D', $decoded['err']) === 1 ? $decoded['err'] : null;
            $code = match (true) {
                $status === 401 => self::ERR_CREDENTIALS,
                $status === 403 => self::ERR_PERMISSIONS,
                $retryable => self::ERR_UNAVAILABLE,
                is_int($status) && $status >= 400 && $status < 500 => self::ERR_REJECTED,
                default => 0,
            };
            throw new ApiError($publicCode ?? match ($code) {
                self::ERR_CREDENTIALS => 'unauthorized',
                self::ERR_PERMISSIONS => 'forbidden',
                self::ERR_UNAVAILABLE => 'unavailable',
                self::ERR_REJECTED => 'request_failed',
                default => 'invalid_response',
            }, $retryable, is_int($status) ? $status : null, $retryAfter, $code);
        }
        $view = json_decode($responseBody, true, 32);
        if (!is_array($view) || array_is_list($view)) {
            // A success status without a JSON object is a transport or proxy problem, not a rejection.
            throw new ApiError('invalid_response', true, 200, null, 0, 'Invalid Public API response');
        }
        return $view;
    }

    /** Reads a `Retry-After` header as a nonnegative delay; unparseable values are ignored. */
    public static function retryAfterSecs(mixed $header): ?int
    {
        if (!is_string($header) || trim($header) === '') {
            return null;
        }
        $header = trim($header);
        if (preg_match('/\A[0-9]{1,9}\z/D', $header) === 1) {
            return (int) $header;
        }
        $at = strtotime($header);
        return $at === false ? null : max(0, $at - time());
    }

    /** @param array<string, string> $headers @return array{status: int, body: string, headers: array<string, string>} */
    private function sendCurl(string $method, string $url, array $headers, ?string $requestBody): array
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new ApiError('upstream_unavailable', true, null, null, self::ERR_NETWORK);
        }
        $body = '';
        $responseHeaders = [];
        try {
            $options = [
                CURLOPT_HTTPHEADER => array_map(
                    static fn(string $name, string $value): string => $name . ': ' . $value,
                    array_keys($headers),
                    array_values($headers)
                ),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => min(5, $this->timeoutSecs),
                CURLOPT_TIMEOUT => $this->timeoutSecs,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                    if (preg_match('/\A([A-Za-z0-9-]+):\s*(.*?)\s*\z/D', rtrim($line, "\r\n"), $match) === 1) {
                        $responseHeaders[strtolower($match[1])] = $match[2];
                    }
                    return strlen($line);
                },
            ];
            if ($method === 'POST') {
                $options[CURLOPT_POST] = true;
                // A POST without a body (the Payment cancellation) sends an empty one with Content-Length 0;
                // without POSTFIELDS libcurl would read the body from the read callback, chunked.
                $options[CURLOPT_POSTFIELDS] = $requestBody ?? '';
            } elseif ($method === 'GET' && $requestBody === null) {
                $options[CURLOPT_HTTPGET] = true;
            } else {
                throw new InvalidArgumentException('Invalid Public API request');
            }
            if (!curl_setopt_array($curl, $options) || !curl_exec($curl)) {
                if (curl_errno($curl) === CURLE_WRITE_ERROR) {
                    throw new RuntimeException('Public API request failed');
                }
                throw new ApiError('upstream_unavailable', true, null, null, self::ERR_NETWORK);
            }
            return ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => $body,
                'headers' => $responseHeaders];
        } finally {
            curl_close($curl);
        }
    }
}
