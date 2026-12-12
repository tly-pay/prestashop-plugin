<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Creates one Payment for a shop cart from a durable intent and recovers creating intents by replaying
 * the same Idempotency-Key and body. A lost or temporary outcome (network, invalid response, 401,
 * 403, 408, 425, 429, 5xx) leaves the intent creating; any other 4xx, including an idempotency
 * conflict, fails it and only a buyer retry sends it again. Recovery never replays an intent into
 * another TLY Store.
 */
final class PaymentCreationService
{
    /** @param Closure(string): void $log Writes one line to the PrestaShop log. */
    public function __construct(
        private readonly PaymentIntentRepository $intents,
        private readonly PublicApiClient $api,
        private readonly string $clientRef,
        private readonly Closure $log
    ) {
    }

    /**
     * Whether placing a cart's order again reuses the intent's Payment: it is creating (a replay with
     * the same key and body returns the Payment) or bound. A failed intent saved nothing at TLY Pay, so
     * sending it again creates a new Payment.
     *
     * @param array<string, mixed>|null $intent
     */
    public static function reusable(?array $intent): bool
    {
        return $intent !== null && in_array($intent['state'], ['creating', 'bound'], true);
    }

    /**
     * Creates or reuses the cart's Payment. `$checkoutOrigin` (the shop Origin, or '' for the hosted
     * page) and `$returnUrl` describe the checkout mode and return page of a new intent; an existing
     * intent keeps the ones it was created with, also a hosted intent saved without a return URL. A
     * reusable intent is checked in its own currency and decimals, also after the Store changed its
     * pricing currency; only a new Payment (no intent, or a failed one sent again) is computed in the
     * Store's current currency.
     *
     * @param callable(int): \Cart $readCart
     */
    public function create(int $shopId, int $cartId, string $orderRef, StoreView $store, \Currency $currency,
        callable $readCart, string $checkoutOrigin, ?string $returnUrl): string
    {
        return $this->createVerified($shopId, $cartId, $orderRef, $store, $currency, $readCart, $checkoutOrigin,
            $returnUrl)['payment_id'];
    }

    /** Return the verified status as well as the ID so checkout can stop before opening a closed Payment. */
    public function createVerified(int $shopId, int $cartId, string $orderRef, StoreView $store, \Currency $currency,
        callable $readCart, string $checkoutOrigin, ?string $returnUrl): array
    {
        $existing = $this->intents->get($shopId, $cartId);
        [$sourceCurrency, $decimals] = self::reusable($existing)
            ? [$existing['currency'], $existing['decimals']] : [$store->sourceCurrency, $store->sourceDecimals];
        $initial = self::requireCart($readCart($cartId), $shopId, $cartId, $sourceCurrency, $decimals, $currency);
        if ($existing !== null) {
            [$checkoutOrigin, $returnUrl] = [$existing['checkout_origin'], $existing['return_url']];
        }
        // The saved intent must match the cart, the connected Store and the source in every field.
        $intent = $this->intents->reserve(
            $shopId, $cartId, $store->storeId, $orderRef, $initial['currency'],
            $initial['amount_raw'], $decimals, $checkoutOrigin, $this->clientRef, $returnUrl
        );
        if (self::requireCart($readCart($cartId), $shopId, $cartId, $sourceCurrency, $decimals, $currency) !== $initial) {
            throw new RuntimeException('Cart changed before Payment creation');
        }
        if ($this->intents->waiting($intent, time())) {
            throw new RuntimeException('Payment is waiting for Retry-After');
        }
        if ($intent['state'] === 'failed') {
            $intent = $this->intents->reopen($intent);
        }
        $paymentId = $intent['payment_id'] ?? $this->send($intent);
        try {
            $payment = $this->api->getPayment($paymentId);
        } catch (ApiError $err) {
            if ($err->retryDelay() > 0) {
                $this->intents->defer($intent, time() + $err->retryDelay());
            }
            throw $err;
        }
        $amount = $payment['source_amount'];
        if ($payment['order_ref'] !== $intent['order_ref']
            || $payment['client_ref'] !== $intent['client_ref']
            || $amount['kind'] !== 'fiat'
            || $amount['currency'] !== $intent['currency']
            || $amount['amount_raw'] !== $intent['amount_raw']
            || $amount['decimals'] !== $intent['decimals']) {
            throw new RuntimeException('Payment differs from the frozen cart');
        }
        $fresh = self::requireCart($readCart($cartId), $shopId, $cartId, $sourceCurrency, $decimals, $currency);
        if ($fresh !== $initial) {
            throw new RuntimeException('Cart changed after Payment creation');
        }
        return $payment;
    }

