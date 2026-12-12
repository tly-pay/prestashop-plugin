<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use RuntimeException;

/**
 * Renders the back office of the module: the branded header with the connection status, the
 * Orders and Settings tabs, the connection, checkout mode, checkout appearance and Advanced (site,
 * disconnect) panels, the result feedback of the connection flow, the popup relay page and the
 * Dashboard onboarding banner. All text goes through the module's translations and is escaped exactly
 * once here.
 */
final class AdminPages
{
    public const ORDERS_CONTROLLER = 'AdminTlypayOrders';
    public const SETTINGS_CONTROLLER = 'AdminTlypaySettings';
    public const WINDOW_FEATURES = 'popup,width=520,height=720';

    public function __construct(private readonly \Tlypay $module)
    {
    }

    /** @param array<string, mixed> $params */
    public function ordersUrl(array $params = []): string
    {
        return \Context::getContext()->link->getAdminLink(self::ORDERS_CONTROLLER, true, [], $params);
    }

    /** @param array<string, mixed> $params */
    public function settingsUrl(array $params = []): string
    {
        return \Context::getContext()->link->getAdminLink(self::SETTINGS_CONTROLLER, true, [], $params);
    }

    public function checkConnection(int $shopId): void
    {
        try {
            $current = $this->module->connections()->get($shopId);
            if ($current !== null && $current['next_check_at'] <= time()) {
                $this->module->connectionService()->refresh($shopId, $this->module->shopUrl($shopId), time(), true);
            }
        } catch (RuntimeException) {
            // The settings and order views remain available if the saved binding cannot be read.
        }
    }

