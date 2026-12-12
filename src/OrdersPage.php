<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use RuntimeException;
use Throwable;

/**
 * The Orders tab: the shop's Payments newest first with the PrestaShop order reference beside the
 * cart identity, status filters and pagination from the local tables only; one Payment's detail
 * with the live status from TLY Pay, the notification history and a Reconcile action.
 */
final class OrdersPage
{
    public const PER_PAGE = 20;

    public function __construct(private readonly \Tlypay $module, private readonly AdminPages $pages)
    {
    }

    /** @return array<string, array{0: string, 1: list<string>}> Filters and the buckets each includes. */
    private function filters(): array
    {
        return [
            'all' => [$this->pages->t('All'), []],
            'open' => [$this->pages->t('Open'), ['open']],
            'paid' => [$this->pages->t('Paid'), ['paid']],
            'attention' => [$this->pages->t('Needs attention'), ['partially_paid', 'overpaid', 'review_required']],
            'closed' => [$this->pages->t('Closed'), ['expired', 'cancelled']],
            'creating' => [$this->pages->t('Creating'), ['creating']],
        ];
    }

    public function list(int $shopId, string $filter, int $page, string $result): string
    {
        $pages = $this->pages;
        $filters = $this->filters();
        $filter = array_key_exists($filter, $filters) ? $filter : 'all';
        $buckets = $filters[$filter][1];
        $intents = $this->module->intents();
        try {
            $counts = $intents->countByBucket($shopId);
            $total = self::filterTotal($counts, $buckets);
            $last = max(1, (int) ceil($total / self::PER_PAGE));
            $page = min(max(1, $page), $last);
            $rows = $intents->page($shopId, $buckets, $page, self::PER_PAGE);
        } catch (Throwable) {
            return $pages->shell('orders', $pages->status($shopId), $pages->feedback($result)
                . $pages->notice('error', $pages->t('The TLY Pay order records could not be read. Reload this page to try again.')));
        }
        $status = $pages->status($shopId);
        $body = $pages->feedback($result);
        if (array_sum($counts) === 0) {
            $body .= '<section class="tlypay-ps-panel tlypay-ps-empty" id="tlypay-ps-orders-empty"><h2 class="tlypay-ps-panel__title">'
                . $pages->t('No TLY Pay orders yet') . '</h2><p>'
                . $pages->t('Orders appear here as soon as a customer chooses TLY Pay at checkout, with the status and amount of the linked Payment.') . '</p>'
                // The empty state only explains: until a connection is saved the header holds the page's
                // one Connect TLY Pay.
                . '</section>';
            return $pages->shell('orders', $status, $body);
        }
        $body .= '<ul class="subsubsub tlypay-ps-orders__filters">';
        foreach ($filters as $key => [$label, $filterBuckets]) {
            $url = $key === 'all' ? $pages->ordersUrl() : $pages->ordersUrl(['status' => $key]);
            $body .= '<li><a href="' . $pages->esc($url) . '"' . ($key === $filter ? ' class="current" aria-current="page"' : '') . '>'
                . $label . ' <span class="count">(' . self::filterTotal($counts, $filterBuckets) . ')</span></a>'
                . (array_key_last($filters) === $key ? '' : ' |') . '</li>';
        }
        $body .= '</ul><div class="tlypay-ps-orders-scroll"><table class="widefat striped tlypay-ps-orders"><thead><tr>'
            . '<th scope="col">' . $pages->t('Order') . '</th><th scope="col">' . $pages->t('Status') . '</th>'
            . '<th scope="col">' . $pages->t('Amount') . '</th><th scope="col">' . $pages->t('Checkout') . '</th>'
            . '<th scope="col">' . $pages->t('Payment ID') . '</th><th scope="col">' . $pages->t('Updated') . '</th>'
            . '<th scope="col"><span class="screen-reader-text">' . $pages->t('Actions') . '</span></th></tr></thead><tbody>';
        if ($rows === []) {
            $body .= '<tr><td colspan="7">' . $pages->t('No orders match this filter.') . '</td></tr>';
        }
        foreach ($rows as $row) {
            $body .= $this->row($row, $status['connection']);
        }
        $body .= '</tbody></table></div>';
        if ($last > 1) {
            $body .= '<div class="tablenav bottom"><div class="tablenav-pages">';
            for ($number = 1; $number <= $last; $number++) {
                $params = $filter === 'all' ? [] : ['status' => $filter];
                $body .= $number === $page ? '<span aria-current="page">' . $number . '</span>'
                    : '<a href="' . $pages->esc($pages->ordersUrl($params + ['page' => $number])) . '">' . $number . '</a>';
            }
            $body .= '</div></div>';
        }
        return $pages->shell('orders', $status, $body);
    }

