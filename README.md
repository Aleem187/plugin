# OrderCanon by ULA (Ultimate Leverage Arts)

Automates WooCommerce order confirmation through WhatsApp, using only the official **Meta WhatsApp Business Cloud API**.

New Cash-on-Delivery orders are put **On hold**, the customer receives an order-details message and a **YES / NO** confirmation request on WhatsApp, and the answer updates the order. Four confirmation states, separate from WooCommerce's own statuses, are shown as badges in the Orders list:

| State | Meaning | Badge |
|---|---|---|
| **Order Confirmed** | customer tapped YES (or an admin confirmed) | green |
| **Order Pending** | waiting for the customer | orange |
| **Order Declined** | customer tapped NO (or an admin declined) | red |
| **Couldn't Reach on WhatsApp** | recipient-attributable delivery failure; needs a human | grey |

> **Status of this release.** The code is complete and the logic is covered by a mocked test-suite (130 checks, all passing). It has **not** been run against a real WooCommerce site or real Meta credentials. Section 8 lists exactly what still needs verification there.

---

## 1. Installation

1. Download `ordercanon.zip` (repository root) → WordPress admin → **Plugins → Add New → Upload Plugin**, or unzip into `wp-content/plugins/`.
2. Activate. Requires WordPress 6.0+, PHP 7.4+, WooCommerce 7.0+ (HPOS and legacy storage both supported).
3. Open **WooCommerce → OrderCanon**. The Dashboard shows a setup checklist; use **Settings** to configure.
4. Your site must be reachable from the internet over **HTTPS** (Meta calls your webhook).

Optional hardening – keep secrets out of the database by adding to `wp-config.php`:

```php
define( 'ORDERCANON_ACCESS_TOKEN', 'EAAB…' );
define( 'ORDERCANON_APP_SECRET',  'abcdef…' );
```

The Author URI is intentionally empty; set it with `add_filter( 'ordercanon_author_uri', fn() => 'https://example.com' );`.

## 2. Meta Business / WhatsApp Cloud API setup

1. Create a **Meta Business portfolio** (business.facebook.com) and verify it if Meta asks.
2. At developers.facebook.com create an **App** (type *Business*) and add the **WhatsApp** product.
3. **WhatsApp → API Setup**: note the **Phone Number ID** and the **WhatsApp Business Account ID**. Add and verify your real sending number (the test number only messages numbers you pre-approve).
4. **App settings → Basic**: copy the **App Secret**.
5. **Business settings → Users → System users**: create a system user (Admin), assign your app and WhatsApp account with full control, then **Generate token** with the permissions `whatsapp_business_messaging` and `whatsapp_business_management`, token expiry **Never**. This is the *permanent access token*.
6. Enter these in **WooCommerce → OrderCanon → Settings → WhatsApp Configuration**, tick *Enable automation* later (after templates are approved).

## 3. Message templates (required by Meta)

Businesses can start a WhatsApp conversation only with **approved templates**. Create two templates in **WhatsApp Manager → Message templates**, category **Utility**, the same language you enter in settings.

**Template 1 – order details** (name e.g. `order_details`; body variables in this order):

```
Assalam-o-Alaikum {{1}}!
Thank you for placing your order with {{2}}.
Order #{{3}}
{{4}}
{{5}}
Delivery Address:
{{6}}
Please review your order. You will receive a confirmation request shortly.
```

Default mapping: `{{1}}` first name, `{{2}}` store name, `{{3}}` order number, `{{4}}` items (`2 × Product A – Rs. 1,500 | 1 × Product B – Rs. 800`), `{{5}}` totals (`Subtotal … | Delivery … | Total …`, plus a Discount entry when applicable), `{{6}}` delivery address. The mapping is configurable under *Message Configuration* (tokens: `first_name, last_name, store_name, order_number, items, subtotal, shipping, discount, total, totals, address, payment_method, order_date`).

**Template 2 – confirmation request** (name e.g. `order_confirm_yes_no`; one body variable = order number; **two Quick Reply buttons, in this order**):