    private function canConnect(): bool
    {
        if (\Shop::getContext() !== \Shop::CONTEXT_SHOP) {
            return false;
        }
        try {
            $this->module->shopUrl((int) \Shop::getContextShopID());
            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * The connection status of a shop for the header pill and panels.
     * @return array{key: string, label: string, connection: ?array<string, mixed>, endpoint: ?array<string, mixed>, configured: bool, ready: bool, wallet: bool, attention: bool, unreadable: bool}
     */
    public function status(int $shopId): array
    {
        $connection = null;
        $endpoint = null;
        $unreadable = false;
        try {
            $connection = $this->module->connections()->get($shopId);
            $endpoint = $this->module->endpoints()->get($shopId);
        } catch (RuntimeException) {
            $unreadable = true;
        }
        $ready = $this->canConnect() && ConnectionService::gatewayReady($connection, $endpoint);
        $wallet = $ready && $connection['payments_ready'] !== true;
        $configured = $connection !== null || $unreadable;
        $attention = $configured && !$ready;
        [$key, $label] = match (true) {
            $wallet => ['pending', $this->t('Wallet setup needed')],
            $ready => ['ok', $this->t('Connected')],
            $attention => ['warn', $this->t('Needs attention')],
            default => ['off', $this->t('Not connected')],
        };
        return ['key' => $key, 'label' => $label, 'connection' => $connection, 'endpoint' => $endpoint,
            'configured' => $configured, 'ready' => $ready, 'wallet' => $wallet, 'attention' => $attention,
            'unreadable' => $unreadable];
    }

    /**
     * The page chrome around one tab's body. Until the shop is connected the header action starts the
     * connection as the Connect forms do (views/js/admin-connect.js opens the popup; when the browser
     * blocks it, or without the script, the link continues in this tab); once a connection is saved it
     * opens the TLY Pay account.
     * @param array<string, mixed> $status
     */
    public function shell(string $tab, array $status, string $body): string
    {
        $release = $this->release();
        $waiting = '';
        if (!$this->canConnect()) {
            $action = '';
            $body = $this->feedback('https_required') . $body;
        } elseif (!$status['configured']) {
            $action = '<a class="btn btn-primary tlypay-ps-connect-link" href="' . $this->esc($this->settingsUrl(['action' => 'connect']))
                . '">' . $this->t('Connect TLY Pay') . '</a>';
            // The Settings tab has this note in its connection panel; the other tabs show it under the tabs.
            $waiting = $tab === 'settings' ? '' : '<div role="status" aria-live="polite">'
                . '<div id="tlypay-ps-connect-status" class="notice notice-info inline" hidden><p>' . $this->t('Finish the connection in the TLY Pay window.')
                . ' <a href="' . $this->esc($this->settingsUrl()) . '">' . $this->t('Refresh status') . '</a></p></div></div>';
        } else {
            $action = $release === null ? '' : '<a class="btn btn-default" href="' . $this->esc($release->consoleOrigin)
                . '" target="_blank" rel="noopener noreferrer">' . $this->t('Open TLY Pay account') . '</a>';
        }
        return '<div class="tlypay-ps-admin">'
            . '<header class="tlypay-ps-hero"><div class="tlypay-ps-hero__brand">'
            . '<span class="tlypay-ps-hero__mark"><img src="' . $this->esc($this->module->getPathUri() . 'views/img/tly-pay-mark.svg')
            . '" alt="" width="48" height="23"></span><div>'
            . '<h1 class="tlypay-ps-hero__title">' . $this->t('TLY Pay for PrestaShop') . '</h1>'
            . '<p class="tlypay-ps-hero__subtitle">' . $this->t('Accept crypto payments at checkout. Orders update automatically when a payment is confirmed.') . '</p>'
            . '</div></div><div class="tlypay-ps-hero__status">' . $this->badge($status['key'], $status['label']) . $action . '</div></header>'
            . '<nav class="tlypay-ps-tabs" aria-label="' . $this->t('TLY Pay views') . '">'
            . '<a class="nav-tab' . ($tab === 'orders' ? ' nav-tab-active" aria-current="page' : '') . '" href="' . $this->esc($this->ordersUrl()) . '">' . $this->t('Orders') . '</a>'
            . '<a class="nav-tab' . ($tab === 'settings' ? ' nav-tab-active" aria-current="page' : '') . '" href="' . $this->esc($this->settingsUrl()) . '">' . $this->t('Settings') . '</a>'
            . '</nav>' . $waiting . $body . '</div>';
    }

    /** One status badge. */
    public function badge(string $key, string $escapedLabel): string
    {
        return '<span class="tlypay-ps-status tlypay-ps-status--' . $this->esc($key)
            . '"><span class="tlypay-ps-status__dot" aria-hidden="true"></span>' . $escapedLabel . '</span>';
    }

    /** The Settings tab: connection, checkout mode, checkout appearance and Advanced panels with the result feedback. */
    public function settings(int $shopId, string $result, string $retry): string
    {
        $status = $this->status($shopId);
        $connection = $status['connection'];
        $body = $this->feedback($result);
        if ($status['unreadable']) {
            $body .= $this->notice('error', $this->t('The saved connection cannot be read with the current server configuration. Ask your site administrator to restore the previous configuration, or disconnect TLY Pay and connect again.'));
        } elseif ($connection !== null && $connection['last_err'] !== '' && $connection['last_err'] !== $result) {
            $body .= $status['ready']
                ? $this->notice('info', $this->unverifiedText())
                : $this->feedback($connection['last_err']);
        }
        if ($this->incomplete()) {
            $body .= $this->notice('error', $this->t('The server configuration for TLY Pay is incomplete. Ask your site administrator to complete it, then reload this page.'));
        }
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $retry) === 1) {
            $body .= '<form method="post" action="' . $this->esc($this->settingsUrl()) . '">' . $this->tokenField()
                . '<input type="hidden" name="submitTlypayRetry" value="1"><input type="hidden" name="state" value="'
                . $this->esc($retry) . '"><p><button type="submit" class="btn btn-default">'
                . $this->t('Retry connection validation') . '</button></p></form>';
        }
        $heading = match (true) {
            $status['wallet'] => $this->t('Finish the wallet setup in TLY Pay'),
            $status['ready'] => $this->t('Your store is connected'),
            $status['attention'] => $this->t('TLY Pay is unavailable at checkout'),
            default => $this->t('Connect your TLY Pay account'),
        };
        $panel = '<section class="tlypay-ps-panel" id="tlypay-ps-setup-guide"><h2 class="tlypay-ps-panel__title">' . $heading . '</h2>';
        if ($status['wallet']) {
            $panel .= '<p>' . $this->esc((string) $connection['display_name']) . ' &mdash; ' . $this->walletSetupText() . ' ' . $this->consoleLink() . '</p>'
                . '<p>' . $this->t('This page checks again each time it opens; the module also rechecks at checkout, so no reconnect is needed once the wallet is ready.') . '</p>';
        } elseif ($status['ready']) {
            $panel .= '<p>' . $this->esc((string) $connection['display_name']) . ' &mdash; ' . $this->t('Payment credentials are valid. Complete a payment and check that its order updates to verify notification delivery.') . '</p>';
        } elseif ($status['attention']) {
            $panel .= '<p>' . $this->t('Customers cannot choose TLY Pay until this is resolved. Follow the message above, then reload this page. If the problem continues, reconnect TLY Pay.') . '</p>';
        } else {
            $panel .= '<p>' . $this->t('Authorize this shop in TLY Pay. The module will securely receive and save the configuration for you.') . '</p>';
        }
        if (!$status['ready']) {
            $panel .= '<ol><li>' . $this->t('A TLY Pay window opens. Sign in to your account; if your browser blocks the window, the same steps continue in this tab.') . '</li>'
                . '<li>' . $this->t('Check the shop website and payment permissions, then approve the connection.') . '</li>'
                . '<li>' . $this->t('This page updates automatically. The module validates your store and configures payment notifications.') . '</li></ol>'
                . '<p>' . $this->t('Your shop needs HTTPS, friendly URLs, and the same currency as your TLY Pay payment configuration.') . '</p>';
        }
        if ($this->canConnect()) {
            $panel .= '<div role="status" aria-live="polite">'
                . '<div id="tlypay-ps-connect-status" class="notice notice-info inline" hidden><p>' . $this->t('Finish the connection in the TLY Pay window.')
                . ' <a href="' . $this->esc($this->settingsUrl()) . '">' . $this->t('Refresh status') . '</a></p></div></div>'
                . '<form id="tlypay-ps-connect-form" method="post" action="' . $this->esc($this->settingsUrl()) . '">' . $this->tokenField()
                . '<input type="hidden" name="submitTlypayConnect" value="1"><p><button type="submit" class="btn ' . ($status['ready'] ? 'btn-default' : 'btn-primary') . '">'
                . ($status['configured'] ? $this->t('Reconnect TLY Pay') : $this->t('Connect TLY Pay')) . '</button></p></form>';
        }
        $panel .= '</section>';
        $mode = CheckoutMode::get($shopId);
        $panel .= '<section class="tlypay-ps-panel" id="tlypay-ps-checkout"><h2 class="tlypay-ps-panel__title">' . $this->t('Checkout') . '</h2>'
            . '<p>' . $this->t('Choose where customers pay. The hosted page is also used when the payment window cannot open.') . '</p>'
            . '<form method="post" action="' . $this->esc($this->settingsUrl()) . '">' . $this->tokenField()
            . '<input type="hidden" name="submitTlypayCheckoutMode" value="1"><fieldset class="tlypay-ps-choice"><legend class="screen-reader-text">' . $this->t('Checkout mode') . '</legend>';
        foreach ($this->checkoutModes() as $value => $option) {
            $panel .= '<label class="tlypay-ps-choice__option"><input type="radio" class="tlypay-ps-choice__input" name="checkout_mode" value="' . $value . '"'
                . ($mode === $value ? ' checked' : '') . '><span class="tlypay-ps-choice__card"><span class="tlypay-ps-choice__title">' . $option['label']
                . '</span><span class="tlypay-ps-choice__text">' . $option['description'] . '</span><span class="tlypay-ps-choice__check" aria-hidden="true"></span></span></label>';
        }
        $panel .= '</fieldset><p><button type="submit" class="btn btn-default">' . $this->t('Save') . '</button></p></form>';
        $cronToken = \Configuration::get('TLYPAY_CRON_TOKEN');
        if ($this->canConnect() && is_string($cronToken) && $cronToken !== '') {
            $panel .= '<p class="tlypay-ps-panel__hint">' . $this->t('Optional: schedule this address every few minutes to recheck the connection and recover interrupted payments without waiting for a notification:')
                . ' <code>' . $this->esc(\Context::getContext()->link->getModuleLink('tlypay', 'cron', ['token' => $cronToken], true)) . '</code></p>';
        }
        $panel .= '</section>';
        $panel .= $this->appearance($shopId, $connection['payment_assets'] ?? [], $status['ready']);
        $panel .= $this->advanced($status['configured']);
        return $this->shell('settings', $status, $body . '<div class="tlypay-ps-panels">' . $panel . '</div>');
    }

