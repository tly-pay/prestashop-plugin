<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use DomainException;
use JsonException;

/**
 * Answer to TLY Pay's signed connection check. TLY Pay sends one `endpoint.ping` to the shop's Webhook
 * route when a connection is established. After the usual request, connection and signature checks the
 * module answers 200 with its facts and an acknowledgment signed with the Secret that verified the
 * request, which proves that this module, not a cache or a security page, answered. Nothing is stored
 * and the Event Inbox is not touched.
 */
final readonly class ConnectionCheck
{
    public const EVENT_TYPE = 'endpoint.ping';
    public const ACK_HEADER = 'X-TLY-Webhook-Ack';

    /**
     * @param string $platformVersion The PrestaShop version (`_PS_VERSION_`).
     * @param bool $gatewayEnabled Whether the module, the shop's native payment method switch, is enabled.
     */
    public function __construct(
        public string $pluginVersion,
        public string $platformVersion,
        public bool $gatewayEnabled
    ) {
    }

    /**
     * Validates a verified `endpoint.ping` envelope and returns the Webhook Endpoint it names. A malformed
     * envelope or a body Event ID other than the header's is a permanent 400 (DomainException).
     */
    public static function endpoint(string $rawBody, string $headerId): string
    {
        try {
            $event = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainException('Invalid connection check', 0, $e);
        }
        if (!is_array($event) || array_is_list($event)
            || ($event['schema_version'] ?? null) !== '1'
            || ($event['event_type'] ?? null) !== self::EVENT_TYPE
            || ($event['event_id'] ?? null) !== $headerId
            || !is_array($event['data'] ?? null) || array_is_list($event['data'])
            || !is_string($event['data']['webhook_endpoint_id'] ?? null)) {
            throw new DomainException('Invalid connection check');
        }
        return $event['data']['webhook_endpoint_id'];
    }

    /** The exact answer: `{"event_id","platform","plugin_version","platform_version","gateway_enabled"}`. */
    public function body(string $eventId): string
    {
        return json_encode([
            'event_id' => $eventId,
            'platform' => PublicApiClient::PLATFORM,
            'plugin_version' => $this->pluginVersion,
            'platform_version' => $this->platformVersion,
            'gateway_enabled' => $this->gatewayEnabled,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * `v1=` and the lowercase hex HMAC-SHA256 over `<request timestamp>.<event id>.<exact answer body>`,
     * keyed with the Secret that verified the request.
     */
    public static function ack(string $secret, string $timestamp, string $eventId, string $body): string
    {
        return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $eventId . '.' . $body, $secret);
    }
}
