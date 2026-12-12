<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use InvalidArgumentException;
use RuntimeException;

/**
 * Rechecks one signed cart Payment against the bound shop and Public API authority. The Payment is
 * compared with its saved intent (TLY Store, Order reference, source currency, amount and decimals),
 * never with the Store's current pricing currency: a Store may change that currency, and Payments
 * created before the change still settle in the currency they were created with. It also cancels a
 * cart's open Payment once PrestaShop cancelled the cart's orders.
 */
final class PaymentAuthorityService
{
    /** @var callable(string, string): PublicApiClient */
    private $apiFactory;

    /** @param callable(string, string): PublicApiClient|null $apiFactory */
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly EndpointRepository $endpoints,
        private readonly PaymentIntentRepository $intents,
        ?callable $apiFactory = null
    ) {
        $this->apiFactory = $apiFactory ?? static fn (string $origin, string $key): PublicApiClient =>
            new PublicApiClient($origin, $key, 4);
    }

    /**
     * Reads the authoritative Payment of a bound cart. With a signed status and version (from a
     * Webhook Event) a lagging version or an equal-version status conflict is rejected; without
     * them (an administrator or buyer return check) the current Payment is returned as is.
     *
     * @return array<string, mixed>
     */
    public function read(int $shopId, int $cartId, string $paymentId, string $currentShopUrl,
        ?string $signedStatus = null, ?int $signedVersion = null): array
    {
        if ($shopId < 1 || $cartId < 1
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1
            || ($signedStatus === null) !== ($signedVersion === null)
            || ($signedStatus !== null && !in_array($signedStatus, PaymentIntentRepository::STATUSES, true))
            || ($signedVersion !== null && $signedVersion < 1)) {
            throw new InvalidArgumentException('Invalid signed Payment authority request');
        }
        $binding = $this->connections->get($shopId);
        $endpoint = $this->endpoints->get($shopId);
        $intent = $this->intents->get($shopId, $cartId);
        if ($binding === null || $binding['last_err'] === 'store_identity_mismatch' || $endpoint === null
            || $binding['store_id'] !== $endpoint['store_id'] || $binding['store_id'] !== ($intent['store_id'] ?? null)) {
            throw new ApiError('store_unavailable', true);
        }
        if ($binding['shop_url'] !== $currentShopUrl
            || $endpoint['url'] !== ConnectionService::webhookUrl($currentShopUrl)
            || ($intent['checkout_origin'] !== '' && $intent['checkout_origin'] !== StoreView::checkoutOrigin($currentShopUrl))
            || $intent['payment_id'] !== $paymentId) {
            throw new RuntimeException('Shop Payment binding changed');
        }
        // The Store-scoped API Key of the bound Store reads only that Store's Payments.
        try {
            $payment = ($this->apiFactory)($binding['api_origin'], $binding['api_key'])->getPayment($paymentId);
        } catch (ApiError $err) {
            if ($err->retryDelay() > 0) {
                $this->intents->defer($intent, time() + $err->retryDelay());
            }
            throw $err;
        }
        $source = $payment['source_amount'];
        if ($payment['order_ref'] !== $intent['order_ref']
            || $source['kind'] !== 'fiat'
            || $source['currency'] !== $intent['currency']
            || $source['amount_raw'] !== $intent['amount_raw']
            || $source['decimals'] !== $intent['decimals']
            || ($signedVersion !== null && ($payment['status_version'] < $signedVersion
                || ($payment['status_version'] === $signedVersion && $payment['status'] !== $signedStatus
                    && !($signedStatus === 'open' && $payment['status'] === 'expired'))))) {
            throw new RuntimeException('Public API Payment differs from the signed cart');
        }
        return $payment;
    }

    /**
     * Cancels the Payment of a bound cart while TLY Pay reports it `open` (`POST
     * /v1/payments/{id}/cancel`) and answers the status it has then, or `conflict` when it left `open`
     * meanwhile (409). A Payment that is not open is left as it is and its status answered;
     * `not_connected` without a saved connection and `other_store` for a Payment of another TLY Store
     * than the connected one, which this shop's API Key must not touch.
     */
    public function cancelOpen(int $shopId, int $cartId, string $paymentId, string $currentShopUrl): string
    {
        $binding = $this->connections->get($shopId);
        $intent = $this->intents->get($shopId, $cartId);
        if ($binding === null || $binding['last_err'] === 'store_identity_mismatch') {
            return 'not_connected';
        }
        if ($intent === null || $intent['store_id'] !== $binding['store_id']) {
            return 'other_store';
        }
        $payment = $this->read($shopId, $cartId, $paymentId, $currentShopUrl);
        if ($payment['status'] !== 'open') {
            return (string) $payment['status'];
        }
        try {
            return (string) ($this->apiFactory)($binding['api_origin'], $binding['api_key'])
                ->cancelPayment($paymentId)['status'];
        } catch (ApiError $err) {
            if ($err->retryDelay() > 0) {
                $this->intents->defer($intent, time() + $err->retryDelay());
            }
            if ($err->httpStatus !== 409) {
                throw $err;
            }
            return 'conflict';
        }
    }
}