    /**
     * The Checkout appearance panel: the live preview on top, one tile per coin in two groups (accepted
     * by the Store or not), one note for the selection, the collapsed text settings (title, coin names)
     * and the save and sync actions; or what to finish first while the Store accepts no coin. Every
     * control is a real form field, so saving works without the script; views/js/admin-appearance.js
     * keeps the preview, the note and the summary live.
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     */
    private function appearance(int $shopId, array $assets, bool $ready): string
    {
        $coins = $this->module->getPathUri() . 'views/img/coins/';
        $html = '<section class="tlypay-ps-panel tlypay-ps-appearance" id="tlypay-ps-checkout-appearance">'
            . '<h2 class="tlypay-ps-panel__title">' . $this->t('Checkout appearance') . '</h2>'
            . '<p class="tlypay-ps-appearance__desc">' . $this->t('Choose the coin icons customers see next to TLY Pay at checkout.') . '</p>';
        if (AssetIcons::accepted($assets) === []) {
            $html .= '<div class="tlypay-ps-appearance__empty"><span class="tlypay-ps-appearance__empty-icons" aria-hidden="true">';
            foreach (array_slice(AssetIcons::options([]), 0, 5) as $option) {
                $html .= '<img src="' . $this->esc($coins . $option['file']) . '" alt="" width="24" height="24">';
            }
            return $html . '</span><span>' . ($ready ? $this->t('Finish the wallet setup in TLY Pay to choose checkout icons.')
                : $this->t('Connect TLY Pay to choose checkout icons.')) . '</span></div></section>';
        }
        $shown = $this->module->checkoutPresentation($shopId, $assets);
        $chosen = array_column($shown['icons'], 'mark');
        $options = AssetIcons::options($assets, $chosen);
        $text = $this->appearanceText();
        $groups = [
            'accepted' => $this->t('Accepted by your TLY Pay store'),
            'other' => $this->t('Not enabled in your store yet'),
        ];
        $action = $this->esc($this->settingsUrl());
        $html .= '<form id="tlypay-ps-appearance-form" class="tlypay-ps-appearance__body" method="post" action="' . $action . '">'
            . $this->tokenField() . '<input type="hidden" name="submitTlypayCheckoutIcons" value="1">'
            . $this->previewStage($shown, $coins)
            . '<div class="tlypay-ps-appearance__controls"><fieldset class="tlypay-ps-appearance__picker"><legend class="screen-reader-text">'
            . $this->t('Checkout icons') . '</legend>';
        foreach ($groups as $name => $title) {
            $tiles = '';
            // The position in $options is the order checkout shows the icons in.
            foreach ($options as $order => $option) {
                if ($option['accepted'] !== ($name === 'accepted')) {
                    continue;
                }
                $src = $this->esc($coins . $option['file']);
                $tiles .= '<label class="tlypay-ps-coin"' . ($option['mark'] === 'usdt' ? ' title="' . $this->t('USDT (also USDT0)') . '"' : '') . '>'
                    . '<input type="checkbox" class="tlypay-ps-coin__input" name="checkout_icons[]" value="' . $this->esc($option['mark'])
                    . '" data-label="' . $this->esc($option['label']) . '" data-src="' . $src . '" data-order="' . $order
                    . '" data-accepted="' . ($option['accepted'] ? '1' : '0') . '"' . (in_array($option['mark'], $chosen, true) ? ' checked' : '') . '>'
                    . '<span class="tlypay-ps-coin__tile"><span class="tlypay-ps-coin__check" aria-hidden="true">'
                    . '<svg viewBox="0 0 12 12" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M2.6 6.3 5 8.6l4.5-5"/></svg></span>'
                    . '<img class="tlypay-ps-coin__icon" src="' . $src . '" alt="" width="26" height="26">'
                    . '<span class="tlypay-ps-coin__name">' . $this->esc($option['label']) . '</span></span></label>';
            }
            // A Store that accepts every listed coin has no second group.
            if ($tiles !== '') {
                $html .= '<div class="tlypay-ps-appearance__group" role="group" aria-labelledby="tlypay-ps-appearance-group-' . $name . '">'
                    . '<p class="tlypay-ps-appearance__group-title" id="tlypay-ps-appearance-group-' . $name . '"><span class="tlypay-ps-appearance__dot'
                    . ($name === 'accepted' ? '' : ' tlypay-ps-appearance__dot--off') . '" aria-hidden="true"></span>' . $title . '</p>'
                    . '<div class="tlypay-ps-appearance__coins">' . $tiles . '</div></div>';
            }
        }
        // Chosen coins the Store does not accept, named by the note.
        $unaccepted = array_column(array_filter($shown['icons'], static fn(array $icon): bool => !$icon['accepted']), 'label');
        $note = explode('%coins%', count($unaccepted) === 1 ? $text['noteOne'] : $text['noteMany'], 2) + [1 => ''];
        $release = $this->release();
        $html .= '</fieldset><div class="tlypay-ps-appearance__notes" aria-live="polite">'
            . '<p class="tlypay-ps-appearance__note tlypay-ps-appearance__note--warn" id="tlypay-ps-appearance-warn"' . ($unaccepted === [] ? ' hidden' : '') . '>'
            . '<svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><path d="M8 1.2 15 14H1L8 1.2Zm-.8 4.6v4h1.6v-4H7.2Zm0 5.4v1.6h1.6v-1.6H7.2Z"/></svg>'
            . '<span><span id="tlypay-ps-appearance-warn-text">' . ($unaccepted === [] ? '' : $this->plain($note[0]) . '<b>'
                . $this->plain(CheckoutAppearance::join($unaccepted, $text)) . '</b>' . $this->plain($note[1])) . '</span>'
            . ($release === null ? '' : ' <a class="tlypay-ps-appearance__enable" href="' . $this->esc($release->consoleOrigin)
                . '" target="_blank" rel="noopener noreferrer">' . $this->t('Enable in TLY Pay') . '</a>') . '</span></p>'
            . '<p class="tlypay-ps-appearance__note tlypay-ps-appearance__note--quiet" id="tlypay-ps-appearance-none"' . ($chosen === [] ? '' : ' hidden') . '>'
            . '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="8" cy="8" r="6.2"/><path d="M8 7.2v4M8 4.8v.6"/></svg>'
            . '<span>' . $this->t('No icons selected. Checkout shows the title without coin icons.') . '</span></p></div>';
        $html .= '<details class="tlypay-ps-appearance__text"><summary>'
            . '<svg class="tlypay-ps-appearance__chevron" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 3.5 4.5 4.5L6 12.5"/></svg>'
            . '<span class="tlypay-ps-appearance__text-label">' . $this->t('Customize text') . '</span>'
            . '<span class="tlypay-ps-appearance__values"><span id="tlypay-ps-appearance-values-title">' . $this->plain($shown['title']) . '</span>'
            . '<span class="tlypay-ps-appearance__values-names" id="tlypay-ps-appearance-values-names">'
            . $this->plain($shown['names'] ? $text['namesShown'] : $text['namesHidden']) . '</span></span></summary>'
            . '<div class="tlypay-ps-appearance__text-body"><div class="tlypay-ps-appearance__field">'
            . '<label for="tlypay-ps-appearance-title">' . $this->t('Title') . '</label><div class="tlypay-ps-appearance__field-row">'
            . '<input type="text" id="tlypay-ps-appearance-title" class="tlypay-ps-appearance__input" name="checkout_title" value="' . $this->plain($shown['title'])
            . '" maxlength="' . CheckoutAppearance::TITLE_MAX_LENGTH . '" placeholder="' . $this->plain($text['title']) . '" autocomplete="off">'
            . '<span class="tlypay-ps-appearance__meta" id="tlypay-ps-appearance-title-count" aria-hidden="true"></span>'
            . '<button type="button" class="btn btn-link tlypay-ps-appearance__reset" id="tlypay-ps-appearance-title-reset" hidden>' . $this->t('Use default') . '</button>'
            . '</div></div><label class="tlypay-ps-appearance__switch">'
            . '<input type="checkbox" class="tlypay-ps-appearance__switch-input" id="tlypay-ps-appearance-names" name="checkout_coin_names" value="1" role="switch"'
            . ' aria-describedby="tlypay-ps-appearance-names-example"' . ($shown['names'] ? ' checked' : '') . '>'
            . '<span class="tlypay-ps-appearance__switch-track" aria-hidden="true"></span><span>' . $this->t('Show coin names under the title')
            . '<small id="tlypay-ps-appearance-names-example">' . $this->plain(strtr($text['adds'], ['%text%' => $shown['coinNames']])) . '</small></span></label></div></details>';
        $html .= '<div class="tlypay-ps-appearance__actions"><span class="tlypay-ps-appearance__save">'
            . '<button type="submit" class="btn btn-primary" id="tlypay-ps-appearance-save">' . $this->t('Save changes') . '</button>'
            . '<span class="tlypay-ps-appearance__status" id="tlypay-ps-appearance-status" role="status"></span></span>'
            . '<button type="submit" class="tlypay-ps-appearance__sync" id="tlypay-ps-appearance-sync" form="tlypay-ps-appearance-sync-form" title="'
            . $this->t('Select exactly the coins your TLY Pay store accepts now') . '">'
            . '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13.5 8a5.5 5.5 0 1 1-1.6-3.9"/><path d="M13.5 2.5v3h-3"/></svg>'
            . '<span class="tlypay-ps-appearance__sync-label">' . $this->t('Sync with TLY Pay store') . '</span></button></div></div></form>';
        // Its own form, submitted by the Sync button of the actions row; forms cannot nest.
        return $html . '<form id="tlypay-ps-appearance-sync-form" method="post" action="' . $action . '">' . $this->tokenField()
            . '<input type="hidden" name="submitTlypayCheckoutIconsSync" value="1"></form></section>';
    }