```
Order Confirmation
Would you like to confirm order #{{1}}?
Please select one of the options below.
```
Buttons: `YES – Confirm Order` and `NO – Cancel Order`.

Notes and limitations from Meta's rules: variables cannot contain line breaks, so item lines and totals are joined with ` | `; template body text itself may contain line breaks. Do **not** add URL buttons. Button payloads (a signed, per-request identifier) are supplied by the plugin at send time.

Wait until both templates show **Approved**, then enter their names in settings and use **Test connection** (it checks approval when a Business Account ID is set).

## 4. Webhook configuration

1. **WooCommerce → OrderCanon → Settings → Diagnostics** shows your **Webhook endpoint** (`https://your-site/wp-json/ordercanon/v1/webhook`) and you set a **Webhook Verification Token** (any secret text).
2. Meta app → **WhatsApp → Configuration → Webhook → Edit**: paste the Callback URL and the Verification Token → **Verify and save**.
3. Under *Webhook fields* subscribe to **`messages`** (delivers customer button taps and delivery/failed receipts).
4. The **App Secret** must be saved in OrderCanon: without it every webhook POST is rejected (signature check, `X-Hub-Signature-256`).
5. Check **Diagnostics → Recent webhook events** after your first test order.

If a security plugin or CDN blocks `POST /wp-json/ordercanon/v1/webhook` from Meta, allow-list it.

## 5. How it works

1. Checkout event → eligible order (COD by default; payment methods configurable) is claimed once (state **Order Pending**). When the gateway has set its initial status, the order is moved to **On hold** and the send is scheduled (Action Scheduler; WP-Cron fallback).
2. Message 1 (details) then message 2 (YES/NO). Each accepted message's ID is stored; "accepted" is **not** treated as "delivered" – webhooks (`sent/delivered/read/failed`) update per-message status.
3. YES → Order Confirmed, recorded with timestamp and source; an On hold order moves to **Processing** (configurable) – COD is released unpaid, prepaid orders without recorded payment stay On hold, and the plugin never calls `payment_complete()` or sets a paid date. NO → Order Declined and WooCommerce status **Cancelled** (WooCommerce restores stock on that transition).
4. A reply is accepted only if: HMAC signature on the webhook is valid; the button payload signature is valid; its per-request token matches the order's *current* request (resending invalidates old buttons); it hasn't expired (default 7 days); the sender number matches the order; and the reply quotes this order's confirmation message. Decisions run under an atomic per-order lock, de-duplicate on the inbound message ID and can never change a finalised order.
5. **Couldn't Reach on WhatsApp** is set only for evidence attributable to the recipient: no valid phone number; Graph error `131026` on the first message; or an asynchronous failed receipt with that code when no other message of the order was delivered. All other failures are classified (network, authentication, credentials, rate limit, template, other), noted on the order, and leave it **Order Pending / On hold** – temporary ones are retried (rate limits honour `Retry-After`).
6. Unreachable orders stay On hold. Administrators resolve them with **Confirm Order / Decline Order** on the order screen, the Orders list or the Dashboard. These actions exist only in that state (enforced server-side with nonce + capability checks). OrderCanon sends **no** admin WhatsApp or e-mail notifications.
7. **No-response timeout** (30 min / 1 h / 24 h / custom): the order is flagged "No response yet" (filter *Order Pending – no response*) but is never auto-confirmed, auto-cancelled or marked unreachable. Scheduled tasks are removed when an order is decided, marked unreachable or closed elsewhere.

## 6. Testing

* **Mocked suite (automated, no WordPress needed):** `php tests/run.php` – 130 assertions covering scenarios 1–20 at logic level. See `tests/README.md`; mocked vs real is spelled out there.
* **Manual procedure on a real WooCommerce site** (HPOS on, then off): `tests/README.md` → *Manual test script*. It walks through each of the 20 scenarios, including Meta's test number and the mocked-error toggles.