    /**
     * Replays one creating intent through the current connection of TLY Store `$storeId`. An intent of
     * another Store is failed with `store_changed` and never sent. Returns the bound Payment ID, or
     * null when the intent is not creating or was rejected; throws while the outcome is unknown.
     *
     * @param array<string, mixed> $intent
     */
    public function recover(array $intent, string $storeId): ?string
    {
        if ($intent['state'] !== 'creating') {
            return null;
        }
        if ($intent['store_id'] !== $storeId) {
            $this->intents->fail($intent, 'store_changed');
            ($this->log)('TLY Pay will not recover the Payment of cart ' . $intent['cart_id']
                . ': this shop is now connected to another TLY Pay store');
            return null;
        }
        try {
            return $this->send($intent);
        } catch (RuntimeException $e) {
            if ($e->getCode() === PublicApiClient::ERR_REJECTED) {
                return null;
            }
            if (!$e instanceof ApiError || $e->retryDelay() === 0) {
                $this->intents->attempted($intent, self::reason($e));
            }
            throw $e;
        }
    }

    /**
     * Recovers the creating intents of a signed Event of this installation whose Payment is unknown
     * here, newest first. True once one is bound to the Event's Payment; false when none is; throws
     * when a replay outcome is still unknown, so the Event is retried.
     */
    public function recoverOrder(int $shopId, string $storeId, string $orderRef, string $paymentId): bool
    {
        $unknown = null;
        foreach ($this->intents->creating($shopId, $storeId, $orderRef) as $intent) {
            if ($this->intents->waiting($intent, time())) {
                throw new RuntimeException('Payment creation outcome is still unknown');
            }
            try {
                if ($this->recover($intent, $storeId) === $paymentId) {
                    return true;
                }
            } catch (Throwable $e) {
                $unknown = $e;
            }
        }
        if ($unknown !== null) {
            throw new RuntimeException('Payment creation outcome is still unknown', 0, $unknown);
        }
        return false;
    }

    /**
     * Replays one bounded batch of creating intents of a shop older than the recovery delay. A failed
     * replay stays creating for the next run.
     */
    public function recoverDue(int $shopId, string $storeId, int $delaySecs, int $limit, int $nowSecs): void
    {
        foreach ($this->intents->dueAt($shopId, gmdate('Y-m-d H:i:s', $nowSecs - $delaySecs), $limit, $nowSecs) as $intent) {
            try {
                $this->recover($intent, $storeId);
            } catch (ApiError $err) {
                if ($err->retryDelay() > 0) {
                    $this->intents->defer($intent, $nowSecs + $err->retryDelay());
                }
            } catch (Throwable) {
                // Recorded on the intent; the next run retries it.
            }
        }
    }

    /** @param array<string, mixed> $intent */
    private function send(array $intent): string
    {
        try {
            $paymentId = $this->api->createPayment(
                $intent['order_ref'], $intent['currency'], $intent['amount_raw'],
                $intent['checkout_origin'], $intent['client_ref'], $intent['key'], $intent['return_url']
            );
        } catch (RuntimeException $e) {
            if ($e instanceof ApiError && $e->retryDelay() > 0) {
                $this->intents->defer($intent, time() + $e->retryDelay());
                $this->intents->attempted($intent, self::reason($e));
            }
            if ($e->getCode() === PublicApiClient::ERR_REJECTED) {
                $this->intents->fail($intent, 'rejected');
                ($this->log)('TLY Pay rejected the saved Payment request of cart ' . $intent['cart_id']
                    . '; it will not be sent again');
            }
            throw $e;
        }
        try {
            $this->intents->bind($intent, $paymentId);
        } catch (RuntimeException $e) {
            ($this->log)('TLY Pay could not bind Payment ' . $paymentId . ' to cart ' . $intent['cart_id']
                . '; its saved association is kept');
            throw $e;
        }
        return $paymentId;
    }

    private static function reason(RuntimeException $e): string
    {
        return match ($e->getCode()) {
            PublicApiClient::ERR_CREDENTIALS => 'unauthorized',
            PublicApiClient::ERR_PERMISSIONS => 'forbidden',
            PublicApiClient::ERR_UNAVAILABLE => 'unavailable',
            PublicApiClient::ERR_NETWORK => 'network',
            default => 'unknown',
        };
    }

    /** @return array{currency: string, amount_raw: string} */
    private static function requireCart(\Cart $cart, int $shopId, int $cartId, string $sourceCurrency,
        int $decimals, \Currency $currency): array
    {
        if ($shopId < 1 || $cartId < 1 || (int) $cart->id !== $cartId
            || (int) $cart->id_shop !== $shopId) {
            throw new RuntimeException('Cart does not belong to the shop');
        }
        $amount = CartAmount::read($cart, $currency, $decimals);
        if ($amount['currency'] !== $sourceCurrency) {
            throw new RuntimeException('Cart source differs from the Payment source');
        }
        return ['currency' => $amount['currency'], 'amount_raw' => $amount['amount_raw']];
    }
}
