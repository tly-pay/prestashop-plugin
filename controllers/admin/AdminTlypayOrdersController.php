<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Orders > TLY Pay: the Payments of the shop and one Payment's detail with Reconcile. */
class AdminTlypayOrdersController extends ModuleAdminController
{
    public function __construct()
    {
        parent::__construct();
        $this->bootstrap = true;
        $this->lite_display = false;
    }

    /** The module style and the connection script of the header's Connect TLY Pay, as on the Settings tab. */
    public function setMedia($isNewTheme = false)
    {
        parent::setMedia($isNewTheme);
        $this->addCSS($this->module->assetUri('views/css/admin.css'));
        Media::addJsDef(['tlypayPsConnect' => $this->module->adminPages()->connectScriptConfig()]);
        $this->addJS($this->module->assetUri('views/js/admin-connect.js'));
    }

    public function postProcess()
    {
        if (!Tools::isSubmit('submitTlypayReconcile')) {
            return;
        }
        $cartId = (int) Tools::getValue('id_cart');
        $shopId = $this->shopId();
        $result = 'reconcile_failed';
        if ($shopId > 0 && $cartId > 0) {
            try {
                $result = $this->module->reconcileCart($cartId, $shopId) === 'no_payment' ? 'reconcile_unavailable' : 'reconcile_done';
            } catch (\Throwable $e) {
                PrestaShopLogger::addLog('TLY Pay reconciliation of cart ' . $cartId . ' failed: ' . $e->getMessage(), 3, null, 'TlyPay');
            }
        }
        Tools::redirectAdmin($this->module->adminPages()->ordersUrl(['id_cart' => $cartId, 'tly_result' => $result]));
    }

    public function initContent()
    {
        $shopId = $this->shopId();
        $pages = $this->module->adminPages();
        if ($shopId < 1) {
            $this->content = $pages->notice('warning', $pages->t('Select one shop to see its TLY Pay orders.'));
        } else {
            $result = preg_replace('/[^a-z0-9_]/', '', (string) Tools::getValue('tly_result', ''));
            $cartId = (int) Tools::getValue('id_cart');
            if ($cartId > 0) {
                $pages->checkConnection($shopId);
            }
            $orders = $this->module->ordersPage();
            $this->content = $cartId > 0
                ? $orders->detail($shopId, $cartId, $result)
                : $orders->list($shopId, preg_replace('/[^a-z]/', '', (string) Tools::getValue('status', '')),
                    (int) Tools::getValue('page', 1), $result);
        }
        parent::initContent();
    }

    private function shopId(): int
    {
        return Shop::getContext() === Shop::CONTEXT_SHOP ? (int) Shop::getContextShopID() : 0;
    }
}