## 7. Architecture

The suggested layout was adapted slightly (documented here because the names differ):

```
ordercanon/
├── ordercanon.php                     bootstrap + HPOS declaration via OrderCanon_Plugin
├── uninstall.php
├── includes/
│   ├── class-ordercanon-plugin.php               dependency check, module wiring
│   ├── class-ordercanon-settings.php             defaults, sanitising, encrypted secrets
│   ├── class-ordercanon-api.php                  the only Graph API client (+ error classification, connection test)
│   ├── class-ordercanon-order-handler.php        new orders, sending, delivery tracking, phones
│   ├── class-ordercanon-confirmation-manager.php states, final decisions, signed payloads
│   ├── class-ordercanon-webhook.php              REST endpoint (GET verify / POST events)
│   ├── class-ordercanon-admin-actions.php        send / confirm / decline admin actions
│   ├── class-ordercanon-scheduler.php            locks + Action Scheduler
│   ├── class-ordercanon-template-manager.php     template variable mapping
│   └── class-ordercanon-logger.php               safe logging + diagnostics ring buffers
├── admin/
│   ├── class-ordercanon-admin-settings.php       menu, Settings API, diagnostics actions
│   ├── class-ordercanon-admin-dashboard.php      counters, checklist, unreachable list
│   ├── class-ordercanon-orders-table.php         badges, filter, meta box (HPOS + legacy)
│   └── views/dashboard.php, settings.php
├── assets/css/admin.css, assets/js/admin.js
├── languages/
└── readme.txt
```

`class-order-status.php` was not needed: the four states live in `Confirmation_Manager::statuses()`. No custom database tables are used – all order data goes through WooCommerce CRUD (`$order->get_meta()/update_meta_data()/update_status()`), plugin options through the Options API.

## 8. Remaining limitations & what still needs real verification

**Limitations (inherent):**
* Meta offers no reliable "does this number have WhatsApp?" endpoint, so none is implemented. Error `131026` is strong but not absolute evidence of "no account" (Meta also returns it for users on very old clients or who haven't accepted WhatsApp terms). Ambiguous codes (e.g. `131049`, `130472`) are deliberately *not* treated as unreachable.
* Only template messages can start a chat; the YES/NO buttons are template Quick Replies. Customer free-text replies are not interpreted.
* Template variables cannot contain line breaks (item list and totals use ` | `).
* Template approval/rejection events (`message_template_status_update`) are not processed; use *Test connection* to see template status.
* If WooCommerce is deactivated the plugin pauses completely (including the webhook) and shows a notice.
* If an order is cancelled/refunded by someone else while Order Pending, its confirmation badge stays Pending; late YES/NO taps are ignored.

**Requires real Meta credentials / a real site to verify (not done):**
* Actual delivery of both templates, correct rendering of variables and the two buttons.
* Meta's webhook handshake and real payload shapes (`button.payload`, `context.id`, status receipts and their error codes).
* The error-code lists used for classification against Meta's current documentation.
* Token/permission setup, rate-limit behaviour, template approval.

**Requires a real WooCommerce install to verify:** HPOS and legacy list columns/filters/bulk action in the admin UI; stock restoration on cancel; COD→Processing flow with your gateway settings (WooCommerce's own order e-mails still fire on status changes – that is WooCommerce, not OrderCanon); Action Scheduler execution.

## 9. Completed features

Dashboard with four clickable counters, setup checklist and unreachable-orders work list · Settings API page (WhatsApp / Message / Order configuration) · Diagnostics (connection test, webhook endpoint, API status, recent API errors, recent webhook events) · four-state badges, filter, bulk resend, order meta box for HPOS and legacy · encrypted credential storage / wp-config constants · centralised API service with timeouts, rate-limit back-off, classification and safe logging · signed, expiring, order-bound YES/NO buttons · duplicate-safe, idempotent decisions · COD / prepaid payment rules · admin manual resolution · configurable timeout · mocked test-suite and manual test script · uninstall cleanup.
