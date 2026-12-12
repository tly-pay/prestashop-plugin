<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Scheduled maintenance of the shop (call it from a cron job with the token shown on the Settings
 * tab): checks the connection and recovers missed creations, notifications and cancellations.
 */
class TlypayCronModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        header('Cache-Control: no-store');
        http_response_code($this->handle(Tools::getValue('token'), time()));
        header('Content-Type: text/plain');
        echo "ok\n";
        exit;
    }

    public function handle(mixed $token, int $nowSecs): int
    {
        $expected = Configuration::get('TLYPAY_CRON_TOKEN');
        if (!is_string($token) || !is_string($expected) || $expected === '' || !hash_equals($expected, $token)) {
            return 403;
        }
        try {
            $this->module->runScheduled((int) $this->context->shop->id, $nowSecs);
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('TLY Pay scheduled run failed: ' . $e->getMessage(), 3, null, 'TlyPay');
            return 503;
        }
        return 200;
    }
}