    /**
     * The preview stage: views/js/admin-appearance.js loads the shop's own checkout styling from the
     * `preview` front controller into the frame as the controls change; until then, and whenever that
     * fails, the plain title, icons and coin names below stay visible instead of an empty frame.
     * @param array{title: string, icons: list<array{mark: string, label: string, file: string, accepted: bool}>, names: bool, coinNames: string} $shown
     */
    private function previewStage(array $shown, string $coins): string
    {
        $icons = '';
        foreach ($shown['icons'] as $icon) {
            $icons .= '<img src="' . $this->esc($coins . $icon['file']) . '" alt="' . $this->esc($icon['label']) . '" width="24" height="24">';
        }
        return '<div class="tlypay-ps-appearance__stage"><span class="tlypay-ps-appearance__stage-label">' . $this->t('Preview') . '</span>'
            . '<span class="tlypay-ps-appearance__stage-hint">' . $this->t('Your site\'s theme') . '</span><div class="tlypay-ps-appearance__stage-inner">'
            . '<iframe id="tlypay-ps-preview-frame" class="tlypay-ps-preview__frame" title="' . $this->t('Checkout preview')
            . '" sandbox="allow-same-origin" scrolling="no" hidden></iframe>'
            . '<div id="tlypay-ps-preview-fallback" class="tlypay-ps-preview__fallback"><span class="tlypay-ps-preview__row">'
            . '<span class="tlypay-ps-preview__title">' . $this->plain($shown['title']) . '</span>'
            . '<span class="tlypay-ps-preview__icons">' . $icons . '</span></span>'
            . '<span class="tlypay-ps-preview__names"' . ($shown['names'] ? '' : ' hidden') . '>' . $this->plain($shown['coinNames']) . '</span></div></div></div>';
    }

