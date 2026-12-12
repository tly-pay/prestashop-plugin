<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The storefront preview of the Checkout appearance panel: the "Crypto payment" option row inside the
 * active theme's layout, so the merchant sees the title, the checkout icons and the coin names with
 * the shop's own styles before saving them. Only a request carrying a preview token signed in the back
 * office for an active employee of this shop is answered; the page is `noindex`, is never cached and
 * may be framed by this origin only.
 *
 * Request: `module/tlypay/preview?tly_token=<token>&tly_marks=<mark>,<mark>&tly_names=<0|1>&tly_title=<text>`.
 * Each of `tly_marks`, `tly_names` and `tly_title` replaces the saved value when present: an empty
 * `tly_marks` shows no icons, and `tly_title` is sanitized like the saved title (empty means the
 * default). Only saved settings and the stored connection are read: no cart, no order, no TLY Pay
 * request, and nothing is saved.
 */
class TlypayPreviewModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    /** The row markup of an authorized request. */
    private string $row = '';

    public function postProcess()
    {
        foreach (\TlyPay\PrestaShop\CheckoutPreview::HEADERS as $header) {
            header($header);
        }
        [$status, $body] = $this->handle(Tools::getValue('tly_token'), Tools::getValue('tly_marks', null),
            Tools::getValue('tly_names', null), Tools::getValue('tly_title', null), time());
        if ($status !== 200) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8');
            echo $body, "\n";
            exit;
        }
        $this->row = $body;
    }

    /**
     * Checks the token and the unsaved choices of the panel.
     * @return array{0: int, 1: string} 200 with the row markup, or 403/400 with a plain message.
     */
    public function handle(mixed $token, mixed $marks, mixed $names, mixed $title, int $nowSecs): array
    {
        $shopId = (int) $this->context->shop->id;
        $employeeId = is_string($token) ? \TlyPay\PrestaShop\CheckoutPreview::employee($token, $shopId, $nowSecs) : null;
        if ($employeeId === null || !self::activeEmployee($employeeId)) {
            return [403, $this->module->getTranslator()->trans('You are not allowed to preview TLY Pay checkout.', [], 'Modules.Tlypay.Shop')];
        }
        // Such values never come from the panel; its frame keeps the plain fallback then.
        if (($marks !== null && !is_string($marks)) || !in_array($names, [null, '0', '1'], true)
            || ($title !== null && !is_string($title))) {
            return [400, $this->module->getTranslator()->trans('Choose valid checkout icons.', [], 'Modules.Tlypay.Shop')];
        }
        try {
            $assets = $this->module->connections()->get($shopId)['payment_assets'] ?? [];
        } catch (\RuntimeException) {
            $assets = [];
        }
        $shown = $this->module->checkoutPresentation($shopId, $assets,
            $marks === null ? null : \TlyPay\PrestaShop\AssetIcons::sanitize($marks === '' ? [] : explode(',', $marks)),
            $names === null ? null : $names === '1', $title);
        return [200, \TlyPay\PrestaShop\CheckoutPreview::row($this->themeVariant(), $shown['title'], $shown['logo'],
            $shown['information'])];
    }

    public function initContent()
    {
        parent::initContent();
        $this->context->smarty->assign('tlypay_preview_row', $this->row);
        $this->setTemplate('module:tlypay/views/templates/front/preview.tpl');
    }

    /** The option icons are styled as on the checkout page. */
    public function setMedia()
    {
        $result = parent::setMedia();
        $this->module->registerCheckoutStyle($this);
        return $result;
    }

    /** The theme's layout without header, columns and footer, as the core selects it for `content_only`. */
    public function getLayout()
    {
        return 'layouts/layout-content-only.tpl';
    }

    /** The page is the checkout for the theme's styles (`body#checkout`) and is never indexed. */
    public function getTemplateVarPage()
    {
        $page = parent::getTemplateVarPage();
        $page['page_name'] = 'checkout';
        $page['body_classes']['page-order'] = true;
        $page['meta']['robots'] = 'noindex, nofollow';
        return $page;
    }

    /** The payment option markup of the shop's theme; classic when the theme cannot be read. */
    private function themeVariant(): string
    {
        try {
            $theme = $this->context->shop->theme;
            return \TlyPay\PrestaShop\CheckoutPreview::variant((string) $theme->getName(), (string) $theme->get('parent'),
                (string) $theme->get('version'));
        } catch (\Throwable) {
            return \TlyPay\PrestaShop\CheckoutPreview::CLASSIC;
        }
    }

    private static function activeEmployee(int $employeeId): bool
    {
        $employee = new Employee($employeeId);
        return Validate::isLoadedObject($employee) && (bool) $employee->active;
    }
}
