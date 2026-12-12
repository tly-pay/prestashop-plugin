<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use Closure;

/**
 * Applies the authoritative Payment status of a cart to its PrestaShop orders. Payment truth is kept
 * apart from fulfillment: `paid` and `overpaid` create the order in the native paid state or move the
 * unpaid split orders into it (each order keeps its native payment record); `partially_paid` and a
 * pre-payment `review_required` hold the order in a module state that blocks fulfillment; `expired`
 * and `cancelled` cancel only unpaid orders that are not cancelled yet; a post-payment
 * `review_required` is logged, never reversed. Only a newer status version is applied. When
 * PrestaShop cancels a cart's orders, the cart's open Payment is cancelled too.
 */
final class OrderSynchronizer
{
    /** @param Closure(string): void $log */
    public function __construct(
        private readonly PaymentIntentRepository $intents,
        private readonly PaymentAuthorityService $authority,
        private readonly HostOrders $orders,
        private readonly Closure $log
    ) {
    }

    /**
     * Reads the authoritative Payment (checked against a signed Event when given) and applies it.
     * @return string `no_payment`, `already_applied`, `unchanged`, `order_created`, `order_updated`, `manual_review` or `cancelled`.
     */
    public function reconcile(int $shopId, int $cartId, string $shopUrl, ?string $signedStatus = null,
        ?int $signedVersion = null): string
    {
        $intent = $this->intents->get($shopId, $cartId);
        if ($intent === null || $intent['payment_id'] === null) {
            return 'no_payment';
        }
        $payment = $this->authority->read($shopId, $cartId, $intent['payment_id'], $shopUrl,
            $signedStatus, $signedVersion);
        return $this->apply($intent, $payment);
    }

    /**
     * After PrestaShop cancelled an order: cancels the cart's TLY Pay Payment while it is still `open`,
     * so a cancelled order cannot be paid, then synchronizes the cart as reconcile() does. The Payment
     * pays the whole cart, so it is cancelled only once every order of the cart is cancelled. A Payment
     * this shop already saw leave `open` (statuses never return to it), one that received funds or is
     * closed, and one of another TLY Store than the connected one are left as they are.
     *
     * @return string `no_payment`, `order_active`, the status of a Payment that is not open, or what
     *   PaymentAuthorityService::cancelOpen() answered.
     */
    public function cancelOpen(int $shopId, int $cartId, string $shopUrl): string
    {
        return $this->cancelAt($shopId, $cartId, $shopUrl, time());
    }

    /**
     * Cancels the open Payment of a cart without orders whose contents changed after the Payment was
     * created, so the buyer pays the new total with a new Payment; answers the status it has then.
     */
    public function cancelStale(int $shopId, int $cartId, string $shopUrl): string
    {
        $intent = $this->intents->get($shopId, $cartId);
        if ($intent === null || $intent['payment_id'] === null) {
            return 'no_payment';
        }
        if ($this->orders->find($cartId) !== []) {
            return 'order_active';
        }
        $result = $this->authority->cancelOpen($shopId, $cartId, $intent['payment_id'], $shopUrl);
        if (!in_array($result, ['not_connected', 'other_store'], true)) {
            $this->reconcile($shopId, $cartId, $shopUrl);
        }
        return $result;
    }

    public function cancelAt(int $shopId, int $cartId, string $shopUrl, int $now): string
    {
        $intent = $this->intents->get($shopId, $cartId);
        if ($intent === null || $intent['payment_id'] === null) {
            return 'no_payment';
        }
        if ($intent['status'] !== null && $intent['status'] !== 'open') {
            return $intent['status'];
        }
        $orders = $this->orders->find($cartId);
        if ($orders === []) {
            return 'order_active';
        }
        foreach ($orders as $order) {
            if (!$order['cancelled']) {
                return 'order_active';
            }
        }
        if ($this->intents->waiting($intent, $now)) {
            return 'deferred';
        }
        $result = $this->authority->cancelOpen($shopId, $cartId, $intent['payment_id'], $shopUrl);
        if (!in_array($result, ['not_connected', 'other_store'], true)) {
            $this->reconcile($shopId, $cartId, $shopUrl);
        }
        return $result;
    }