    /**
     * Copy of the appearance panel that the script also needs, so the server-rendered note, summary
     * and coin names and their live updates use the same strings and list patterns. Not escaped: the
     * script sets it as text.
     * @return array<string, string>
     */
    public function appearanceText(): array
    {
        $shop = $this->module->checkoutText();
        return [
            'title' => $shop['title'],
            'coinNames' => $shop['coinNames'],
            'listBetween' => $shop['listBetween'],
            'listLast' => $shop['listLast'],
            'unsaved' => $this->raw($this->module->getTranslator()->trans('Unsaved changes', [], 'Modules.Tlypay.Admin')),
            'syncing' => $this->raw($this->module->getTranslator()->trans('Syncing...', [], 'Modules.Tlypay.Admin')),
            'noteOne' => $this->raw($this->module->getTranslator()->trans('%coins% isn\'t enabled in your TLY Pay store yet. Customers will see the icon but can\'t pay with it.', [], 'Modules.Tlypay.Admin')),
            'noteMany' => $this->raw($this->module->getTranslator()->trans('%coins% aren\'t enabled in your TLY Pay store yet. Customers will see the icons but can\'t pay with them.', [], 'Modules.Tlypay.Admin')),
            'adds' => $this->raw($this->module->getTranslator()->trans('Adds "%text%"', [], 'Modules.Tlypay.Admin')),
            'namesShown' => $this->raw($this->module->getTranslator()->trans('coin names shown', [], 'Modules.Tlypay.Admin')),
            'namesHidden' => $this->raw($this->module->getTranslator()->trans('coin names hidden', [], 'Modules.Tlypay.Admin')),
        ];
    }

    /**
     * Public configuration of the appearance script: its copy and the preview URL of the shop, signed
     * for the current employee. Without the installation secret no URL is signed and the panel keeps its
     * plain fallback.
     * @return array{previewUrl: string, text: array<string, string>}
     */
    public function appearanceScriptConfig(int $shopId, int $nowSecs): array
    {
        try {
            $token = CheckoutPreview::token($shopId, (int) (\Context::getContext()->employee->id ?? 0), $nowSecs);
        } catch (RuntimeException) {
            return ['previewUrl' => '', 'text' => $this->appearanceText()];
        }
        // The shop's default language, which every storefront serves; the back office language may not be active there.
        $languageId = (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $shopId);
        return ['previewUrl' => \Context::getContext()->link->getModuleLink('tlypay', 'preview', ['tly_token' => $token], true,
            $languageId > 0 ? $languageId : null, $shopId), 'text' => $this->appearanceText()];
    }

