<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/** The relay page of a connection that ran in the popup window. */
final class TlypayPopupResult extends RuntimeException
{
    public function __construct(public readonly string $html)
    {
        parent::__construct('popup result');
    }
}

/**
 * The Settings tab: starts the account connection (popup or full page), completes it when the
 * public callback returns with `tly_state`, retries a pending authorization, saves the checkout
 * mode, the checkout appearance (icons, title, coin names) and the TLY Pay site, synchronizes the
 * checkout icons with the Store, and disconnects the shop after confirmation.
 */
class AdminTlypaySettingsController extends ModuleAdminController
{
    public function __construct()
    {
        parent::__construct();
        $this->bootstrap = true;
    }

    public function setMedia($isNewTheme = false)
    {
        parent::setMedia($isNewTheme);
        $this->addCSS($this->module->assetUri('views/css/admin.css'));
        Media::addJsDef(['tlypayPsConnect' => $this->module->adminPages()->connectScriptConfig()]);
        $this->addJS($this->module->assetUri('views/js/admin-connect.js'));
        $shopId = Shop::getContext() === Shop::CONTEXT_SHOP ? (int) Shop::getContextShopID() : 0;
        if ($shopId > 0) {
            Media::addJsDef(['tlypayPsAppearance' => $this->module->adminPages()->appearanceScriptConfig($shopId, time())]);
            $this->addJS($this->module->assetUri('views/js/admin-appearance.js'));
        }
    }

    public function postProcess()
    {
        $popup = $this->handle();
        if ($popup !== null) {
            header('Cache-Control: no-store');
            header('Content-Type: text/html; charset=utf-8');
            echo $popup;
            exit;
        }
    }

    /** Runs the requested action; redirects on completion, or returns the popup relay page. */
    public function handle(): ?string
    {
        $shopId = Shop::getContext() === Shop::CONTEXT_SHOP ? (int) Shop::getContextShopID() : 0;
        if ($shopId < 1) {
            return null;
        }
        $pages = $this->module->adminPages();
        try {
            $this->act($shopId, $pages);
        } catch (TlypayPopupResult $popup) {
            return $popup->html;
        }
        return null;
    }

