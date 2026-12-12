<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use DomainException;
use InvalidArgumentException;
use JsonException;

/**
 * Verifies exact signed bytes, then the fields that decide ownership before local persistence.
 * `authenticate()` checks the headers, timestamp and signature and returns the Secret that verified
 * the request; `parse()` reads a `payment.updated` envelope; `payment()` checks the Payment business
 * fields once the Event belongs to a local cart, so an Event of another installation is acknowledged
 * whatever its source. Required fields are strict; unknown additional fields are ignored for forward
 * compatibility.
 */
final class WebhookVerifier
{
    /** Accepted distance between the signed timestamp and the receiving clock. */
    public const TOLERANCE_SECS = 300;
    public const PAYMENT_UPDATED = 'payment.updated';
    private const MAX_BODY_BYTES = 65536;

    /**
     * Verifies the request shape, the timestamp tolerance and the HMAC over the exact body, and returns
     * the one Secret that verified it. Any failure is an InvalidArgumentException (401).
     *
     * @param list<string> $secrets Current and optional pending Endpoint Secret.
     */
    public static function authenticate(
        string $rawBody,
        string $headerId,
        string $timestamp,
        string $signature,
        array $secrets,
        int $nowSecs,
        int $toleranceSecs
    ): string {
        if ($rawBody === '' || strlen($rawBody) > self::MAX_BODY_BYTES
            || preg_match('/\Ae[0-9a-z]{20}v\z/D', $headerId) !== 1
            || $timestamp === '' || !ctype_digit($timestamp)
            || (string) (int) $timestamp !== $timestamp
            || preg_match('/\Av1=[0-9a-f]{64}\z/D', $signature) !== 1
            || $toleranceSecs < 1 || $nowSecs < 1
            || abs($nowSecs - (int) $timestamp) > $toleranceSecs
            || count($secrets) < 1 || count($secrets) > 2) {
            throw new InvalidArgumentException('Invalid Webhook request');
        }
        $matched = [];
        foreach ($secrets as $secret) {
            if (!is_string($secret)
                || preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $secret) !== 1) {
                throw new InvalidArgumentException('Invalid Webhook Secret');
            }
            $expected = 'v1=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
            if (hash_equals($expected, $signature)) {
                $matched[] = $secret;
            }
        }
        if (count($matched) !== 1) {
            throw new InvalidArgumentException('Invalid Webhook signature');
        }
        return $matched[0];
    }

    /** The `event_type` of an authenticated body, or null when it is not a JSON object carrying one. */
    public static function eventType(string $rawBody): ?string
    {
        $event = json_decode($rawBody, true, 16);
        return is_array($event) && is_string($event['event_type'] ?? null) ? $event['event_type'] : null;
    }

    /**
     * Parses an authenticated `payment.updated` body: the envelope and the fields that decide ownership.
     * Any failure is an InvalidArgumentException (401).
     *
     * @return array<string, mixed>
     */
    public static function parse(string $rawBody, string $headerId): array
    {
        try {
            $event = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid Webhook envelope', 0, $e);
        }
        if (!is_array($event) || array_is_list($event)
            || !self::hasFields($event, ['schema_version', 'event_id', 'event_type', 'data'])
            || $event['schema_version'] !== '1'
            || $event['event_id'] !== $headerId
            || $event['event_type'] !== self::PAYMENT_UPDATED
            || !is_array($event['data']) || array_is_list($event['data'])) {
            throw new InvalidArgumentException('Invalid Webhook envelope');
        }
        $data = $event['data'];
        if (!self::hasFields($data, ['payment_id', 'status_version'])
            || !is_string($data['payment_id'])
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $data['payment_id']) !== 1
            || !is_int($data['status_version']) || $data['status_version'] < 1
            || !self::validClientRef($data['client_ref'] ?? null)) {
            throw new InvalidArgumentException('Invalid Webhook payment data');
        }
        return $event;
    }

    /**
     * Validates the Payment business fields of a verified Event of a local cart. Invalid fields throw
     * a DomainException, which the callback answers with a permanent 400 instead of a retried 401.
     *
     * @param array<string, mixed> $event
     */
    public static function payment(array $event): void
    {
        $data = $event['data'] ?? null;
        if (!self::validTime($event['occurred_at'] ?? null) || !is_array($data)
            || !self::hasFields($data, [
                'order_ref', 'status', 'source_amount', 'created_at', 'payment_expires_at', 'updated_at',
            ])
            || ($data['order_ref'] !== null && (!is_string($data['order_ref']) || $data['order_ref'] === ''))
            || !in_array($data['status'], [
                'open', 'partially_paid', 'paid', 'overpaid', 'expired', 'cancelled', 'review_required',
            ], true)
            || !is_array($data['source_amount']) || array_is_list($data['source_amount'])
            || !self::hasFields($data['source_amount'], [
                'kind', 'currency', 'amount_raw', 'decimals',
            ]) || $data['source_amount']['kind'] !== 'fiat'
            || !is_string($data['source_amount']['currency'])
            || preg_match('/\A[A-Z]{3}\z/D', $data['source_amount']['currency']) !== 1
            || !is_string($data['source_amount']['amount_raw'])
            || preg_match('/\A[1-9][0-9]{0,77}\z/D', $data['source_amount']['amount_raw']) !== 1
            || !is_int($data['source_amount']['decimals'])
            || $data['source_amount']['decimals'] < 0 || $data['source_amount']['decimals'] > 18
            || !self::validTime($data['created_at'])
            || !self::validTime($data['payment_expires_at'])
            || !self::validTime($data['updated_at'])) {
            throw new DomainException('Invalid Webhook payment data');
        }
    }

    private static function validTime(mixed $value): bool
    {
        if (!is_string($value) || preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:Z|([+-])(\d{2}):(\d{2}))\z/D',
            $value, $parts
        ) !== 1) {
            return false;
        }
        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && (int) $parts[4] <= 23 && (int) $parts[5] <= 59 && (int) $parts[6] <= 59
            && (!isset($parts[8]) || ((int) $parts[8] <= 23 && (int) $parts[9] <= 59));
    }

    /** Optional `client_ref`: absent or null in historic Events, otherwise a platform reference. */
    private static function validClientRef(mixed $value): bool
    {
        return $value === null
            || (is_string($value) && preg_match('/\A[a-z]{2}_[0-9a-z]{20}\z/D', $value) === 1);
    }

    /** @param array<mixed> $value @param list<string> $fields */
    private static function hasFields(array $value, array $fields): bool
    {
        foreach ($fields as $field) {
            if (!array_key_exists($field, $value)) {
                return false;
            }
        }
        return true;
    }
}
