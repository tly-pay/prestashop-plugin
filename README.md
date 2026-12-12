# TLY Pay for PrestaShop

Accept crypto payments in PrestaShop 9. The module adds the **Crypto payment** option. Customers pay with stablecoins and coins through TLY Pay, and each payment goes to your own wallet.

Install the module using the ZIP from the TLY Pay merchant app. This repository contains the exact files in each released ZIP, so you can review what you install.

Version 1.0.0, technical name `tlypay`, AFL-3.0 license. Release notes are in [CHANGELOG.md](CHANGELOG.md). More information: https://tlypay.com/integrations/prestashop

## Requirements

- PrestaShop 9.0, 9.1, or 9.2 with friendly URLs turned on.
- PHP 8.3 or later with the latest security fixes (8.3.36, 8.4.27, 8.5.12 or later, or a patched build from your host). The `curl`, `mbstring`, and `openssl` extensions must be enabled.
- A shop with SSL turned on and a public `https://` address on port 443.
- A shop currency that matches the currency of your TLY Pay store.

## Install and connect

1. Download the ZIP from the TLY Pay merchant app. Check its SHA-256 checksum (for example with `sha256sum`) against the value published with the download.
2. In **Modules > Module Manager**, click **Upload a module** and select the ZIP. PrestaShop installs the module right away.
3. Open **Orders > TLY Pay** and go to the **Settings** tab (the module's **Configure** button opens it too). Click **Connect TLY Pay**. The TLY Pay connection page opens in a popup. If your browser blocks it, the page opens in the current tab instead. Sign in, check the website and currency, and approve. You do not need to copy any keys by hand.
4. Check the status in the page header. **Connected** means checkout can offer **Crypto payment**. **Wallet setup needed** means the connection is valid, but your wallet in TLY Pay is not ready yet. Finish wallet setup in TLY Pay, and the next check picks it up without reconnecting.
5. Choose the **Checkout** mode and the coin icons under **Checkout appearance**. A live preview shows how it looks in your shop's theme.

If you use multistore, pick one shop in the shop selector and connect each shop separately. A connection attempt lasts 15 minutes. **Reconnect TLY Pay** approves the same store again. To switch to another TLY Pay store, disconnect first under **Advanced** on the **Settings** tab.

Saved connections are encrypted with a key based on your shop's installation secret (`cookie_key` in `app/config/parameters.php`). Keep that file with your backups. If the secret changes, connect each shop again.

## Checkout and orders

- **Embedded** (default): the payment window opens on your checkout page.
- **Hosted**: customers pay on the TLY Pay payment page and return to the order confirmation.
- The PrestaShop order is created as paid only after TLY Pay confirms the full payment on the blockchain:
  - A partial payment creates the order as "Partially paid (TLY Pay)".
  - An overpayment pays the order once and is flagged for review.
  - A cart that changed after the payment started is held for review.
- If a customer leaves before paying, they can place the order again from the same cart. An open payment is reused, and a closed payment is replaced with a new one.
- Cancelling an order in PrestaShop cancels its open TLY Pay payment, so it can no longer be paid.
- **Orders > TLY Pay** lists every payment with its order, status, amount, and checkout mode. **Details** shows the latest status and notification history. **Reconcile** checks a payment again.

## Scheduled checks

Payment notifications from TLY Pay update orders as they arrive. To recover without waiting for a notification, schedule a cron job for each shop to run every few minutes. Have it call the cron address shown on the **Settings** tab (`https://<your shop>/module/tlypay/cron?token=...`). Each run rechecks the connection, retries interrupted notifications and cancellations, and catches up on open payments.

## License

[AFL-3.0](LICENSE.txt)
