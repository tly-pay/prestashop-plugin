<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The public account connection callback of the frozen platform registry
 * (`index.php?fc=module&module=tlypay&controller=connect`): records the authorization code of the
 * pending authorization and continues in the back office, which exchanges it.
 */
class TlypayConnectModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        header('Cache-Control: no-store');
        $ended = $this->handle(Tools::getValue('state'), Tools::getValue('code'), time());
        http_response_code(410);
        header('Content-Type: text/html; charset=utf-8');
        echo $ended;
        exit;
    }

    /**
     * Redirects into the back office while the flow continues there; otherwise returns the page of a
     * flow that ended here: a cancel or rejected code in the popup, or a return without a pending
     * authorization (window unknown). The page relays the result to the back office tab and closes a
     * popup. It is public and names no back office URL: a tab that cannot close keeps the message.
     */
    public function handle(mixed $state, mixed $code, int $nowSecs): string
    {
        $outcome = ['next' => '', 'result' => 'connection_expired'];
        try {
            $outcome = $this->module->connectFlow()->callback((int) $this->context->shop->id,
                is_string($state) ? $state : '', is_string($code) ? $code : '', $nowSecs);
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('TLY Pay connection callback failed: ' . $e->getMessage(), 3, null, 'TlyPay');
        }
        if ($outcome['next'] !== '') {
            Tools::redirect($outcome['next']);
        }
        $text = $outcome['result'] === 'connection_expired'
            ? $this->module->getTranslator()->trans('This connection request expired. Return to the TLY Pay settings in your back office and start again.',
                [], 'Modules.Tlypay.Shop')
            : $this->module->getTranslator()->trans('The connection did not complete. Return to PrestaShop to see the details and try again.',
                [], 'Modules.Tlypay.Admin');
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>TLY Pay</title></head><body><p>'
            . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>'
            . \TlyPay\PrestaShop\AdminPages::relayScript($outcome['result'], '') . '</body></html>';
    }
}
