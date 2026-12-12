<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use RuntimeException;

/**
 * Connects a shop to the merchant's TLY Pay account: the back office starts an authorization with a
 * random state and PKCE verifier kept server-side, the app redirects to the public module callback
 * with a short-lived code, the callback records the code and returns into the back office, which
 * exchanges it server-to-server and installs the credentials. Exchanged credentials are kept on the
 * pending record until installed, so a lost response is retried without another code.
 */
final class ConnectFlow
{
    public const WINDOW_NAME = 'tlypay-ps-connect';
    public const CHANNEL = 'tlypay-ps-connect';
    public const STORAGE_KEY = 'tlypay-ps-connect-result';
    public const RESULT_TYPE = 'tlypay-ps-connect-result';

    /** @var callable(string, string, int): PublicApiClient */
    private $apiFactory;
    private string $attempt = '';

    /** Only the public tab nonce is echoed. The server contributes at least 160 random state bits. */
    public function forPopup(string $attempt): self
    {
        $flow = clone $this;
        if (preg_match('/\A[0-9a-f]{16}\z/D', $attempt) === 1) {
            $flow->attempt = $attempt;
        }
        return $flow;
    }

    /** @param callable(string, string, int): PublicApiClient|null $apiFactory Test transport. */
    public function __construct(
        private readonly PendingAuthorization $pending,
        private readonly ConnectionRepository $connections,
        private readonly ConnectionService $service,
        ?callable $apiFactory = null
    ) {
        $this->apiFactory = $apiFactory ?? static fn(string $origin, string $key, int $timeout): PublicApiClient =>
            new PublicApiClient($origin, $key, $timeout);
    }