    private function act(int $shopId, \TlyPay\PrestaShop\AdminPages $pages): void
    {
        $state = Tools::getValue('tly_state');
        if (is_string($state) && $state !== '') {
            $this->finish($shopId, $this->module->completeConnection($shopId, $state));
        }
        if (Tools::isSubmit('submitTlypayRetry')) {
            $retryState = Tools::getValue('state');
            $outcome = $this->module->completeConnection($shopId, is_string($retryState) ? $retryState : '');
            // Retry is submitted from the Settings tab itself, even when the flow started in the popup.
            $outcome['popup'] = false;
            $this->finish($shopId, $outcome);
        }
        if (Tools::isSubmit('submitTlypayConnect') || Tools::getValue('action') === 'connect') {
            $popup = Tools::getValue('popup') === '1';
            if ((int) Tools::getValue('tly_shop', $shopId) !== $shopId) {
                $this->finish($shopId, ['result' => 'connection_expired', 'retry' => '', 'popup' => $popup]);
            }
            try {
                Tools::redirect($this->module->startConnection($shopId, $popup, $pages->settingsUrl()));
            } catch (\TlyPay\PrestaShop\ValidationError $e) {
                $this->finish($shopId, ['result' => $e->publicCode, 'retry' => '', 'popup' => $popup]);
            }
        }
        if (Tools::isSubmit('submitTlypayDisconnect')) {
            if (Tools::getValue('tlypay_disconnect_confirm') !== '1') {
                $this->finish($shopId, ['result' => 'disconnect_unconfirmed', 'retry' => '', 'popup' => false]);
            }
            try {
                $this->module->connectFlow()->disconnect($shopId);
            } catch (\TlyPay\PrestaShop\ValidationError $e) {
                $this->finish($shopId, ['result' => $e->publicCode, 'retry' => '', 'popup' => false]);
            }
            $this->finish($shopId, ['result' => 'disconnected', 'retry' => '', 'popup' => false]);
        }
        if (Tools::isSubmit('submitTlypayCheckoutMode')) {
            $mode = Tools::getValue('checkout_mode');
            if (!is_string($mode) || !in_array($mode, \TlyPay\PrestaShop\CheckoutMode::MODES, true)) {
                $this->finish($shopId, ['result' => 'checkout_mode_invalid', 'retry' => '', 'popup' => false]);
            }
            \TlyPay\PrestaShop\CheckoutMode::set($shopId, $mode);
            $this->finish($shopId, ['result' => 'checkout_mode_saved', 'retry' => '', 'popup' => false]);
        }
        if (Tools::isSubmit('submitTlypayCheckoutIcons')) {
            // The form lists every chosen mark, so the checked ones replace the selection; no checked
            // box sends no list, which is the explicit choice of no icons.
            $marks = Tools::getValue('checkout_icons', []);
            $title = Tools::getValue('checkout_title', '');
            if (!is_array($marks) || !is_string($title)) {
                $this->finish($shopId, ['result' => 'checkout_icons_invalid', 'retry' => '', 'popup' => false]);
            }
            \TlyPay\PrestaShop\AssetIcons::save($shopId, $marks);
            \TlyPay\PrestaShop\CheckoutAppearance::saveTitle($shopId, $title, $this->module->checkoutText()['title']);
            \TlyPay\PrestaShop\CheckoutAppearance::saveCoinNames($shopId, Tools::getValue('checkout_coin_names') === '1');
            $this->finish($shopId, ['result' => 'checkout_icons_saved', 'retry' => '', 'popup' => false]);
        }
        if (Tools::isSubmit('submitTlypayCheckoutIconsSync')) {
            $this->finish($shopId, ['result' => $this->module->syncCheckoutIcons($shopId), 'retry' => '', 'popup' => false]);
        }
        if (Tools::isSubmit('submitTlypaySite')) {
            $mode = Tools::getValue('site_mode');
            if (!is_string($mode) || !in_array($mode, \TlyPay\PrestaShop\SiteMode::MODES, true)) {
                $this->finish($shopId, ['result' => 'site_invalid', 'retry' => '', 'popup' => false]);
            }
            \TlyPay\PrestaShop\SiteMode::set($mode);
            $this->finish($shopId, ['result' => 'site_saved', 'retry' => '', 'popup' => false]);
        }
    }

    public function initContent()
    {
        $shopId = Shop::getContext() === Shop::CONTEXT_SHOP ? (int) Shop::getContextShopID() : 0;
        $pages = $this->module->adminPages();
        if ($shopId > 0) {
            $pages->checkConnection($shopId);
        }
        $this->content = $shopId < 1
            ? $pages->notice('warning', $pages->t('Select one shop before configuring TLY Pay.'))
            : $pages->settings($shopId, preg_replace('/[^a-z0-9_]/', '', (string) Tools::getValue('tly_result', '')),
                preg_replace('/[^A-Za-z0-9_-]/', '', (string) Tools::getValue('tly_retry', '')));
        parent::initContent();
    }

    /**
     * Returns to the Settings tab with the result, or hands it to the opener from the popup through
     * the TlypayPopupResult carrying the relay page. When the window is unknown (popup null: an
     * expired, superseded or foreign return) the relay page closes a popup and sends a tab that
     * cannot close on to the Settings tab, so a popup never ends up showing the back office.
     * @param array{result: string, retry: string, popup: bool|null} $outcome
     */
    private function finish(int $shopId, array $outcome): never
    {
        if ($outcome['popup'] !== false) {
            throw new TlypayPopupResult($this->module->adminPages()->popupResult($outcome['result'], $outcome['retry'],
                $outcome['popup'] === null));
        }
        Tools::redirectAdmin($this->module->adminPages()->settingsUrl(['tly_result' => $outcome['result'],
            'tly_retry' => $outcome['retry']]));
    }
}
