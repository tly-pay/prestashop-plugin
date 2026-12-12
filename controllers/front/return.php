<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Where the buyer continues after paying in the Widget or from the Hosted page's return button (a
 * top-level navigation from the TLY Pay page): once the cart's order exists (created by the Webhook,
 * or here after an authoritative read that observes funds) the native order confirmation page opens;
 * otherwise the buyer returns to the checkout with the cart intact.
 */
class TlypayReturnModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        header('Cache-Control: no-store');
        $this->handle();
    }

    /** Always redirects: to the order confirmation, or back to the checkout. */
    public function handle(): void
    {
        $cartId = (int) Tools::getValue('id_cart');
        $key = Tools::getValue('key');
        $cart = $cartId > 0 ? new Cart($cartId) : null;
        if ($cart === null || !Validate::isLoadedObject($cart) || !is_string($key) || $key === ''
            || !is_string($cart->secure_key) || !hash_equals($cart->secure_key, $key)
            || (int) $cart->id_shop !== (int) $this->context->shop->id) {
            Tools::redirect($this->context->link->getPageLink('order', true));
        }
        $orderId = (int) Order::getIdByCartId($cartId);
        if ($orderId < 1) {
            try {
                $this->module->reconcileCart($cartId);
            } catch (\Throwable $e) {
                PrestaShopLogger::addLog('TLY Pay could not confirm the payment of cart ' . $cartId . ' on return: '
                    . $e->getMessage(), 2, null, 'TlyPay');
            }
            $orderId = (int) Order::getIdByCartId($cartId);
        }
        if ($orderId > 0) {
            Tools::redirect($this->context->link->getPageLink('order-confirmation', true, null, [
                'id_cart' => $cartId,
                'id_module' => (int) $this->module->id,
                'id_order' => $orderId,
                'key' => $key,
            ]));
        }
        $notices = $this->module->paymentNotices();
        try {
            $intent = $this->module->intents()->get((int) $cart->id_shop, $cartId);
            $status = $intent['status'] ?? '';
            $this->info[] = $status === 'open' ? $notices['closed'] : ($notices[$status] ?? $notices['review_required']);
        } catch (\Throwable) {
            $this->info[] = $notices['review_required'];
        }
        $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
    }
}