    /**
     * The collapsed Advanced panel: the TLY Pay site of this installation and, while a connection is
     * saved, the disconnect section.
     */
    private function advanced(bool $configured): string
    {
        $mode = SiteMode::get();
        $sites = [
            SiteMode::STANDARD => ['label' => $this->t('Standard'), 'description' => $this->t('The default TLY Pay site.')],
            SiteMode::TEST => ['label' => $this->t('Test'), 'description' => $this->t('The shared test site.')],
        ];
        $html = '<details class="tlypay-ps-panel tlypay-ps-advanced" id="tlypay-ps-advanced"><summary class="tlypay-ps-advanced__summary">'
            . '<span class="tlypay-ps-panel__title">' . $this->t('Advanced') . '</span><span class="tlypay-ps-advanced__chevron" aria-hidden="true"></span></summary>'
            . '<p class="tlypay-ps-advanced__note">' . $this->t('Do not change this unless you maintain the site.') . '</p>'
            . '<form method="post" action="' . $this->esc($this->settingsUrl()) . '">' . $this->tokenField()
            . '<input type="hidden" name="submitTlypaySite" value="1"><fieldset class="tlypay-ps-choice tlypay-ps-choice--sites"><legend class="screen-reader-text">' . $this->t('Site') . '</legend>';
        foreach ($sites as $value => $option) {
            $html .= '<label class="tlypay-ps-choice__option"><input type="radio" class="tlypay-ps-choice__input" name="site_mode" value="' . $value . '"'
                . ($mode === $value ? ' checked' : '') . '><span class="tlypay-ps-choice__card"><span class="tlypay-ps-choice__title">' . $option['label']
                . '</span><span class="tlypay-ps-choice__text">' . $option['description'] . '</span><span class="tlypay-ps-choice__check" aria-hidden="true"></span></span></label>';
        }
        $html .= '</fieldset><p><button type="submit" class="btn btn-default">' . $this->t('Save') . '</button></p></form>';
        if ($configured) {
            $html .= '<div class="tlypay-ps-advanced__disconnect" id="tlypay-ps-disconnect"><h2 class="tlypay-ps-panel__title">' . $this->t('Disconnect TLY Pay') . '</h2>'
                . '<p>' . $this->t('Removes the saved credentials and the account binding from this shop so you can connect a different TLY Pay account. Existing orders are kept, but payments of the previous connection stop updating until the same account is connected again.') . '</p>'
                . '<form method="post" action="' . $this->esc($this->settingsUrl()) . '">' . $this->tokenField()
                . '<input type="hidden" name="submitTlypayDisconnect" value="1"><p><label><input type="checkbox" name="tlypay_disconnect_confirm" value="1" required> '
                . $this->t('I understand that new payments stop until this store is connected again.') . '</label></p>'
                . '<p><button type="submit" class="btn btn-link button-link-delete">' . $this->t('Disconnect') . '</button></p></form></div>';
        }
        return $html . '</details>';
    }

    /** @return array<string, array{label: string, description: string}> Escaped checkout mode copy in display order. */
    public function checkoutModes(): array
    {
        return [
            CheckoutMode::EMBEDDED => ['label' => $this->t('Embedded checkout'),
                'description' => $this->t('The payment window opens on your checkout page; customers stay on your site.')],
            CheckoutMode::HOSTED => ['label' => $this->t('Hosted checkout page'),
                'description' => $this->t('Customers are sent to the TLY Pay payment page and return to your site after paying.')],
        ];
    }

    /** The Dashboard onboarding banner shown until the shop is connected; '' when it is. */
    public function banner(int $shopId): string
    {
        if (!$this->canConnect()) {
            return $this->feedback('https_required');
        }
        $status = $this->status($shopId);
        if ($status['ready']) {
            if (!$status['wallet']) {
                return '';
            }
            return $this->notice('info', $this->walletSetupText() . ' ' . $this->consoleLink());
        }
        if ($status['configured']) {
            return $this->notice('warning', $this->t('TLY Pay is currently unavailable at checkout. Open TLY Pay settings to see why.')
                . ' <a class="btn btn-default btn-sm" href="' . $this->esc($this->settingsUrl()) . '">' . $this->t('Open TLY Pay settings') . '</a>');
        }
        return '<div class="tlypay-ps-setup-banner tlypay-ps-admin">'
            . '<div class="tlypay-ps-setup-banner__mark"><img src="' . $this->esc($this->module->getPathUri() . 'views/img/tly-pay-mark.svg') . '" alt="" width="52" height="25"></div>'
            . '<div class="tlypay-ps-setup-banner__body"><h2 class="tlypay-ps-setup-banner__title">' . $this->t('Start accepting crypto payments with TLY Pay.') . '</h2>'
            . '<p class="tlypay-ps-setup-banner__text">' . $this->t('Connect your TLY Pay account to finish setting up this shop. Your payment credentials and Webhook are configured automatically after you authorize the connection.') . '</p>'
            . '<div role="status" aria-live="polite"><p id="tlypay-ps-connect-status" class="tlypay-ps-setup-banner__text" hidden>' . $this->t('Finish the connection in the TLY Pay window.')
            . ' <a href="' . $this->esc($this->settingsUrl()) . '">' . $this->t('Refresh status') . '</a></p></div>'
            . '<form id="tlypay-ps-connect-form" class="tlypay-ps-setup-banner__actions" method="post" action="' . $this->esc($this->settingsUrl()) . '">' . $this->tokenField()
            . '<input type="hidden" name="submitTlypayConnect" value="1"><button type="submit" class="btn btn-primary">' . $this->t('Connect TLY Pay') . '</button>'
            . '<a href="' . $this->esc($this->settingsUrl()) . '#tlypay-ps-setup-guide">' . $this->t('Setup guide') . '</a></form></div></div>';
    }