    /**
     * Starts an authorization and returns the consent page URL to open. `$adminUrl` is the back office
     * Settings URL (with its token) the public callback returns to.
     * @throws ValidationError `connection_unavailable`, `https_required`, `webhook_route_invalid` or `persistence_failed`.
     */
    public function start(int $shopId, string $shopUrl, string $currency, int $employeeId, bool $popup,
        string $adminUrl, bool $friendlyUrls, int $nowSecs): string
    {
        try {
            $release = ReleaseConfig::current();
        } catch (RuntimeException) {
            throw new ValidationError('connection_unavailable');
        }
        $webhookUrl = ConnectionService::webhookUrl($shopUrl);
        if (!$friendlyUrls) {
            throw new ValidationError('webhook_route_invalid');
        }
        $record = [
            'state' => $this->attempt . substr(self::token(), strlen($this->attempt)),
            'api_origin' => $release->apiOrigin,
            'redirect_uri' => ConnectionService::callbackUrl($shopUrl),
            'retry_at' => 0,
            'verifier' => self::token(),
            'employee_id' => $employeeId,
            'expires_at' => $nowSecs + $release->connectionTtlSecs,
            'popup' => $popup,
            'admin_url' => $adminUrl,
            'code' => '',
            'credentials' => null,
        ];
        try {
            $this->pending->put($shopId, $record);
            $connection = $this->connections->get($shopId);
        } catch (RuntimeException) {
            throw new ValidationError('persistence_failed');
        }
        return $release->connectUrl() . '?' . http_build_query([
            'state' => $record['state'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $record['verifier'], true)), '+/', '-_'), '='),
            'redirect_uri' => $record['redirect_uri'],
            'webhook_url' => $webhookUrl,
            'currency' => $currency,
            'bound_store_id' => $connection['store_id'] ?? '',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Records the code the app returned to the public callback. Names the back office URL to continue
     * at (`next`), or, when the flow ends at the callback, leaves `next` empty and names the result the
     * public page relays: a cancel or a rejected code of a popup flow, and any return without a matching
     * pending authorization (expired or unknown state, window unknown). A tab flow that ends continues
     * to the Settings tab with the result.
     * @return array{next: string, result: string}
     */
    public function callback(int $shopId, string $state, string $code, int $nowSecs): array
    {
        $pending = $this->pending->get($shopId, $nowSecs);
        if ($pending === null || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $state) !== 1
            || $pending['api_origin'] !== ReleaseConfig::current()->apiOrigin
            || !hash_equals($pending['state'], $state)) {
            return ['next' => '', 'result' => 'connection_expired'];
        }
        $adminUrl = $pending['admin_url'] . (str_contains($pending['admin_url'], '?') ? '&' : '?');
        if ($code === '') {
            $this->pending->replace($shopId, $pending, null);
            return self::ended('connection_cancelled', $pending['popup'], $adminUrl);
        }
        if (preg_match('/\Apca1\.[A-Za-z0-9_.-]{1,512}\z/D', $code) !== 1
            || ($pending['code'] !== '' && !hash_equals($pending['code'], $code))) {
            return self::ended('connection_expired', $pending['popup'], $adminUrl);
        }
        if ($pending['code'] === '') {
            if (!$this->pending->replace($shopId, $pending, ['code' => $code] + $pending)) {
                return ['next' => '', 'result' => 'connection_expired'];
            }
        }
        return ['next' => $adminUrl . 'tly_state=' . rawurlencode($state), 'result' => ''];
    }

    /**
     * Exchanges the recorded code and installs the credentials for the employee who started the
     * authorization; also serves Retry with the same authorization. Without a matching pending
     * authorization the window the flow ran in is unknown (popup null).
     * @return array{result: string, retry: string, popup: bool|null} Feedback code, the state to retry with, and whether the flow runs in the popup.
     */
    public function complete(int $shopId, string $shopUrl, string $currency, int $employeeId, string $state,
        int $nowSecs): array
    {
        $pending = $this->pending->get($shopId, $nowSecs);
        if ($pending === null || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $state) !== 1
            || $pending['api_origin'] !== ReleaseConfig::current()->apiOrigin
            || !hash_equals($pending['state'], $state) || $pending['employee_id'] !== $employeeId
            || $pending['redirect_uri'] !== ConnectionService::callbackUrl($shopUrl)) {
            return ['result' => 'connection_expired', 'retry' => '', 'popup' => null];
        }
        $popup = $pending['popup'];
        if ($pending['retry_at'] > $nowSecs) {
            return ['result' => 'upstream_unavailable', 'retry' => $state, 'popup' => $popup];
        }
        $started = time();
        if ($pending['code'] === '') {
            $this->pending->replace($shopId, $pending, null);
            return ['result' => 'connection_expired', 'retry' => '', 'popup' => $popup];
        }
        try {
            $this->exchangeAndInstall($shopId, $shopUrl, $currency, $pending, $nowSecs);
        } catch (ValidationError $err) {
            $nowSecs += time() - $started;
            if ($this->pending->get($shopId, $nowSecs) !== $pending
                || $pending['api_origin'] !== ReleaseConfig::current()->apiOrigin) {
                return ['result' => 'connection_expired', 'retry' => '', 'popup' => $popup];
            }
            if (!$err->worthRetrying()) {
                $this->pending->replace($shopId, $pending, null);
                return ['result' => $err->publicCode, 'retry' => '', 'popup' => $popup];
            }
            if ($err->retryAfterSecs !== null) {
                $next = ['retry_at' => $nowSecs + min(3600, $err->retryAfterSecs)] + $pending;
                if (!$this->pending->replace($shopId, $pending, $next)) {
                    return ['result' => 'connection_expired', 'retry' => '', 'popup' => $popup];
                }
            }
            return ['result' => $err->publicCode, 'retry' => $state, 'popup' => $popup];
        }
        if (!$this->pending->replace($shopId, $pending, null)) {
            return ['result' => 'connection_expired', 'retry' => '', 'popup' => $popup];
        }
        return ['result' => 'saved', 'retry' => '', 'popup' => $popup];
    }

    /** Forgets the local connection and any pending authorization. */
    public function disconnect(int $shopId): void
    {
        $this->service->disconnect($shopId);
    }

    /** @param array<string, mixed> $pending */
    private function exchangeAndInstall(int $shopId, string $shopUrl, string $currency, array &$pending, int $nowSecs): void
    {
        $started = time();
        if ($pending['credentials'] === null) {
            try {
                $existing = $this->connections->get($shopId);
            } catch (RuntimeException) {
                $existing = null;
            }
            $api = ($this->apiFactory)(ReleaseConfig::current()->apiOrigin, '', 20);
            try {
                $credentials = $api->exchange($pending['code'], $pending['verifier'],
                    ConnectionService::callbackUrl($shopUrl), $existing['api_key'] ?? '');
            } catch (ApiError $err) {
                throw ValidationError::fromApi($err);
            } catch (RuntimeException) {
                throw new ValidationError('invalid_response');
            }
            try {
                $next = ['credentials' => $credentials] + $pending;
                if (!$this->pending->replace($shopId, $pending, $next)) {
                    throw new ValidationError('connection_expired');
                }
                $pending = $next;
            } catch (ValidationError $err) {
                throw $err;
            } catch (RuntimeException) {
                throw new ValidationError('persistence_failed');
            }
        }
        $guard = function () use ($shopId, $pending, $nowSecs, $started): void {
            if ($this->pending->get($shopId, $nowSecs + (time() - $started)) !== $pending
                || $pending['api_origin'] !== ReleaseConfig::current()->apiOrigin) {
                throw new ValidationError('connection_expired');
            }
        };
        $guard();
        $this->service->installAuthorized($shopId, $shopUrl, $currency, $pending['credentials'], $nowSecs, $guard);
    }

    /**
     * A flow that ends at the public callback: the popup relays the result there and closes, the tab
     * continues to the Settings tab with it.
     * @return array{next: string, result: string}
     */
    private static function ended(string $result, bool $popup, string $adminUrl): array
    {
        return ['next' => $popup ? '' : $adminUrl . 'tly_result=' . $result, 'result' => $result];
    }

    /** A 256-bit base64url token: the browser state or the PKCE verifier. */
    private static function token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
