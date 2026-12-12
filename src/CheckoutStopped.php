<?php

declare(strict_types=1);

namespace TlyPay\PrestaShop;

/** A verified Payment which checkout must reconcile instead of opening again. */
final class CheckoutStopped extends \RuntimeException
{
    public function __construct(public readonly array $intent, public readonly array $payment)
    {
        parent::__construct('Payment is no longer open');
    }
}