    /** @return array<string, mixed> Public configuration of the popup connection script. */
    public function connectScriptConfig(): array
    {
        return [
            'connectUrl' => $this->settingsUrl(['action' => 'connect', 'popup' => '1',
                'tly_shop' => (int) \Shop::getContextShopID()]),
            'settingsUrl' => $this->settingsUrl(),
            'windowName' => ConnectFlow::WINDOW_NAME,
            'features' => self::WINDOW_FEATURES,
            'channel' => ConnectFlow::CHANNEL,
            'storageKey' => ConnectFlow::STORAGE_KEY,
            'resultType' => ConnectFlow::RESULT_TYPE,
        ];
    }

    /**
     * Self-contained result page for the popup: relays the result to the Settings tab on this same
     * origin, then tries to close. Nothing depends on window.opener, which the app severs. With
     * `$fallback` (the window is unknown) a window still open after closing, a normal tab, goes on to
     * the Settings tab with the result.
     */
    public function popupResult(string $result, string $retry, bool $fallback = false): string
    {
        $settings = $this->settingsUrl(['tly_result' => $result, 'tly_retry' => $retry]);
        $statusText = $result === 'saved' ? $this->t('Your store is connected to TLY Pay.')
            : $this->t('The connection did not complete. Return to PrestaShop to see the details and try again.');
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $this->t('TLY Pay connection') . '</title></head><body>'
            . '<p>' . $statusText . '</p><p><a href="' . $this->esc($settings) . '">'
            . $this->t('Return to PrestaShop') . '</a></p><p>' . $this->t('You can close this window.') . '</p>'
            . self::relayScript($result, $retry, $fallback ? $settings : '') . '</body></html>';
    }