    /** @param array<string, mixed> $row @param array<string, mixed>|null $connection */
    private function row(array $row, ?array $connection): string
    {
        $pages = $this->pages;
        $paymentId = (string) ($row['payment_id'] ?? '');
        $console = $this->consoleUrl($paymentId);
        $orderCell = '<strong>' . $pages->esc(self::orderLabel($row)) . '</strong>';
        if ($row['id_order'] !== null) {
            $orderCell = '<a href="' . $pages->esc($this->orderUrl((int) $row['id_order']))
                . '">' . $orderCell . '</a>';
        }
        $orderCell .= ' <span class="tlypay-ps-facts__meta">' . $pages->esc((string) $row['order_ref']) . '</span>';
        [$key, $label] = $this->badgeOf($row);
        return '<tr><td class="tlypay-ps-orders__order">' . $orderCell . '</td><td>' . $pages->badge($key, $label) . '</td>'
            . '<td>' . $pages->esc(self::amount($row, $connection)) . '</td><td>' . $this->checkoutLabel($row) . '</td>'
            . '<td class="tlypay-ps-orders__payment">' . ($paymentId === '' ? '&mdash;'
                : ($console === '' ? '<code>' . $pages->esc($paymentId) . '</code>'
                    : '<a href="' . $pages->esc($console) . '" target="_blank" rel="noopener noreferrer"><code>' . $pages->esc($paymentId) . '</code></a>'))
            . '</td><td>' . $pages->esc((string) ($row['updated_at'] ?? $row['created_at'])) . '</td>'
            . '<td class="tlypay-ps-orders__actions"><a class="btn btn-default btn-sm" href="'
            . $pages->esc($pages->ordersUrl(['id_cart' => $row['cart_id']])) . '">' . $pages->t('Details') . '</a></td></tr>';
    }

