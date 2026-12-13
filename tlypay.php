<?php

/**
 * Copyright (c) 2007-2026 PrestaShop SA.
 * Copyright (c) 2026 TLY Pay contributors.
 * SPDX-License-Identifier: AFL-3.0
 * Modified from the PrestaShop Validator Module Generator template on 2026-10-16.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

foreach ([
    'WidgetRelease', 'SiteMode', 'ReleaseConfig', 'ApiError', 'ValidationError', 'StoreView', 'PublicApiClient', 'SecretBox',
    'ClientRef', 'ConnectionRepository', 'EndpointRepository', 'PendingAuthorization', 'ConnectionService',
    'ConnectFlow', 'PaymentIntentRepository', 'CartAmount', 'PaymentCreationService', 'PaymentAuthorityService',
    'WebhookEventRepository', 'WebhookVerifier', 'ConnectionCheck', 'WebhookIntakeService', 'AssetIcons',
    'CheckoutAppearance', 'CheckoutPreview', 'CheckoutMode', 'CheckoutStopped', 'CheckoutService', 'HostOrders', 'OrderSynchronizer',
    'AdminPages', 'OrdersPage',
] as $tlypaySource) {
    require_once __DIR__ . '/src/' . $tlypaySource . '.php';
}
unset($tlypaySource);

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;
use TlyPay\PrestaShop\AdminPages;
use TlyPay\PrestaShop\ApiError;
use TlyPay\PrestaShop\ClientRef;
use TlyPay\PrestaShop\AssetIcons;
use TlyPay\PrestaShop\CheckoutAppearance;
use TlyPay\PrestaShop\CheckoutMode;
use TlyPay\PrestaShop\CheckoutService;
use TlyPay\PrestaShop\ConnectFlow;
use TlyPay\PrestaShop\ConnectionRepository;
use TlyPay\PrestaShop\ConnectionService;
use TlyPay\PrestaShop\EndpointRepository;
use TlyPay\PrestaShop\HostOrders;
use TlyPay\PrestaShop\OrdersPage;
use TlyPay\PrestaShop\OrderSynchronizer;
use TlyPay\PrestaShop\PaymentAuthorityService;
use TlyPay\PrestaShop\PaymentCreationService;
use TlyPay\PrestaShop\PaymentIntentRepository;
use TlyPay\PrestaShop\PendingAuthorization;
use TlyPay\PrestaShop\PublicApiClient;
use TlyPay\PrestaShop\ReleaseConfig;
use TlyPay\PrestaShop\WebhookEventRepository;
use TlyPay\PrestaShop\WebhookIntakeService;

/**
 * TLY Pay payment module: account connection per shop, "Crypto payment" option with the merchant's
 * checkout appearance (title, coin icons, coin names), embedded Widget or hosted checkout, signed
 * Webhook intake and order synchronization, and the Orders/Settings back office pages.
 */
class Tlypay extends PaymentModule
{
    /** Module order states, created at install and kept at uninstall. */
    public const ORDER_STATES = [
        'TLYPAY_OS_PARTIALLY_PAID' => ['name' => 'Partially paid (TLY Pay)', 'color' => '#FF8C00'],
        'TLYPAY_OS_REVIEW_REQUIRED' => ['name' => 'Payment review required (TLY Pay)', 'color' => '#DC143C'],
    ];
    /** Creating intents replayed per scheduled run. */
    private const RECOVERY_BATCH = 20;
    /** Request deadline of the connection recheck made while rendering checkout. */
    private const CHECKOUT_CHECK_TIMEOUT_SECS = 5;