    /**
     * The script of a relay page: hands the result to the back office tab through BroadcastChannel and
     * localStorage, then tries to close the window; with a fallback URL a window still open 400 ms
     * later (a normal tab) replaces itself with it. The public callback passes no URL.
     */
    public static function relayScript(string $result, string $retry, string $fallbackUrl = ''): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $payload = json_encode(['type' => ConnectFlow::RESULT_TYPE, 'result' => $result, 'retry' => $retry], $flags);
        return '<script>(function(){var payload=' . $payload . ';'
            . 'var q=new URLSearchParams(window.location.search);'
            . 'payload.attempt=(q.get("tly_state")||q.get("state")||q.get("tly_attempt")||"").slice(0,16);'
            . 'try{new BroadcastChannel(' . json_encode(ConnectFlow::CHANNEL) . ').postMessage(payload);}catch(e){}'
            . 'try{localStorage.setItem(' . json_encode(ConnectFlow::STORAGE_KEY) . ',JSON.stringify({type:payload.type,result:payload.result,retry:payload.retry,attempt:payload.attempt,at:Date.now()}));}catch(e){}'
            . 'try{window.close();}catch(e){}'
            . ($fallbackUrl === '' ? '' : 'setTimeout(function(){window.location.replace('
                . json_encode($fallbackUrl, $flags | JSON_UNESCAPED_SLASHES) . ');},400);')
            . '})();</script>';
    }

    /** Non-sensitive feedback for one stable result code; '' without one. */
    public function feedback(string $code): string
    {
        if ($code === '') {
            return '';
        }
        $currency = $this->t('Use the same currency in PrestaShop and your TLY Pay store, then reconnect.');
        $invalid = $this->t('TLY Pay returned an invalid response. The previous configuration was kept.');
        $release = $this->release();
        $messages = [
            'platform_store_inactive' => $this->t('Activate your store in TLY Pay, then reconnect.'),
            'platform_currency_mismatch' => $currency,
            'platform_webhook_mismatch' => $this->t('In TLY Pay, open Integrations > Webhooks and enable the payment notification endpoint for this website. Then reconnect TLY Pay.'),
            'connection_unavailable' => $this->t('Connection is unavailable. Install the current TLY Pay module release.'),
            'connection_expired' => $this->t('This connection request expired. Click Connect TLY Pay to start again.'),
            'connection_cancelled' => $this->t('The connection was cancelled. Your existing configuration was kept.'),
            'saved' => $this->t('TLY Pay was connected and validated.'),
            'disconnected' => $this->t('TLY Pay was disconnected. Connect an account to accept payments again.'),
            'checkout_mode_saved' => $this->t('Checkout mode saved.'),
            'checkout_mode_invalid' => $this->t('Choose a valid checkout mode.'),
            'checkout_icons_saved' => $this->t('Checkout appearance saved.'),
            'checkout_icons_invalid' => $this->t('Choose valid checkout icons.'),
            'checkout_icons_synced' => $this->t('Checkout icons now match the coins your TLY Pay store accepts.'),
            'connection_required' => $this->t('Connect TLY Pay to choose checkout icons.'),
            'site_saved' => $this->t('Site saved. Reconnect.'),
            'site_invalid' => $this->t('Choose Standard or Test.'),
            'reconcile_done' => $this->t('Reconciliation done. The order reflects the latest payment status.'),
            'reconcile_unavailable' => $this->t('This order has no TLY Pay payment to reconcile yet.'),
            'reconcile_failed' => $this->t('Reconciliation failed. Try again in a few minutes.'),
            'disconnect_unconfirmed' => $this->t('Confirm that you understand the consequences before disconnecting.'),
            'unauthorized' => $this->t('Payment credentials were rejected. Reconnect TLY Pay to authorize this store again.'),
            'forbidden' => $this->t('Payment permissions are missing. Reconnect TLY Pay and approve the requested permissions.'),
            'store_inactive' => $this->t('Your store is inactive in TLY Pay. Activate it in your account, then reload this page.'),
            'fiat_required' => $currency,
            'currency_mismatch' => $currency,
            'store_identity_mismatch' => $this->t('This authorization belongs to a different TLY Pay store than the one connected to this shop. Disconnect TLY Pay before connecting a different store. The previous configuration was kept.'),
            'webhook_endpoint_inactive' => $this->t('Payment notifications are disabled. The next connection check will verify the repair.'),
            'invalid_webhook_binding' => $this->t('The signing key for payment notifications could not be verified. Reconnect TLY Pay.'),
            'webhook_secret_invalid' => $this->t('The signing key for payment notifications could not be verified. Reconnect TLY Pay.'),
            'webhook_endpoint_id_required' => $this->t('The payment notification connection is incomplete. Authorize the connection again.'),
            'webhook_endpoint_mismatch' => $this->t('The payment notification endpoint for this website was not found in TLY Pay. Reconnect TLY Pay to restore it.'),
            'https_required' => $this->t('TLY Pay must reach your website over public HTTPS to send payment notifications, so local or IP addresses cannot be connected. Set the shop URL to a public https:// address with SSL enabled, then connect again.'),
            'webhook_route_invalid' => $this->t('Enable friendly URLs so the dedicated TLY Pay notification address is available without a query string.'),
            'invalid_store_context' => $invalid,
            'invalid_webhook_response' => $invalid,
            'invalid_response' => $invalid,
            'unavailable' => $this->t('TLY Pay is temporarily unavailable. Your credentials are saved. Reload this page to check again.'),
            'upstream_unavailable' => $this->t('Your PrestaShop server could not reach TLY Pay at %host%. Check that the hosting firewall allows outbound HTTPS and that the server certificates are current, then try again. The previous configuration was kept.',
                ['%host%' => $release === null ? '' : (string) parse_url($release->apiOrigin, PHP_URL_HOST)]),
            'persistence_failed' => $this->t('PrestaShop could not save the configuration. Try again; the previous configuration was kept.'),
        ];
        $message = $messages[$code] ?? $this->t('TLY Pay could not validate the connection. Reload this page to check again. If the problem continues, reconnect TLY Pay.');
        return $this->notice(in_array($code, ['saved', 'disconnected', 'checkout_mode_saved', 'checkout_icons_saved', 'checkout_icons_synced', 'site_saved', 'reconcile_done'], true) ? 'success' : 'error', $message);
    }

    public function walletSetupText(): string
    {
        return $this->t('Your store is connected. Finish the wallet setup in TLY Pay to start accepting payments; TLY Pay stays hidden at checkout until then.');
    }

    public function unverifiedText(): string
    {
        return $this->t('TLY Pay could not be verified just now; checkout stays available and the next check runs automatically.');
    }

    public function notice(string $kind, string $escapedHtml): string
    {
        return '<div class="notice notice-' . $kind . '"><p>' . $escapedHtml . '</p></div>';
    }

    public function tokenField(): string
    {
        return '<input type="hidden" name="token" value="' . $this->esc(\Tools::getAdminTokenLite(self::SETTINGS_CONTROLLER)) . '">';
    }

    /** Translated and escaped once; Module::trans() may apply legacy entities, decoded first. @param array<string, string|int> $params */
    public function t(string $id, array $params = []): string
    {
        return $this->esc($this->module->getTranslator()->trans($id, $params, 'Modules.Tlypay.Admin'));
    }

    public function esc(string $value): string
    {
        return htmlspecialchars(htmlspecialchars_decode($value, ENT_QUOTES), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Escapes text that is not a translation (the merchant's title, composed sentences) exactly as it is. */
    private function plain(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A translated text without the legacy entities Module::trans() may apply, for output that is not HTML. */
    private function raw(string $translated): string
    {
        return htmlspecialchars_decode($translated, ENT_QUOTES);
    }

    private function consoleLink(): string
    {
        $release = $this->release();
        return $release === null ? '' : '<a href="' . $this->esc($release->consoleOrigin) . '" target="_blank" rel="noopener noreferrer">' . $this->t('Open TLY Pay') . '</a>';
    }

    private function release(): ?ReleaseConfig
    {
        try {
            return ReleaseConfig::current();
        } catch (RuntimeException) {
            return null;
        }
    }

    /** True when the installation secret or the packaged release configuration is unavailable. */
    public function incomplete(): bool
    {
        try {
            SecretBox::fromEnvironment();
            ReleaseConfig::current();
        } catch (RuntimeException) {
            return true;
        }
        return false;
    }
}
