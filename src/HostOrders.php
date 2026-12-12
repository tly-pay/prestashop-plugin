<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use Closure;
use RuntimeException;

/**
 * The PrestaShop side of order synchronization: finds the orders of a cart (one cart may be split
 * into several orders sharing a reference), creates them through the module's validateOrder() in a
 * payment state, and moves them through order states with their native history.
 */
final class HostOrders
{
    /** Order states by Payment outcome: native paid and cancelled states, module states otherwise. */
    public const STATES = [
        'paid' => 'PS_OS_PAYMENT',
        'cancelled' => 'PS_OS_CANCELED',
        'partially_paid' => 'TLYPAY_OS_PARTIALLY_PAID',
        'review_required' => 'TLYPAY_OS_REVIEW_REQUIRED',
    ];

    /** @param Closure(int): \Cart $readCart */
    public function __construct(
        private readonly \PaymentModule $module,
        private readonly \Context $context,
        private readonly Closure $readCart
    ) {
    }

    /**
     * @return list<array{id: int, reference: string, paid: bool, cancelled: bool, state: int}> Every order of
     *   the cart, split orders included; `cancelled` while the order is in the native cancelled state.
     */
    public function find(int $cartId): array
    {
        $rows = \Db::getInstance()->executeS('SELECT `id_order` FROM `' . _DB_PREFIX_
            . 'orders` WHERE `id_cart` = ' . $cartId . ' ORDER BY `id_order`', true, false);
        if (!is_array($rows)) {
            throw new RuntimeException('Cart orders could not be read');
        }
        $paidState = self::stateId('paid');
        $cancelledState = self::stateId('cancelled');
        $orders = [];
        foreach ($rows as $row) {
            $order = new \Order((int) $row['id_order']);
            $orders[] = ['id' => (int) $order->id, 'reference' => (string) $order->reference,
                'paid' => (int) $order->current_state === $paidState || $order->hasBeenPaid(),
                'cancelled' => (int) $order->current_state === $cancelledState,
                'state' => (int) $order->current_state];
        }
        return $orders;
    }

    /** Before fulfillment compare the current cart, or every split order, to the frozen total. */
    public function matches(array $intent, array $orders): bool
    {
        if ($orders === []) {
            $cart = ($this->readCart)($intent['cart_id']);
            if (!\Validate::isLoadedObject($cart) || (int) $cart->id_shop !== $intent['shop_id']) {
                return false;
            }
            $this->useCart($cart);
            try {
                $amount = CartAmount::read($cart, new \Currency((int) $cart->id_currency), $intent['decimals']);
            } catch (\InvalidArgumentException) {
                return false;
            }
            return $amount['currency'] === $intent['currency'] && $amount['amount_raw'] === $intent['amount_raw'];
        }
        $total = 0;
        foreach ($orders as $row) {
            $order = new \Order($row['id']);
            $currency = new \Currency((int) $order->id_currency);
            if ((int) $order->id_shop !== $intent['shop_id'] || $order->module !== $this->module->name
                || $currency->iso_code !== $intent['currency'] || (int) $currency->precision !== $intent['decimals']) {
                return false;
            }
            $amount = (float) $order->total_paid;
            $minor = $amount * (10 ** $intent['decimals']);
            if (!is_finite($minor) || $minor < 0 || $minor > 9007199254740991
                || abs(round($minor) - $minor) > 0.000001) {
                return false;
            }
            $total += (int) round($minor);
        }
        return (string) $total === $intent['amount_raw'];
    }

    /** Creates the cart's order(s) in the state of `$outcome` with the Payment ID as transaction ID. */
    public function create(int $cartId, string $outcome, string $paymentId): void
    {
        $cart = ($this->readCart)($cartId);
        $customer = new \Customer((int) $cart->id_customer);
        $currency = new \Currency((int) $cart->id_currency);
        if (!\Validate::isLoadedObject($cart) || !\Validate::isLoadedObject($customer)) {
            throw new RuntimeException('Cart or customer is unavailable for order creation');
        }
        $this->useCart($cart);
        $total = (float) \Tools::ps_round((float) $cart->getOrderTotal(true, \Cart::BOTH), (int) $currency->precision);
        if (!$this->module->validateOrder($cartId, self::stateId($outcome), $total,
            $this->module->displayName, null, ['transaction_id' => $paymentId], (int) $currency->id, false,
            (string) $customer->secure_key, new \Shop((int) $cart->id_shop))) {
            throw new RuntimeException('PrestaShop order could not be created');
        }
    }

    /**
     * Cart totals and validateOrder() price products through the context's cart, buyer, currency and
     * language; a Webhook or cron request has none of them.
     */
    private function useCart(\Cart $cart): void
    {
        $this->context->cart = $cart;
        $this->context->customer = new \Customer((int) $cart->id_customer);
        $this->context->currency = new \Currency((int) $cart->id_currency);
        $this->context->language = new \Language((int) $cart->id_lang);
    }

    public function transition(int $orderId, string $outcome): void
    {
        $order = new \Order($orderId);
        // A paid state adds the invoice and payment in the order currency and emails the buyer.
        $this->useCart(($this->readCart)((int) $order->id_cart));
        $history = new \OrderHistory();
        $history->id_order = $orderId;
        $history->changeIdOrderState(self::stateId($outcome), $order, true);
        if ($history->addWithemail(true) === false) {
            throw new RuntimeException('PrestaShop order history could not be saved');
        }
    }

    public static function stateId(string $outcome): int
    {
        $id = (int) \Configuration::get(self::STATES[$outcome] ?? '');
        if ($id < 1) {
            throw new RuntimeException('Order state for ' . $outcome . ' is not installed');
        }
        return $id;
    }
}