    public function __construct()
    {
        $this->name = 'tlypay';
        $this->tab = 'payments_gateways';
        $this->version = '1.0.1';
        $this->author = 'TLY Pay';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->tabs = [
            ['class_name' => AdminPages::ORDERS_CONTROLLER, 'visible' => true, 'name' => 'TLY Pay',
                'parent_class_name' => 'AdminParentOrders'],
            ['class_name' => AdminPages::SETTINGS_CONTROLLER, 'visible' => false, 'name' => 'TLY Pay settings',
                'parent_class_name' => 'AdminParentOrders'],
        ];

        parent::__construct();

        $this->displayName = $this->trans('TLY Pay', [], 'Modules.Tlypay.Admin');
        $this->description = $this->trans('Accept crypto payments at checkout with TLY Pay. Orders update automatically when a payment is confirmed.',
            [], 'Modules.Tlypay.Admin');
        $this->confirmUninstall = $this->trans('Orders, payments and the connection records are kept. Uninstall TLY Pay?',
            [], 'Modules.Tlypay.Admin');
        // PrestaShop 9 compares `_PS_VERSION_` with `max` through version_compare() without padding, so
        // the bound names the last accepted patch release of the newest supported line.
        $this->ps_versions_compliancy = ['min' => '9.0', 'max' => '9.2.99'];
    }

    public function isUsingNewTranslationSystem(): bool
    {
        return true;
    }

    public function install(): bool
    {
        return parent::install()
            && (new EndpointRepository())->install()
            && (new PaymentIntentRepository())->install()
            && (new WebhookEventRepository())->install()
            && $this->installOrderStates()
            && $this->installCronToken()
            && $this->registerHook(['moduleRoutes', 'paymentOptions', 'actionFrontControllerSetMedia',
                'displayBackOfficeHeader', 'displayAdminAfterHeader', 'actionOrderStatusPostUpdate']);
    }

    /** @return array<string, array{controller: string, rule: string, keywords: array<mixed>, params: array<string, string>}> */
    public function hookModuleRoutes(array $params): array
    {
        return [
            'module-tlypay-webhook' => [
                'controller' => 'webhook',
                'rule' => 'tlypay/webhook',
                'keywords' => [],
                'params' => ['fc' => 'module', 'module' => $this->name],
            ],
        ];
    }

