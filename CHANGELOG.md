# Changelog

## 1.0.1

- Customers now see "Opening payment window..." on the Place Order button while your shop prepares their payment.

## 1.0.0

- First public release, for PrestaShop 9.0, 9.1 and 9.2. Adds the Crypto payment option: customers
  pay with stablecoins and coins, and each payment goes straight to your own wallet.
- Connect each shop on the module's Settings tab by signing in to TLY Pay and approving. No keys are
  copied by hand.
- At checkout, Crypto payment shows the icons of the coins you choose, with a preview in your shop's
  theme, and optionally their names. Customers pay in a window on your shop's page or on the hosted
  TLY Pay page. A customer who leaves before paying can place the order again from the same cart.
- An order is created as paid only after TLY Pay confirms the full payment on the blockchain. A
  partial payment creates it as partially paid, and an overpayment or a changed cart is flagged for
  you to review.
- Cancelling an order in PrestaShop cancels its open TLY Pay payment, so it can no longer be paid.
- Orders > TLY Pay lists every payment with its status and history. You can check an order again with
  Reconcile, and missed updates are caught up automatically.