    public function detail(int $shopId, int $cartId, string $result): string
    {
        $pages = $this->pages;
        $status = $pages->status($shopId);
        $body = $pages->feedback($result) . '<p class="tlypay-ps-back"><a href="' . $pages->esc($pages->ordersUrl()) . '">&larr; '
            . $pages->t('All TLY Pay orders') . '</a></p>';
        try {
            $row = $this->module->intents()->get($shopId, $cartId);
        } catch (Throwable) {
            return $pages->shell('orders', $status, $body . $pages->notice('error', $pages->t('The TLY Pay order records could not be read. Reload this page to try again.')));
        }
        if ($row === null) {
            return $pages->shell('orders', $status, $body . $pages->notice('warning', $pages->t('No TLY Pay payment is linked to this cart.')));
        }
        $orders = [];
        try {
            $orders = $this->module->hostOrders()->find($cartId);
        } catch (Throwable) {
            // The PrestaShop order list is optional on this page.
        }
        $row['id_order'] = $orders[0]['id'] ?? null;
        $row['order_reference'] = $orders[0]['reference'] ?? null;
        $paymentId = (string) ($row['payment_id'] ?? '');
        $live = null;
        $liveState = '';
        $history = null;
        if ($paymentId !== '') {
            if ($status['connection'] === null || $status['connection']['store_id'] !== $row['store_id']
                || $status['connection']['last_err'] === 'store_identity_mismatch') {
                $liveState = 'disconnected';
            } else {
                try {
                    $live = $this->module->apiClient($status['connection'])->getPayment($paymentId);
                } catch (Throwable) {
                    $liveState = 'unavailable';
                }
            }
            try {
                $history = $this->module->events()->history($shopId, $paymentId);
            } catch (Throwable) {
                $history = null;
            }
        }
        $stale = $live !== null && ((int) $row['status_version'] < (int) $live['status_version']
            || ($row['status_version'] === (int) $live['status_version'] && $row['status'] === 'open' && $live['status'] === 'expired'));
        $console = $this->consoleUrl($paymentId);
        if ($row['last_err'] === 'manual_review') {
            $body .= $pages->notice('warning', $pages->t('Check the payment, order total and currency before fulfilling this order. The order was left unchanged.'));
        }
        $body .= '<div class="tlypay-ps-detail"><section class="tlypay-ps-panel" id="tlypay-ps-order"><h2 class="tlypay-ps-panel__title">'
            . $pages->t('Order %order%', ['%order%' => self::orderLabel($row)]) . '</h2><dl class="tlypay-ps-facts">'
            . '<dt>' . $pages->t('Cart reference') . '</dt><dd><code>' . $pages->esc((string) $row['order_ref']) . '</code></dd>';
        foreach ($orders as $order) {
            $body .= '<dt>' . $pages->t('PrestaShop order') . '</dt><dd><a href="' . $pages->esc($this->orderUrl($order['id']))
                . '">' . $pages->esc($order['reference']) . '</a>' . ($order['paid'] ? ' <span class="tlypay-ps-facts__meta">' . $pages->t('paid') . '</span>' : '') . '</dd>';
        }
        if ($orders === []) {
            $body .= '<dt>' . $pages->t('PrestaShop order') . '</dt><dd>' . $pages->t('Created when TLY Pay confirms a payment.') . '</dd>';
        }
        $body .= '<dt>' . $pages->t('Checkout') . '</dt><dd>' . $this->checkoutLabel($row) . '</dd>';
        if ($row['checkout_origin'] !== '') {
            $body .= '<dt>' . $pages->t('Checkout origin') . '</dt><dd><code>' . $pages->esc((string) $row['checkout_origin']) . '</code></dd>';
        }
        $body .= '<dt>' . $pages->t('Payment created') . '</dt><dd>' . $pages->esc((string) $row['created_at']) . '</dd></dl></section>';
        $body .= '<section class="tlypay-ps-panel" id="tlypay-ps-payment"><h2 class="tlypay-ps-panel__title">' . $pages->t('TLY Pay payment') . '</h2>';
        [$key, $label] = $this->badgeOf($row);
        if ($paymentId === '') {
            $body .= $pages->badge($key, $label) . '<p>' . ($row['state'] === 'failed'
                ? $pages->t('TLY Pay rejected the payment request (%code%). The customer can place the order again to retry.', ['%code%' => (string) $row['last_err']])
                : $pages->t('The payment is being created. The module retries automatically until TLY Pay confirms it.')) . '</p>';
        } else {
            $body .= '<dl class="tlypay-ps-facts"><dt>' . $pages->t('Payment ID') . '</dt><dd><code>' . $pages->esc($paymentId) . '</code></dd>'
                . '<dt>' . $pages->t('Status in this shop') . '</dt><dd>' . $pages->badge($key, $label)
                . ($row['status_version'] !== null ? '<span class="tlypay-ps-facts__meta">' . $pages->t('version %version%', ['%version%' => (int) $row['status_version']]) . '</span>' : '') . '</dd>'
                . '<dt>' . $pages->t('Amount') . '</dt><dd>' . $pages->esc(self::amount($row, $status['connection'])) . '</dd>'
                . ($row['client_ref'] !== null ? '<dt>' . $pages->t('Client ref') . '</dt><dd><code>' . $pages->esc((string) $row['client_ref']) . '</code></dd>' : '')
                . '<dt>' . $pages->t('Last update') . '</dt><dd>' . $pages->esc((string) ($row['updated_at'] ?? $row['created_at'])) . '</dd></dl>';
            if ($console !== '') {
                $body .= '<p><a class="btn btn-primary" href="' . $pages->esc($console) . '" target="_blank" rel="noopener noreferrer">' . $pages->t('Open in TLY Pay') . '</a> <span class="tlypay-ps-panel__hint">'
                    . $pages->t('Transfers and payouts are shown in TLY Pay.') . '</span></p>';
            }
            $body .= '<h3 class="tlypay-ps-panel__subtitle">' . $pages->t('Live status from TLY Pay') . '</h3>';
            if ($live !== null) {
                [$liveKey, $liveLabel] = $this->statusLabel((string) $live['status']);
                $body .= '<dl class="tlypay-ps-facts" id="tlypay-ps-live"><dt>' . $pages->t('Status') . '</dt><dd>' . $pages->badge($liveKey, $liveLabel)
                    . '<span class="tlypay-ps-facts__meta">' . $pages->t('version %version%', ['%version%' => (int) $live['status_version']]) . '</span></dd>'
                    . (is_string($live['activated_at']) ? '<dt>' . $pages->t('Activated') . '</dt><dd>' . $pages->esc($live['activated_at']) . '</dd>' : '')
                    . '<dt>' . $pages->t('Expires') . '</dt><dd>' . $pages->esc((string) $live['payment_expires_at']) . '</dd>'
                    . '<dt>' . $pages->t('Updated') . '</dt><dd>' . $pages->esc((string) $live['updated_at']) . '</dd></dl>';
                if ($stale) {
                    $body .= '<div class="notice notice-warning inline" id="tlypay-ps-stale"><p>' . $pages->t('TLY Pay reports a status this shop has not applied yet. Reconcile to apply it now.') . '</p>'
                        . '<form method="post" action="' . $pages->esc($pages->ordersUrl(['id_cart' => $cartId])) . '"><input type="hidden" name="token" value="'
                        . $pages->esc(\Tools::getAdminTokenLite(AdminPages::ORDERS_CONTROLLER)) . '"><input type="hidden" name="submitTlypayReconcile" value="1">'
                        . '<p><button type="submit" class="btn btn-default">' . $pages->t('Reconcile') . '</button></p></form></div>';
                }
            } elseif ($liveState === 'disconnected') {
                $body .= '<p class="tlypay-ps-panel__hint">' . $pages->t('Connect TLY Pay to load the live status.') . '</p>';
            } else {
                $body .= '<p class="tlypay-ps-panel__hint" id="tlypay-ps-live-unavailable">' . $pages->t('Could not reach TLY Pay. The status above is the last one this shop applied; reload to try again.') . '</p>';
            }
        }
        $body .= '</section>';
        if ($paymentId !== '') {
            $body .= '<section class="tlypay-ps-panel tlypay-ps-detail__wide" id="tlypay-ps-history"><h2 class="tlypay-ps-panel__title">' . $pages->t('Status history') . '</h2>';
            if ($history === null) {
                $body .= '<p>' . $pages->t('The notification history could not be read.') . '</p>';
            } elseif ($history === []) {
                $body .= '<p>' . $pages->t('No notifications received yet.') . '</p>';
            } else {
                $body .= '<ol class="tlypay-ps-timeline">';
                foreach ($history as $event) {
                    [$eventKey, $eventLabel] = $this->statusLabel($event['signed_status']);
                    $body .= '<li class="tlypay-ps-timeline__item">' . $pages->badge($eventKey, $eventLabel)
                        . '<span class="tlypay-ps-facts__meta">' . $pages->t('version %version%', ['%version%' => $event['signed_version']]) . '</span>'
                        . '<span class="tlypay-ps-timeline__time">' . $pages->esc($event['received_at']) . '</span>'
                        . '<span class="tlypay-ps-timeline__outcome">' . $pages->esc($event['processing_state']
                            . ($event['outcome'] !== null ? ' (' . $event['outcome'] . ')' : '')
                            . ($event['diag_code'] !== null ? ' (' . $event['diag_code'] . ')' : '')) . '</span></li>';
                }
                $body .= '</ol>';
            }
            $body .= '</section>';
        }
        return $pages->shell('orders', $status, $body . '</div>');
    }