    /** @param array<string, mixed> $intent @param array<string, mixed> $payment */
    public function apply(array $intent, array $payment): string
    {
        // Webhook, browser return and cron can reach native order creation at the same time.
        $db = \Db::getInstance();
        $lock = "'" . hash('sha256', _DB_PREFIX_ . 'tlypay_cart_' . $intent['cart_id']) . "'";
        if ((string) $db->getValue('SELECT GET_LOCK(' . $lock . ', 0)', false) !== '1') {
            throw new \RuntimeException('Cart payment is being applied');
        }
        try {
            $latest = $this->intents->get($intent['shop_id'], $intent['cart_id']);
            if ($latest === null || $latest['payment_id'] !== $payment['payment_id']) {
                throw new \RuntimeException('Cart payment binding changed');
            }
            return $this->applyLocked($latest, $payment);
        } finally {
            $db->execute('DO RELEASE_LOCK(' . $lock . ')');
        }
    }

    private function applyLocked(array $intent, array $payment): string
    {
        $status = (string) $payment['status'];
        $version = (int) $payment['status_version'];
        $expiry = $version === $intent['status_version'] && $intent['status'] === 'open' && $status === 'expired';
        if ($intent['status_version'] !== null && $version <= $intent['status_version'] && !$expiry) {
            return 'already_applied';
        }
        $orders = $this->orders->find((int) $intent['cart_id']);
        $unpaid = array_values(array_filter($orders, static fn(array $order): bool => !$order['paid']));
        $funds = ['partially_paid', 'paid', 'overpaid'];
        $closed = ['cancelled', 'expired'];
        $previous = $intent['status'];
        $held = $intent['last_err'] === 'manual_review'
            || (in_array($status, $closed, true) && in_array($previous, [...$funds, 'review_required'], true))
            || (in_array($status, [...$funds, 'review_required'], true)
                && (in_array($previous, [...$closed, 'review_required'], true)
                    || in_array(true, array_column($orders, 'cancelled'), true)
                    || ($orders !== $unpaid && !in_array($previous, ['paid', 'overpaid'], true))
                    || !$this->orders->matches($intent, $orders)));
        if ($status === 'overpaid') {
            ($this->log)('TLY Pay Payment ' . $intent['payment_id'] . ' of cart ' . $intent['cart_id']
                . ' is overpaid; the surplus needs a manual decision');
        }
        if ($held) {
            $this->intents->recordStatus($intent, $status, $version, true);
            ($this->log)('TLY Pay Payment ' . $intent['payment_id'] . ' needs manual review. Order state kept.');
            return 'manual_review';
        }
        $outcome = 'unchanged';
        switch ($status) {
            case 'paid':
            case 'overpaid':
                $outcome = $this->settle($intent, $orders, $unpaid, 'paid');
                break;
            case 'partially_paid':
                $outcome = $this->settle($intent, $orders, $unpaid, 'partially_paid');
                break;
            case 'review_required':
                if ($orders !== [] && $unpaid === []) {
                    ($this->log)('TLY Pay asks for a review of the paid Payment ' . $intent['payment_id']
                        . ' of cart ' . $intent['cart_id'] . '; the order state is kept');
                } else {
                    $outcome = $this->settle($intent, $orders, $unpaid, 'review_required');
                }
                break;
            case 'expired':
            case 'cancelled':
                foreach ($unpaid as $order) {
                    // An order PrestaShop already cancelled keeps its state: no second history line or email.
                    if ($order['cancelled'] || !$this->orders->matches($intent, $orders)) {
                        continue;
                    }
                    $this->orders->transition($order['id'], 'cancelled');
                    $outcome = 'cancelled';
                }
                break;
            default:
                break;
        }
        $this->intents->applied($intent, $status, $version);
        return $outcome;
    }

    /**
     * @param array<string, mixed> $intent
     * @param list<array{id: int, reference: string, paid: bool, cancelled: bool, state: int}> $orders
     * @param list<array{id: int, reference: string, paid: bool, cancelled: bool, state: int}> $unpaid
     */
    private function settle(array $intent, array $orders, array $unpaid, string $state): string
    {
        if ($orders === []) {
            $this->orders->create((int) $intent['cart_id'], $state, (string) $intent['payment_id']);
            return 'order_created';
        }
        // A newer version in the same state (a second partial transfer) adds no history line or email.
        $moved = array_filter($unpaid, static fn(array $order): bool => $order['state'] !== HostOrders::stateId($state));
        foreach ($moved as $order) {
            $this->orders->transition($order['id'], $state);
        }
        return $moved === [] ? 'unchanged' : 'order_updated';
    }
}
