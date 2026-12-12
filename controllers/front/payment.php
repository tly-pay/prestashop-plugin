<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Receives the placed order of the checkout page: creates (or reuses) the cart's Payment and either
 * answers JSON for the checkout script (which opens the Widget) or redirects to the Hosted Checkout
 * page. No PrestaShop order exists yet; it is created once TLY Pay reports funds.
 */
class TlypayPaymentModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        header('Cache-Control: no-store');
        [$status, $body] = $this->handle((string) ($_SERVER['REQUEST_METHOD'] ?? ''), Tools::getValue('tlypay_json') === '1');
        http_response_code($status);
        header('Content-Type: application/json');
        echo $body;
        exit;
    }

    /**
     * Answers the JSON request of the checkout script, or redirects (Hosted page on success, the
     * checkout page with a notification on failure).
     * @return array{0: int, 1: string} HTTP status and JSON body.
     */
    public function handle(string $method, bool $json): array
    {
        $cart = $this->context->cart;
        if ($method !== 'POST' || !$this->module->active
            || !Validate::isLoadedObject($cart) || (int) $cart->id_shop !== (int) $this->context->shop->id || (int) $cart->id_customer < 1
            || (int) $cart->id_address_delivery < 1 || (int) $cart->id_address_invoice < 1) {
            return $this->fail($json, $this->module->getTranslator()->trans('Your cart is not ready for payment. Review your order and try again.',
                [], 'Modules.Tlypay.Shop'));
        }
        try {
            $shopId = (int) $cart->id_shop;
            $cartId = (int) $cart->id;
            $intent = $this->module->intents()->get($shopId, $cartId);
            $hasOrder = (bool) Order::getIdByCartId($cartId);
            $copy = $hasOrder ? null : $this->module->replaceClosedCart($cart);
            if ($copy !== null) {
                [$cart, $cartId, $intent] = [$copy, (int) $copy->id, null];
            }
            if (!$hasOrder && in_array($intent['status'] ?? null, [null, 'open'], true)) {
                try {
                    $result = $this->module->startCheckout($cart);
                } catch (\TlyPay\PrestaShop\CheckoutStopped $stop) {
                    $this->module->synchronizer()->apply($stop->intent, $stop->payment);
                    $intent = $this->module->intents()->get($shopId, $cartId);
                }
            }
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('TLY Pay could not start the payment of cart ' . (int) $cart->id . ': '
                . $e->getMessage(), 3, null, 'TlyPay');
            return $this->fail($json, $this->module->getTranslator()->trans('Unable to start the payment. Please try again or choose another payment method.',
                [], 'Modules.Tlypay.Shop'));
        }
        if (!isset($result)) {
            $status = $intent['status'] ?? '';
            if (in_array($status, ['paid', 'overpaid'], true) && ($intent['last_err'] ?? '') !== 'manual_review'
                && Order::getIdByCartId($cartId)) {
                Tools::redirect($this->context->link->getModuleLink('tlypay', 'return',
                    ['id_cart' => $cartId, 'key' => (string) $cart->secure_key], true));
            }
            $notices = $this->module->paymentNotices();
            return $this->fail($json, $notices[$status] ?? $notices['review_required']);
        }
        if ($json) {
            return [200, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
        }
        Tools::redirect($result['hosted_url']);
    }

    /** @return array{0: int, 1: string} */
    private function fail(bool $json, string $message): array
    {
        if ($json) {
            return [409, json_encode(['err' => 'unavailable'], JSON_THROW_ON_ERROR)];
        }
        $this->errors[] = $message;
        $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
    }
}
