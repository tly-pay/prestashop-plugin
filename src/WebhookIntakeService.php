<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Verifies one concrete shop's signed callback before a durable inbox write. An Event of this
 * installation whose Payment is unknown replays the creating intents of its Order reference first, so
 * a Payment whose creation response was lost is bound and then processed; the Payment is looked up
 * once more afterwards, so one bound meanwhile by another path is processed too. TLY Pay's signed
 * connection check (`endpoint.ping`) for the bound Endpoint is answered with the shop's facts and a
 * signed acknowledgment without touching the inbox; any other signed event type this version does not
 * know is acknowledged and ignored.
 */
final readonly class WebhookIntakeService
{
    /**
     * @param Closure(string): void $log Writes one line to the PrestaShop log.
     * @param Closure(string, string): PublicApiClient|null $apiFactory Test transport.
     */
    public function __construct(
        private ConnectionRepository $connections,
        private EndpointRepository $endpoints,
        private WebhookEventRepository $events,
        private PaymentIntentRepository $intents,
        private Closure $log,
        private ?Closure $apiFactory = null
    ) {
    }

    /**
     * Maps one callback to its HTTP answer. A saved Event is processed once by `$process` (the
     * authoritative Payment read and order synchronization, given the cart, signed status and version)
     * and gets 204 when that succeeds; a processing failure marks the Event failed and answers a
     * retryable 503, as does a Payment of this installation whose creation replay has no outcome yet.
     * A duplicate, a reviewed Event, an Event ID saved with other content, an acknowledged foreign
     * or unknown Event and an unknown signed event type get 204; a connection check of the bound
     * Endpoint 200 with its body and acknowledgment header; a bad signature, timestamp or invalid
     * Event 401; invalid Payment fields of a local cart's Event and a malformed or mismatched
     * connection check a permanent 400; an unavailable shop binding or storage failure 503.
     *
     * @param callable(string, string): void $log Records the Event ID and reason of an own Event
     *   acknowledged without a cart (`no_intent`), saved for review (`payment_association_mismatch`)
     *   or acknowledged unsaved because its ID is saved with other content (`event_id_conflict`).
     * @param callable(int, string, int): void|null $process Processes a saved Event of a cart.
     * @param ConnectionCheck|null $check The facts a connection check is answered with.
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function respond(int $shopId, string $currentShopUrl, string $raw,
        string $eventId, string $timestamp, string $signature,
        int $nowSecs, int $toleranceSecs, callable $log, ?callable $process = null,
        ?ConnectionCheck $check = null): array
    {
        try {
            $result = $this->receive($shopId, $currentShopUrl, $raw, $eventId, $timestamp, $signature,
                $nowSecs, $toleranceSecs, $check);
        } catch (DomainException) {
            return self::status(400);
        } catch (InvalidArgumentException) {
            return self::status(401);
        } catch (Throwable) {
            return self::status(503);
        }
        if ($result['state'] === 'connection_check') {
            return ['status' => 200, 'body' => $result['body'],
                'headers' => [ConnectionCheck::ACK_HEADER => $result['ack']]];
        }
        $reason = $result['reason'] ?? null;
        if (in_array($reason, ['no_intent', WebhookEventRepository::ASSOCIATION_MISMATCH,
            WebhookEventRepository::EVENT_CONFLICT], true)) {
            $log($result['event_id'], $reason);
        }
        if ($process === null || !in_array($result['state'], ['pending', 'failed'], true)) {
            return self::status(204);
        }
        $data = json_decode($raw, true)['data'] ?? [];
        $ok = $this->processSaved($shopId, $result['cart_id'], $result['event_id'], (string) $data['status'],
            (int) $data['status_version'], $nowSecs, $process);
        return self::status($ok ? 204 : 503);
    }

    /** Live delivery and cron share the same processing, backoff and completion rules. */
    public function processSaved(int $shopId, int $cartId, string $eventId, string $status, int $version,
        int $now, callable $process): bool
    {
        try {
            $intent = $this->intents->get($shopId, $cartId);
            if ($intent === null || $this->intents->waiting($intent, $now)) {
                return false;
            }
            $process($cartId, $status, $version);
            $this->events->finish($shopId, $eventId, 'succeeded', null);
            return true;
        } catch (Throwable $e) {
            ($this->log)('TLY Pay could not process Webhook Event ' . $eventId . ' of cart ' . $cartId);
            try {
                if ($e instanceof ApiError && $e->retryDelay() > 0 && isset($intent)) {
                    $this->intents->defer($intent, $now + $e->retryDelay());
                }
                if ($e instanceof ApiError && $e->storeUnavailable()) {
                    $this->events->postpone($shopId, $eventId, $now + 3600);
                } else {
                    $this->events->finish($shopId, $eventId, 'failed', 'processing_failed');
                    $this->events->postpone($shopId, $eventId, $now + ReleaseConfig::current()->paymentRecoveryDelaySecs);
                }
            } catch (Throwable) {
                // The Event stays recoverable after a local write failure.
            }
            return false;
        }
    }

    /**
     * Verifies one callback and saves an owned Event. A connection check of the bound Endpoint returns
     * state `connection_check` with the exact answer `body` and its `ack` header value; an unknown signed
     * event type returns state `ignored` with reason `unknown_event_type`. Neither is saved.
     *
     * @return array{event_id: string, cart_id: int, state: string, reason?: string, body?: string, ack?: string}
     */
    public function receive(int $shopId, string $currentShopUrl, string $raw,
        string $eventId, string $timestamp, string $signature,
        int $nowSecs, int $toleranceSecs, ?ConnectionCheck $check = null): array
    {
        if ($shopId < 1 || $currentShopUrl === '' || $toleranceSecs < 1 || $toleranceSecs > 3600) {
            throw new RuntimeException('Webhook shop release is unavailable');
        }
        $binding = $this->connections->get($shopId);
        $endpoint = $this->endpoints->get($shopId);
        if ($binding === null || $endpoint === null
            || $binding['shop_url'] !== $currentShopUrl
            || $binding['store_id'] !== $endpoint['store_id']
            || $endpoint['url'] !== ConnectionService::webhookUrl($currentShopUrl)) {
            throw new RuntimeException('Webhook Endpoint is unavailable for this shop');
        }
        $store = StoreView::fromSavedConnection($binding);
        $secrets = [$endpoint['secret']];
        if ($endpoint['pending_secret'] !== null) {
            $secrets[] = $endpoint['pending_secret'];
        }
        $secret = WebhookVerifier::authenticate($raw, $eventId, $timestamp, $signature,
            $secrets, $nowSecs, $toleranceSecs);
        $type = WebhookVerifier::eventType($raw);
        if ($type === ConnectionCheck::EVENT_TYPE) {
            if (!hash_equals($endpoint['endpoint_id'], ConnectionCheck::endpoint($raw, $eventId))) {
                throw new DomainException('Connection check names another Webhook Endpoint');
            }
            if ($check === null) {
                throw new RuntimeException('Connection check facts are unavailable');
            }
            $body = $check->body($eventId);
            return ['event_id' => $eventId, 'cart_id' => 0, 'state' => 'connection_check', 'body' => $body,
                'ack' => ConnectionCheck::ack($secret, $timestamp, $eventId, $body)];
        }
        if ($type !== null && $type !== WebhookVerifier::PAYMENT_UPDATED) {
            // A newer sender's event type is acknowledged, so it never counts against this shop.
            return ['event_id' => $eventId, 'cart_id' => 0, 'state' => 'ignored', 'reason' => 'unknown_event_type'];
        }
        $event = WebhookVerifier::parse($raw, $eventId);
        $clientRef = ClientRef::saved();
        $received = $this->events->receive($shopId, $store, $event, $raw, $clientRef);
        if (($received['reason'] ?? null) !== 'no_intent' || $clientRef === null
            || !is_string($event['data']['order_ref'] ?? null)) {
            return $received;
        }
        if ($binding['last_err'] === 'store_identity_mismatch') {
            throw new RuntimeException('Waiting for the original Store');
        }
        $api = $this->apiFactory === null
            ? new PublicApiClient($binding['api_origin'], $binding['api_key'], 5)
            : ($this->apiFactory)($binding['api_origin'], $binding['api_key']);
        $creation = new PaymentCreationService($this->intents, $api, $clientRef, $this->log);
        $creation->recoverOrder($shopId, $binding['store_id'], $event['data']['order_ref'],
            $event['data']['payment_id']);
        // Looks the Payment up again even when no replay bound it: checkout or another Event may have
        // bound it after the first lookup.
        return $this->events->receive($shopId, $store, $event, $raw, $clientRef);
    }

    /** @return array{status: int, body: string, headers: array<string, string>} */
    private static function status(int $status): array
    {
        return ['status' => $status, 'body' => '', 'headers' => []];
    }
}