    /**
     * Offers the option with the shop's checkout appearance (title, icons and, when the merchant
     * shows them, the coin names) while the shop is connected, the wallet is set up and the cart
     * currency is the Store currency. A cart whose existing Payment
     * placing the order again would reopen keeps the option after the Store changed its pricing
     * currency, so the buyer can still pay that Payment. A connection check older than an hour is
     * repeated here with a short deadline, so readiness recovers without any admin action.
     *
     * @return list<PaymentOption>
     */
    public function hookPaymentOptions(array $params): array
    {
        $cart = $params['cart'] ?? null;
        if (!$this->active || !$cart instanceof Cart) {
            return [];
        }
        try {
            $shopId = (int) $cart->id_shop;
            if ((int) $this->context->shop->id !== $shopId) {
                return [];
            }
            $shopUrl = $this->shopUrl($shopId);
            $currency = new Currency((int) $cart->id_currency);
            $this->connectionService()->refresh($shopId, $shopUrl, time(), false, self::CHECKOUT_CHECK_TIMEOUT_SECS);
            $connection = $this->connections()->get($shopId);
            $endpoint = $this->endpoints()->get($shopId);
            $intent = $this->intents()->get($shopId, (int) $cart->id);
            $reopens = CheckoutService::reopens($intent, $connection, $endpoint, $cart, $currency);
            // A cart whose Payment closed without funds, or changed while it was open, pays on a copy.
            $available = $reopens || ((!PaymentCreationService::reusable($intent)
                    || CheckoutService::replaceable($intent, $reopens))
                && ConnectionService::paymentsReady($connection, $endpoint, (string) $currency->iso_code)
                && (int) $currency->precision === $connection['decimals']);
            if (!$available || $connection['shop_url'] !== $shopUrl || Order::getIdByCartId((int) $cart->id)) {
                return [];
            }
            $assets = $connection['payment_assets'];
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('TLY Pay is hidden at checkout: ' . $e->getMessage(), 2, null, 'TlyPay');
            return [];
        }
        $action = $this->context->link->getModuleLink($this->name, 'payment', [], true);
        $shown = $this->checkoutPresentation($shopId, $assets);
        $option = new PaymentOption();
        // The theme escapes the title; the form and the additional information are markup.
        $option->setModuleName($this->name)
            ->setCallToActionText($shown['title'])
            ->setAction($action)
            ->setForm('<form id="tlypay-checkout-form" method="post" action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8')
                . '"><input type="hidden" name="tlypay_place" value="1"></form>');
        // Without coin names the option has no additional information, so the theme renders no box for it.
        if ($shown['information'] !== '') {
            $option->setAdditionalInformation($shown['information']);
        }
        if ($shown['logo'] !== '') {
            $option->setLogo($shown['logo']);
        }
        return [$option];
    }

    /**
     * The translated texts of the option in the shop domain: the default title, the sentence that
     * names the coins with its list patterns, and the generic sentence. The patterns keep their
     * placeholders; `CheckoutAppearance` and the settings script fill them.
     * @return array{title: string, coinNames: string, generic: string, listBetween: string, listLast: string}
     */
    public function checkoutText(): array
    {
        // Module::trans() may apply legacy entities; the texts are escaped where they are printed.
        return array_map(static fn(string $text): string => htmlspecialchars_decode($text, ENT_QUOTES), [
            'title' => $this->trans('Crypto payment', [], 'Modules.Tlypay.Shop'),
            'coinNames' => $this->trans('Pay with %coins%.', [], 'Modules.Tlypay.Shop'),
            'generic' => $this->trans('Pay with supported crypto assets through TLY Pay Checkout.', [], 'Modules.Tlypay.Shop'),
            'listBetween' => $this->trans('%list%, %next%', [], 'Modules.Tlypay.Shop'),
            'listLast' => $this->trans('%list% and %last%', [], 'Modules.Tlypay.Shop'),
        ]);
    }

    /**
     * What the option shows for a shop: the plain title, the logo (the icon row as one image, '' without
     * icons), the icons it is made of, the sentence that names the coins, and the additional
     * information markup ('' unless the coin names are shown). A non-null `$marks`, `$names` or
     * `$title` replaces the saved value, which is how the preview shows unsaved choices; nothing is saved.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param list<string>|null $marks
     * @return array{title: string, logo: string, icons: list<array{mark: string, label: string, file: string, accepted: bool}>, names: bool, coinNames: string, information: string}
     */
    public function checkoutPresentation(int $shopId, array $assets, ?array $marks = null, ?bool $names = null,
        ?string $title = null): array
    {
        $text = $this->checkoutText();
        $selection = $marks ?? AssetIcons::selection($shopId, $assets);
        $names ??= CheckoutAppearance::showsCoinNames($shopId);
        $custom = $title === null ? null : CheckoutAppearance::sanitizeTitle($title, $text['title']);
        $icons = AssetIcons::shown($assets, $selection);
        $coinNames = CheckoutAppearance::coinNames($assets, $selection, $text);
        return [
            'title' => match ($custom) {
                null => CheckoutAppearance::title($shopId, $text['title']),
                '' => $text['title'],
                default => $custom,
            },
            'logo' => AssetIcons::logo($icons),
            'icons' => $icons,
            'names' => $names,
            'coinNames' => $coinNames,
            'information' => $names ? '<p class="tlypay-checkout-description">'
                . htmlspecialchars($coinNames, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>' : '',
        ];
    }

    /**
     * "Sync with TLY Pay store": re-reads the Store through the connection check, then saves the coins
     * it accepts now as the checkout icons. A failed check returns its result code and keeps the
     * selection; the title and the coin names switch are never changed.
     */
    public function syncCheckoutIcons(int $shopId): string
    {
        try {
            $this->connectionService()->refresh($shopId, $this->shopUrl($shopId), time(), true);
            $connection = $this->connections()->get($shopId);
        } catch (RuntimeException) {
            return 'check_failed';
        }
        if ($connection === null) {
            return 'connection_required';
        }
        if ($connection['last_err'] !== '') {
            return $connection['last_err'];
        }
        AssetIcons::save($shopId, AssetIcons::accepted($connection['payment_assets']));
        return 'checkout_icons_synced';
    }

    /** Registers the stylesheet of the option icons on a storefront controller. */
    public function registerCheckoutStyle(object $controller): void
    {
        $controller->registerStylesheet('module-tlypay-checkout', 'modules/' . $this->name . '/views/css/checkout.css',
            ['media' => 'all', 'priority' => 200, 'version' => $this->version]);
    }

    /** Preloads the Widget on the checkout page in embedded mode and styles the option icons. */
    public function hookActionFrontControllerSetMedia(array $params): void
    {
        $controller = $this->context->controller;
        if (!$this->active || !is_object($controller) || ($controller->php_self ?? '') !== 'order') {
            return;
        }
        $this->registerCheckoutStyle($controller);
        $shopId = (int) $this->context->shop->id;
        try {
            if (CheckoutMode::get($shopId) !== CheckoutMode::EMBEDDED) {
                return;
            }
            $release = ReleaseConfig::current();
        } catch (\Throwable) {
            return;
        }
        Media::addJsDef(['tlypayCheckout' => [
            'scriptUrl' => $release->widgetScriptUrl(),
            'timeoutMs' => $release->widgetActionTimeoutSecs * 1000,
            'paidStatuses' => ['paid', 'overpaid'],
            'formId' => 'tlypay-checkout-form',
            'text' => $this->paymentNotices() + [
                'opening' => $this->trans('Opening payment window...', [], 'Modules.Tlypay.Shop'),
            ],
        ]]);
        $controller->registerJavascript('module-tlypay-checkout', 'modules/' . $this->name . '/views/js/checkout.js',
            ['position' => 'bottom', 'priority' => 200, 'version' => $this->version]);
    }

    /** Guidance is shared by the Widget, native form and buyer return. */
    public function paymentNotices(): array
    {
        return [
            'closed' => $this->trans('Payment window closed. Place the order again to continue paying.', [], 'Modules.Tlypay.Shop'),
            'partially_paid' => $this->trans('Only part of the payment arrived. Do not send the rest to the same address. Contact the shop for help.', [], 'Modules.Tlypay.Shop'),
            'expired' => $this->trans('This payment expired. Do not send funds to it. Place the order again to pay with a new payment.', [], 'Modules.Tlypay.Shop'),
            'cancelled' => $this->trans('This payment was cancelled. Do not send funds to it. Place the order again to pay with a new payment.', [], 'Modules.Tlypay.Shop'),
            'review_required' => $this->trans('The shop needs to review your payment. Do not pay again. Contact the shop for help.', [], 'Modules.Tlypay.Shop'),
        ];
    }

    /** A back office asset URL carrying the module version, so browsers drop the old file after an upgrade. */
    public function assetUri(string $path): string
    {
        return $this->getPathUri() . $path . '?v=' . rawurlencode((string) $this->version);
    }

    /** Loads the module stylesheet on the Dashboard, where the onboarding banner may appear. */
    public function hookDisplayBackOfficeHeader(array $params): string
    {
        $controller = $this->context->controller;
        if (!is_object($controller) || ($controller->controller_name ?? '') !== 'AdminDashboard') {
            return '';
        }
        $controller->addCSS($this->assetUri('views/css/admin.css'));
        Media::addJsDef(['tlypayPsConnect' => $this->adminPages()->connectScriptConfig()]);
        $controller->addJS($this->assetUri('views/js/admin-connect.js'));
        return '';
    }

    /** Shows the onboarding banner on the Dashboard until the shop is connected. */
    public function hookDisplayAdminAfterHeader(array $params): string
    {
        $controller = $this->context->controller;
        if (!is_object($controller) || ($controller->controller_name ?? '') !== 'AdminDashboard'
            || Shop::getContext() !== Shop::CONTEXT_SHOP) {
            return '';
        }
        try {
            return $this->adminPages()->banner((int) Shop::getContextShopID());
        } catch (\Throwable) {
            return '';
        }
    }

    /** The Configure button opens the Settings tab. */
    public function getContent(): string
    {
        Tools::redirectAdmin($this->adminPages()->settingsUrl());
    }

    /** Starts an account connection for the back office; returns the consent page URL. */
    public function startConnection(int $shopId, bool $popup, string $adminUrl): string
    {
        $employeeId = (int) ($this->context->employee->id ?? 0);
        if ($employeeId < 1 || Shop::getContext() !== Shop::CONTEXT_SHOP || (int) Shop::getContextShopID() !== $shopId) {
            throw new \TlyPay\PrestaShop\ValidationError('connection_expired');
        }
        $attempt = Tools::getValue('tly_attempt');
        $flow = $this->connectFlow();
        if ($popup && is_string($attempt)) {
            $flow = $flow->forPopup($attempt);
        }
        return $flow->start($shopId, $this->shopUrl($shopId), $this->shopCurrency($shopId), $employeeId,
            $popup, $adminUrl, (bool) Configuration::get('PS_REWRITING_SETTINGS'), time());
    }

    /** @return array{result: string, retry: string, popup: bool|null} Popup null: the window is unknown. */
    public function completeConnection(int $shopId, string $state): array
    {
        try {
            return $this->connectFlow()->complete($shopId, $this->shopUrl($shopId), $this->shopCurrency($shopId),
                (int) ($this->context->employee->id ?? 0), $state, time());
        } catch (\TlyPay\PrestaShop\ValidationError $e) {
            return ['result' => $e->publicCode, 'retry' => '', 'popup' => false];
        }
    }

    /**
     * Creates the cart's Payment when the order is placed.
     * @return array{payment_id: string, mode: string, hosted_url: string, return_url: ?string}
     */
    public function startCheckout(Cart $cart): array
    {
        $shopId = (int) $cart->id_shop;
        $returnUrl = $this->context->link->getModuleLink($this->name, 'return',
            ['id_cart' => (int) $cart->id, 'key' => (string) $cart->secure_key], true);
        return $this->checkoutService()->start($shopId, (int) $cart->id, $this->shopUrl($shopId),
            new Currency((int) $cart->id_currency), static fn(int $id): Cart => new Cart($id),
            CheckoutMode::get($shopId), $returnUrl);
    }

    /**
     * A cart keeps one Payment for life. When it closed without funds, or the cart changed while it was
     * open (it is cancelled first), placing the order again continues on a copy of the cart, which gets
     * its own Payment; the old cart and its Payment stay as they are.
     * @return Cart|null The copy, now the customer's cart, or null when the cart's Payment still applies.
     */
    public function replaceClosedCart(Cart $cart): ?Cart
    {
        $shopId = (int) $cart->id_shop;
        $cartId = (int) $cart->id;
        $intent = $this->intents()->get($shopId, $cartId);
        $connection = $this->connections()->get($shopId);
        $endpoint = $this->endpoints()->get($shopId);
        $currency = new Currency((int) $cart->id_currency);
        $reopens = CheckoutService::reopens($intent, $connection, $endpoint, $cart, $currency);
        // Nothing is cancelled or copied unless the copy can get a Payment in the Store's current currency.
        if (!CheckoutService::replaceable($intent, $reopens) || Order::getIdByCartId($cartId)
            || !ConnectionService::paymentsReady($connection, $endpoint, (string) $currency->iso_code)
            || (int) $currency->precision !== $connection['decimals']) {
            return null;
        }
        if (!CheckoutService::closedWithoutFunds($intent)) {
            $this->synchronizer()->cancelStale($shopId, $cartId, $this->shopUrl($shopId));
            if (!CheckoutService::closedWithoutFunds($this->intents()->get($shopId, $cartId))) {
                return null;
            }
        }
        $copy = $cart->duplicate();
        if (!is_array($copy) || empty($copy['success']) || !($copy['cart'] ?? null) instanceof Cart) {
            throw new RuntimeException('The cart could not be copied for a new payment');
        }
        $this->context->cart = $copy['cart'];
        $this->context->cookie->id_cart = (int) $copy['cart']->id;
        $this->context->cookie->write();
        return $copy['cart'];
    }

    /**
     * When PrestaShop cancels an order, cancels the TLY Pay Payment of its cart while it is still open,
     * so the customer cannot pay a cancelled order (OrderSynchronizer::cancelOpen()). The hook runs
     * after the state change; a failure is logged and never blocks it.
     */
    public function hookActionOrderStatusPostUpdate(array $params): void
    {
        $state = $params['newOrderStatus'] ?? null;
        $orderId = (int) ($params['id_order'] ?? 0);
        $cancelled = (int) Configuration::get('PS_OS_CANCELED');
        if (!is_object($state) || $orderId < 1 || $cancelled < 1 || (int) ($state->id ?? 0) !== $cancelled) {
            return;
        }
        try {
            $order = new Order($orderId);
            $shopId = (int) $order->id_shop;
            $result = $this->synchronizer()->cancelOpen($shopId, (int) $order->id_cart, $this->shopUrl($shopId));
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('TLY Pay could not cancel the Payment of cancelled order ' . $orderId . ': '
                . $e->getMessage(), 3, null, 'TlyPay');
            return;
        }
        if ($result !== 'no_payment') {
            PrestaShopLogger::addLog('TLY Pay Payment of cancelled order ' . $orderId . ': ' . $result, 1, null, 'TlyPay');
        }
    }

    /** Applies the authoritative Payment status of a cart to its orders. */
    public function reconcileCart(int $cartId, ?int $shopId = null): string
    {
        $shopId ??= (int) $this->context->shop->id;
        return $this->synchronizer()->reconcile($shopId, $cartId, $this->shopUrl($shopId));
    }

    /** The existing per-shop cron route runs bounded batches independently of buyer traffic. */
    public function runScheduled(int $shopId, int $nowSecs): void
    {
        $shopUrl = $this->shopUrl($shopId);
        $this->connectionService()->refresh($shopId, $shopUrl, $nowSecs);
        $connection = $this->connections()->get($shopId);
        $intents = $this->intents();
        $delay = ReleaseConfig::current()->paymentRecoveryDelaySecs;
        $available = $connection !== null && $connection['last_err'] !== 'store_identity_mismatch'
            && $connection['shop_url'] === $shopUrl;
        if ($available) {
            $creation = new PaymentCreationService($intents, $this->apiClient($connection),
                ClientRef::saved() ?? '', $this->logger());
            $creation->recoverDue($shopId, $connection['store_id'], $delay, self::RECOVERY_BATCH, $nowSecs);
        } else {
            foreach ($intents->dueAt($shopId, gmdate('Y-m-d H:i:s', $nowSecs - $delay), self::RECOVERY_BATCH, $nowSecs) as $intent) {
                $intents->attempted($intent, 'no_connection');
                $intents->defer($intent, $nowSecs + 3600);
            }
        }
        $sync = $this->synchronizer();
        $intake = $this->webhookIntake();
        foreach ($this->events()->due($shopId, $nowSecs, self::RECOVERY_BATCH) as $event) {
            $intake->processSaved($shopId, (int) $event['id_cart'], $event['event_id'], $event['signed_status'],
                (int) $event['signed_version'], $nowSecs,
                static fn(int $cart, string $status, int $version) =>
                    $sync->reconcile($shopId, $cart, $shopUrl, $status, $version));
        }
        foreach ($intents->pollDue($shopId, $nowSecs, self::RECOVERY_BATCH) as $intent) {
            $cart = $intent['cart_id'];
            if (!$available || $intent['store_id'] !== $connection['store_id']) {
                $intents->defer($intent, $nowSecs + 3600);
                continue;
            }
            try {
                if (in_array($intent['status'], [null, 'open'], true)
                    && $sync->cancelAt($shopId, $cart, $shopUrl, $nowSecs) !== 'order_active') {
                    continue;
                }
                $sync->reconcile($shopId, $cart, $shopUrl);
            } catch (Throwable $err) {
                if ($err instanceof ApiError && $err->retryDelay() > 0) {
                    $intents->defer($intent, $nowSecs + $err->retryDelay());
                }
                PrestaShopLogger::addLog('TLY Pay will retry the payment check of cart ' . $cart, 2, null, 'TlyPay');
            }
        }
    }

    public function shopUrl(int $shopId): string
    {
        $shop = new Shop($shopId);
        if ($shopId < 1 || (int) $shop->id !== $shopId || !$shop->active
            || !Configuration::get('PS_SSL_ENABLED', null, null, $shopId)) {
            throw new \TlyPay\PrestaShop\ValidationError('https_required');
        }
        // getBaseURL() answers http:// outside an https request (cron, CLI); SSL is required above.
        $url = 'https://' . $shop->domain_ssl . $shop->getBaseURI();
        ConnectionService::webhookUrl($url);
        return $url;
    }

    private function shopCurrency(int $shopId): string
    {
        $currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT', null, null, $shopId));
        if (!is_string($currency->iso_code) || $currency->iso_code === '') {
            throw new RuntimeException('Shop currency is unavailable');
        }
        return $currency->iso_code;
    }

    public function connections(): ConnectionRepository
    {
        return new ConnectionRepository();
    }

    public function endpoints(): EndpointRepository
    {
        return new EndpointRepository();
    }

    public function intents(): PaymentIntentRepository
    {
        return new PaymentIntentRepository();
    }

    public function events(): WebhookEventRepository
    {
        return new WebhookEventRepository();
    }

    public function connectionService(): ConnectionService
    {
        return new ConnectionService($this->connections(), $this->endpoints());
    }

    public function connectFlow(): ConnectFlow
    {
        return new ConnectFlow(new PendingAuthorization(), $this->connections(), $this->connectionService());
    }

    public function checkoutService(): CheckoutService
    {
        return new CheckoutService($this->connections(), $this->endpoints(), $this->intents(), $this->logger());
    }

    public function hostOrders(): HostOrders
    {
        return new HostOrders($this, $this->context, static fn(int $id): Cart => new Cart($id));
    }

    public function synchronizer(): OrderSynchronizer
    {
        return new OrderSynchronizer($this->intents(),
            new PaymentAuthorityService($this->connections(), $this->endpoints(), $this->intents()),
            $this->hostOrders(), $this->logger());
    }

    public function webhookIntake(): WebhookIntakeService
    {
        return new WebhookIntakeService($this->connections(), $this->endpoints(), $this->events(), $this->intents(),
            $this->logger());
    }

    /** @param array<string, mixed> $connection */
    public function apiClient(array $connection): PublicApiClient
    {
        return new PublicApiClient($connection['api_origin'], $connection['api_key']);
    }

    public function adminPages(): AdminPages
    {
        return new AdminPages($this);
    }

    public function ordersPage(): OrdersPage
    {
        return new OrdersPage($this, $this->adminPages());
    }

    private function logger(): Closure
    {
        return static function (string $line): void {
            PrestaShopLogger::addLog($line, 2, null, 'TlyPay');
        };
    }

    /** Creates the module order states once; they block fulfillment and are never paid states. */
    private function installOrderStates(): bool
    {
        foreach (self::ORDER_STATES as $key => $definition) {
            if ((int) Configuration::get($key) > 0) {
                continue;
            }
            $state = new OrderState();
            foreach (Language::getLanguages(false) as $language) {
                $state->name[(int) $language['id_lang']] = $definition['name'];
            }
            $state->send_email = false;
            $state->color = $definition['color'];
            $state->unremovable = true;
            $state->logable = false;
            $state->invoice = false;
            $state->paid = false;
            $state->module_name = $this->name;
            if (!$state->add() || !Configuration::updateGlobalValue($key, (string) $state->id)) {
                return false;
            }
        }
        return true;
    }

    /** A random token protects the scheduled maintenance route; kept across reinstalls. */
    private function installCronToken(): bool
    {
        $token = Configuration::get('TLYPAY_CRON_TOKEN');
        return (is_string($token) && preg_match('/\A[0-9a-f]{40}\z/D', $token) === 1)
            || Configuration::updateGlobalValue('TLYPAY_CRON_TOKEN', bin2hex(random_bytes(20)));
    }
}
