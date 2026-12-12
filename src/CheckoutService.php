<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Starts the payment of a cart when the buyer places the order: creates (or reuses) the cart's
 * Payment through the connected Store and returns what the checkout page or a redirect needs. The
 * Payment is created before any PrestaShop order; the order is created once funds are observed.
 */
final class CheckoutService
{
    /** @var callable(string, string, int): PublicApiClient */
    private $apiFactory;

    /** @param callable(string, string, int): PublicApiClient|null $apiFactory @param Closure(string): void $log */
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly EndpointRepository $endpoints,
        private readonly PaymentIntentRepository $intents,
        private readonly Closure $log,
        ?callable $apiFactory = null
    ) {
        $this->apiFactory = $apiFactory ?? static fn(string $origin, string $key, int $timeout): PublicApiClient =>
            new PublicApiClient($origin, $key, $timeout);
    }

    /** The cart identity sent as `order_ref`; PrestaShop assigns the order reference only after payment. */
    public static function orderRef(int $shopId, int $cartId): string
    {
        return 'PS_' . $shopId . '_' . $cartId;
    }

    /**
     * Whether placing the order again reopens the cart's existing Payment although the Store's current
     * currency withholds new Payments: the intent is creating, or bound to a Payment not known to be
     * paid or ended, for the connected Store, and the cart still has the currency and amount of its
     * request. Checkout offers the option for it.
     *
     * @param array<string, mixed>|null $intent
     * @param array<string, mixed>|null $connection
     * @param array<string, mixed>|null $endpoint
     */
    public static function reopens(?array $intent, ?array $connection, ?array $endpoint, \Cart $cart,
        \Currency $currency): bool
    {
        if (!PaymentCreationService::reusable($intent) || !ConnectionService::reopenReady($connection, $endpoint)
            || $intent['last_err'] === 'manual_review'
            || $intent['store_id'] !== $connection['store_id']
            || !in_array($intent['status'] ?? null, [null, 'open'], true)) {
            return false;
        }
        try {
            $amount = CartAmount::read($cart, $currency, $intent['decimals']);
        } catch (InvalidArgumentException) {
            return false;
        }
        return $amount['currency'] === $intent['currency'] && $amount['amount_raw'] === $intent['amount_raw'];
    }

    /**
     * Whether placing the order again continues on a copy of the cart: its Payment expired or was
     * cancelled without funds, or it is still open for a cart that changed since (`$reopens` false),
     * in which case it is cancelled first. A Payment held for review never is.
     */
    public static function replaceable(?array $intent, bool $reopens): bool
    {
        return $intent !== null && $intent['state'] === 'bound' && $intent['last_err'] !== 'manual_review'
            && (self::closedWithoutFunds($intent) || (in_array($intent['status'], [null, 'open'], true) && !$reopens));
    }

    /** An expired or cancelled Payment never received funds; funds after closure hold it for review. */
    public static function closedWithoutFunds(?array $intent): bool
    {
        return $intent !== null && in_array($intent['status'], ['expired', 'cancelled'], true)
            && $intent['last_err'] !== 'manual_review';
    }

    /**
     * @param callable(int): \Cart $readCart
     * @param string $returnUrl Where the buyer continues after paying in the Widget or from the Hosted page.
     * @return array{payment_id: string, mode: string, hosted_url: string, return_url: ?string}
     */
    public function start(int $shopId, int $cartId, string $shopUrl, \Currency $currency, callable $readCart,
        string $mode, string $returnUrl): array
    {
        $connection = $this->connections->get($shopId);
        $endpoint = $this->endpoints->get($shopId);
        // A creating or bound intent reopens its Payment in the currency it was created in, also after the
        // Store changed its pricing currency; only a new Payment needs the Store's current currency.
        $ready = PaymentCreationService::reusable($this->intents->get($shopId, $cartId))
            ? ConnectionService::reopenReady($connection, $endpoint)
            : ConnectionService::paymentsReady($connection, $endpoint, (string) $currency->iso_code);
        if (!$ready || $connection['shop_url'] !== $shopUrl) {
            throw new RuntimeException('TLY Pay is unavailable for this cart');
        }
        $store = StoreView::fromSavedConnection($connection);
        $api = ($this->apiFactory)($connection['api_origin'], $connection['api_key'], 20);
        $creation = new PaymentCreationService($this->intents, $api, ClientRef::current(), $this->log);
        $embedded = $mode === CheckoutMode::EMBEDDED;
        $payment = $creation->createVerified($shopId, $cartId, self::orderRef($shopId, $cartId), $store, $currency,
            $readCart, $embedded ? StoreView::checkoutOrigin($shopUrl) : '', $returnUrl);
        $paymentId = $payment['payment_id'];
        $intent = $this->intents->get($shopId, $cartId);
        if ($intent === null || $intent['payment_id'] !== $paymentId) {
            throw new RuntimeException('Payment intent changed during checkout');
        }
        if ($payment['status'] !== 'open' || !in_array($intent['status'], [null, 'open'], true)
            || $intent['last_err'] === 'manual_review') {
            throw new CheckoutStopped($intent, $payment);
        }
        return [
            'payment_id' => $paymentId,
            'mode' => $intent['checkout_origin'] === '' ? CheckoutMode::HOSTED : CheckoutMode::EMBEDDED,
            'hosted_url' => ReleaseConfig::current()->hostedCheckoutUrl($paymentId),
            'return_url' => $intent['return_url'],
        ];
    }
}