    /** The customer-visible label: the PrestaShop order reference once it exists, else the cart. */
    public static function orderLabel(array $row): string
    {
        return is_string($row['order_reference'] ?? null) && $row['order_reference'] !== ''
            ? $row['order_reference'] : '#' . $row['cart_id'];
    }

    /** @param array<string, mixed> $row @return array{0: string, 1: string} */
    private function badgeOf(array $row): array
    {
        if ($row['payment_id'] === null) {
            return $row['state'] === 'failed' ? ['warn', $this->pages->t('Creation failed')] : ['warn', $this->pages->t('Creating')];
        }
        if ($row['last_err'] === 'manual_review') {
            [, $label] = $this->statusLabel($row['status']);
            return ['pending', $label . ' &middot; ' . $this->pages->t('Manual review needed')];
        }
        return $this->statusLabel($row['status'] ?? 'open');
    }

    /** @return array{0: string, 1: string} */
    private function statusLabel(string $status): array
    {
        $t = $this->pages;
        return match ($status) {
            'open' => ['off', $t->t('Open')],
            'paid' => ['ok', $t->t('Paid')],
            'partially_paid' => ['pending', $t->t('Partially paid')],
            'overpaid' => ['pending', $t->t('Overpaid')],
            'review_required' => ['pending', $t->t('Review required')],
            'expired' => ['muted', $t->t('Expired')],
            'cancelled' => ['muted', $t->t('Cancelled')],
            default => ['muted', $t->esc($status)],
        };
    }

    /** @param array<string, mixed> $row */
    private function checkoutLabel(array $row): string
    {
        return $row['checkout_origin'] === '' ? $this->pages->t('Hosted') : $this->pages->t('Embedded');
    }

    /**
     * The amount always uses the precision frozen at creation.
     * @param array<string, mixed> $row @param array<string, mixed>|null $connection
     */
    public static function amount(array $row, ?array $connection): string
    {
        $raw = (string) $row['amount_raw'];
        $decimals = (int) $row['decimals'];
        $padded = str_pad($raw, $decimals + 1, '0', STR_PAD_LEFT);
        return ($decimals > 0 ? substr($padded, 0, -$decimals) . '.' . substr($padded, -$decimals) : $padded)
            . ' ' . $row['currency'];
    }

    /** @param array<string, int> $counts @param list<string> $buckets */
    private static function filterTotal(array $counts, array $buckets): int
    {
        return array_sum($buckets === [] ? $counts : array_intersect_key($counts, array_flip($buckets)));
    }

    /** The native order page (Symfony route in PrestaShop 8 and 9). */
    private function orderUrl(int $orderId): string
    {
        return \Context::getContext()->link->getAdminLink('AdminOrders', true, ['route' => 'admin_orders_view', 'orderId' => $orderId]);
    }

    private function consoleUrl(string $paymentId): string
    {
        if ($paymentId === '') {
            return '';
        }
        try {
            return ReleaseConfig::current()->consolePaymentUrl($paymentId);
        } catch (RuntimeException) {
            return '';
        }
    }
}
