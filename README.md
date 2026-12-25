# Paycell Payment Module for WHMCS

Self-hosted WHMCS payment gateway for **Turkcell Paycell** credit / debit card
payments, with browser-side card tokenisation (PCI **SAQ-A**), 3-D Secure, an
optional Non-3D flow, idempotent settlement and native WHMCS refunds.

Author: **7byte.dev**

---

## What it contains

| Part | Path | Role |
| --- | --- | --- |
| Gateway module | `modules/gateways/sevenbytepaycell.php` | WHMCS gateway entry: metadata, config, payment link, refund |
| Checkout page | `modules/gateways/sevenbytepaycell/checkout.php` | Renders the card form; tokenises the card **in the browser** |
| Charge endpoint | `modules/gateways/sevenbytepaycell/process.php` | Receives the `cardToken` and starts the charge |
| 3-D callback | `modules/gateways/sevenbytepaycell/callback.php` | Verifies the 3-D result, charges, settles |
| Callback shim | `modules/gateways/callback/sevenbytepaycell.php` | The URL registered with Paycell |
| API client | `modules/gateways/sevenbytepaycell/lib/Paycell.php` | OAuth, hashing, provision API calls |
| Support helpers | `modules/gateways/sevenbytepaycell/lib/Support.php` | Bootstrap, encryption, schema, settings |
| Payment logic | `modules/gateways/sevenbytepaycell/lib/Payments.php` | Attempt lifecycle + idempotent settlement |
| Admin addon | `modules/addons/sevenbytepaycell_admin/` | Credentials, environment toggle, dashboard, transaction history |

All API facts are implemented from the official Paycell API portal
(`apiportal.paycell.com.tr/paycellapi`).

---

## Payment flow

1. The customer clicks **Pay with Paycell** on the WHMCS invoice. The gateway
   link posts to `checkout.php` with an HMAC guard token.
2. `checkout.php` renders the card form and, on submit, the **browser** calls
   Paycell `getCardTokenSecure` directly. The card number never reaches our
   server (PCI SAQ-A). Paycell returns a `cardToken`.
3. The browser posts the `cardToken` (plus a per-attempt HMAC token) to
   `process.php`.
4. **3-D Secure (default):** `process.php` calls `getThreeDSession`, then the
   browser is posted to the bank's 3-D page. The bank returns the customer to
   the registered Call Back URL (`callback.php`), which calls
   `getThreeDSessionResult`. Success requires `responseCode = 0`,
   `threeDResult = 0` and `mdStatus = 1`.
5. **Non-3D (opt-in):** `process.php` charges immediately with no 3-D session.
6. The charge runs through `provisionAll`. Settlement is **idempotent**, keyed
   on the Paycell `referenceNumber`, so a retry or a double callback never
   credits the invoice twice. The WHMCS transaction id is the Paycell `orderId`.

Refunds use the native WHMCS invoice refund action: `reverse` for a same-day
full cancellation, otherwise `refundAll` (supports partial amounts).

---

## Installation

1. Copy `modules/gateways/*` and `modules/addons/*` into your WHMCS `modules`
   directory.
2. **Apps & Integrations → Payment Gateways** → activate *Pay with Paycell
   (Credit / Debit Card)*.
3. **System Settings → Addon Modules** → activate *Paycell Payment Module v1.0*
   and grant access. Open it and enter your Paycell credentials:
   - Application Name, Merchant Code
   - Application Password, Secure Code
   - APIGW Client ID / Secret *(only if your provision access requires an OAuth
     Bearer token — leave blank otherwise)*
   - Supported currencies (default `TRY`), optional instalments, optional
     Non-3D toggle
4. The addon's **Gateway Settings** tab shows the exact **Call Back URL** and
   the **domain** to authorise — give these to Paycell (see below).
5. Keep **Test mode** on until you have run a sandbox payment end to end, then
   tick *enable LIVE charging*.

---

## What Paycell needs from you (onboarding form)

| Field | Value |
| --- | --- |
| Call Back URL | `https://<your-whmcs-domain>/modules/gateways/callback/sevenbytepaycell.php` |
| Notification URL | *(not required for this card flow)* |
| Server IP (provision API whitelist) | the public egress IP of your WHMCS server |
| CORS / domain authorisation | `https://<your-whmcs-domain>` must be allowed to call `getCardTokenSecure` from the browser |

The exact Call Back URL and domain for **your** install are shown in the admin
addon's *Gateway Settings* tab.

---

## Environments

| | Sandbox | Production |
| --- | --- | --- |
| OAuth token | `https://sandbox-service.paycell.com.tr:8443/auth/oauth/v2/token` | `https://service.paycell.com.tr:8443/auth/oauth/v2/token` |
| Provision API | `https://sandbox-service.paycell.com.tr:8443/tpay/provision/...` | `https://service.paycell.com.tr:8443/tpay/provision/...` |
| 3-D Secure page | `https://omccprp.turkcell.com.tr/paymentmanagement/rest/threeDSecure` | `https://epayment.turkcell.com.tr/paymentmanagement/rest/threeDSecure` |

---

## Security notes

- Credentials are stored AES-256-GCM encrypted in
  `mod_sevenbytepaycell_settings` (key derived from `cc_encryption_hash`).
- The checkout page is bound to the logged-in invoice owner and an HMAC guard;
  the charge endpoint re-checks a per-attempt HMAC token and the session owner.
- Settlement re-validates the invoice/amount and is idempotent on
  `referenceNumber`; a provision timeout marks the attempt
  `reconciliation_required` rather than crediting blindly.
- `hashData` sent to the browser is request-scoped to a single tokenisation.

---

## Testing

`php tests/run.php` runs a dependency-free smoke test of the static helpers and
the documented Paycell hash algorithm. It does not contact Paycell.
