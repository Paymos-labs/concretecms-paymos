# Paymos Crypto Payments for Concrete CMS 9

Accept 4 stablecoins (**USDT, USDC, USD1, DAI**) and **gold-backed XAUT** across **13 mainnet deposit networks** (11 withdrawal networks; **NEAR** and **Sui** are deposit-only) directly on your **Concrete CMS 9.x** website (PHP `>= 8.1`).

[Paymos](https://paymos.io) is a custodial crypto payment processor with a unified double-entry ledger per asset, no forced conversion, no reserves or holding periods, a **1.0%** standard incoming processing fee (**0.3%** on request for high-volume merchants), and no Paymos withdrawal commission with subsidised network fees.

## Features

- **Canonical Paymos HMAC-SHA256 API Client**: Signs every `POST /v1/invoices` and `GET /v1/invoices/{id}` request against `https://api.paymos.io` with `X-Request-Timestamp` and `Authorization: HMAC-SHA256 {api_key}:{base64}`. Sandbox (`pk_test_*`) and Production (`pk_live_*`) share `https://api.paymos.io` and are selected by credentials.
- **Paymos Payment Button Block (`paymos_payment_button`)**: Drop a payment button onto any Concrete CMS page. Every button is protected by both a Concrete CMS CSRF token (`paymos_checkout`) and a server-side HMAC-SHA256 signature (`paymos_sig`) over `amount`, `currency`, `order_id`, `network`, and `description`, verified in constant time (`hash_equals`) before any API call. Block output caching is disabled (`$btCacheBlockOutput = false`) so each visitor receives a fresh CSRF token and unique signed order ID.
- **Dashboard Settings Page (`/dashboard/system/paymos/settings`)**: Manage API credentials, webhook secret, default currency, and HTTP timeout from **Dashboard -> System & Settings -> Paymos -> Paymos Settings**. Existing secrets are preserved when blank password fields are submitted and are never echoed back into HTML.
- **Hardened Input & Redirect Validation**: Enforces Paymos's canonical currency allowlist (5 crypto assets + 45 fiat currencies), 13 deposit networks, strict positive decimal amount validation (1-20 integer digits, 0-18 fractional digits), automatic omission of `network` on fiat invoices, strict UTF-8 and line-break validation, SSRF-hardened `base_url` validation, and `https://`-only `payment_url` redirects.
- **Verified Webhook Endpoint (`POST /paymos/webhook`)**: Enforces POST-only (`405`), a 1 MiB body limit (`413`), and constant-time dual-`v1` `X-Webhook-Signature` verification with 300-second replay protection (`401` on invalid signature), then dispatches the Concrete CMS `on_paymos_webhook_verified` event. All HTTP errors from `/paymos/checkout` and `/paymos/webhook` return canonical RFC 9457 `ProblemDetails` (`Content-Type: application/problem+json; charset=utf-8`) with stable `code` identifiers and static safe `detail` messages.

## Screenshots

| Hosted Paymos Checkout | Merchant Dashboard Settlement | Webhook Delivery & Verification |
| --- | --- | --- |
| ![Paymos Hosted Checkout QR](docs/images/paymos-checkout-qr.png) | ![Paymos Dashboard Paid Invoice](docs/images/paymos-dashboard-paid.png) | ![Paymos Webhooks Delivered](docs/images/paymos-webhooks-delivered.png) |

## Installation

### From Concrete CMS Marketplace

1. Install **Paymos Crypto Payments** (`paymos_payments`) from the Concrete CMS Marketplace or upload the packaged `paymos_payments.zip`.
2. In your Concrete CMS Dashboard, open **Extend Concrete -> Functionality** and click **Install** next to **Paymos Crypto Payments**.

### Manual Installation

1. Copy or extract this package into `packages/paymos_payments/` so `packages/paymos_payments/controller.php` exists.
2. Open **Dashboard -> Extend Concrete** and install **Paymos Crypto Payments**.

To build a marketplace-ready ZIP archive from a Git checkout:

```bash
bash scripts/build-zip.sh
```

This creates `paymos_payments.zip` with a top-level `paymos_payments/` directory excluding test and CI files.

## Configuration

1. Open **Dashboard -> System & Settings -> Paymos -> Paymos Settings** (`/dashboard/system/paymos/settings`).
2. Enter your **Payment API Key** (`pk_test_...` for Sandbox or `pk_live_...` for Production), **Payment API Secret**, and **Project ID** (`prj_...`).
3. Copy the displayed **Webhook Endpoint URL** (`https://<your-site>/paymos/webhook`) into your Paymos Merchant Dashboard and paste the **Webhook Signing Secret** (`whsec_...`) back into Concrete CMS settings.
4. Select your default currency (45 fiat currencies or 5 crypto assets) and save.

## Usage

### 1. Adding a Payment Button Block

1. Edit any page in Concrete CMS and click **Add Block**.
2. Choose **Paymos Payment Button** under the **Basic** block set.
3. Configure the **Amount**, **Currency**, optional **Deposit Network** (crypto currencies only; omitted automatically for fiat), **Item Description**, **Order ID Prefix**, **Button Label**, and **Button CSS Classes**.
4. Save and publish the page.

### 2. Listening to Verified Webhooks (`on_paymos_webhook_verified`)

Register a Concrete CMS event listener (for example in `application/bootstrap/app.php` or a custom package `on_start()`) to fulfill orders after Paymos verifies payment:

```php
<?php

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\GenericEvent;

/** @var EventDispatcherInterface $director */
$director = $app->make(EventDispatcherInterface::class);

$director->addListener('on_paymos_webhook_verified', static function (GenericEvent $event): void {
    $eventType = (string) $event->getArgument('event_type');
    $eventId   = (string) $event->getArgument('event_id');
    $payload   = (array) $event->getArgument('payload');

    // 1. Deduplicate deliveries on event_id (webhooks are at-least-once).
    if ($eventId === '' || your_has_processed_webhook_event($eventId)) {
        return;
    }

    if ($eventType !== 'invoice.paid' && $eventType !== 'invoice.paid_over') {
        return;
    }

    $data            = (array) ($payload['data'] ?? []);
    $order           = (array) ($data['order'] ?? []);
    $externalOrderId = (string) ($order['external_id'] ?? $data['external_order_id'] ?? '');
    $settledAmount   = (string) ($order['amount'] ?? '');
    $settledCurrency = strtoupper((string) ($order['currency'] ?? ''));
    $isTest          = (bool) ($data['is_test'] ?? false);

    // 2. Verify $externalOrderId, $settledAmount, $settledCurrency, and $isTest (false in Production)
    //    against your own stored order record before fulfilling and marking $eventId processed.
});
```

## Testing

The package includes a standalone zero-dependency PHP test suite covering canonical Paymos signing and webhook conformance vectors, tamper protection, SSRF/header-injection hardening, block validation/rendering, and dashboard secret preservation:

```bash
php tests/run.php
```

## Documentation & Support

- [Paymos Website](https://paymos.io)
- [Paymos API Overview](https://paymos.io/docs/overview)
- [Paymos Error Codes (RFC 9457)](https://paymos.io/docs/errors/codes)
- [Paymos Webhooks Guide](https://paymos.io/docs/webhooks)
- [Paymos Server SDKs](https://paymos.io/docs/server-sdks)
- [Paymos Pricing](https://paymos.io/pricing)
- [Source Repository](https://github.com/Paymos-labs/concretecms-paymos)
- Current Package Version: `1.0.2`
- Support: `support@paymos.io`

## License

MIT — see [LICENSE.TXT](LICENSE.TXT).
