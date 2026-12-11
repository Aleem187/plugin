=== OrderCanon ===
Contributors: ula
Tags: woocommerce, whatsapp, order confirmation, cod, meta cloud api
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

Automates WooCommerce order confirmation through WhatsApp.

== Description ==

OrderCanon by ULA (Ultimate Leverage Arts) automates WooCommerce order confirmation through WhatsApp.

* New orders paid with an eligible payment method (default: Cash on delivery, configurable) are placed On hold, marked Order Pending and processed exactly once; other orders are never touched. The customer then gets two WhatsApp messages, then the customer gets two WhatsApp messages (Meta Cloud API): order details, then a confirmation question with YES / NO quick-reply buttons.
* Four confirmation states, stored as order meta separately from WooCommerce statuses: Order Confirmed, Order Pending, Order Declined, Couldn't Reach on WhatsApp.
* YES / NO updates the confirmation state and (configurable) the WooCommerce order status. Webhook verifies Meta's X-Hub-Signature-256 and that the sender matches the order phone.
* If the customer can't be reached on WhatsApp the order is marked "Couldn't Reach on WhatsApp" for manual handling in the dashboard. No email or admin WhatsApp alerts.
* Orders list: colour badges, confirmation-state filter, bulk and per-order actions, order meta box. Works with HPOS and legacy storage.

== Security & API ==

* Official Meta WhatsApp Business Cloud API only, via the WordPress HTTP API. All traffic goes through one service class with timeouts, rate-limit back-off (Retry-After) and error logging (WooCommerce → Status → Logs, source "ordercanon").
* The access token and app secret are stored encrypted, can be defined as `ORDERCANON_ACCESS_TOKEN` / `ORDERCANON_APP_SECRET` in wp-config.php instead, are never printed back, and are redacted from logs.
* An API "200" only means a message was accepted. Message IDs are stored per order and updated from sent / delivered / read / failed webhooks (visible in the order's WhatsApp box).
* Settings page includes a Test connection button (credentials, number, template approval, app secret).

== Recipient availability & delivery handling ==

Meta offers no reliable "does this number have WhatsApp?" lookup, so OrderCanon does not pretend to have one. It sends the first message, stores the returned message ID and reads delivery webhooks.

* "Couldn't Reach on WhatsApp" is set only when the evidence points at the recipient: no valid phone number on the order, a synchronous Graph error 131026 (message undeliverable) on the first message, or a failed-delivery webhook with that code when no other message to the customer was delivered.
* Every other failure is classified (network, authentication, invalid credentials/IDs, rate limit, template, other) and written to the order notes. The order stays Order Pending and On hold; temporary network and rate-limit errors are retried automatically (rate limits honour Retry-After); the rest need an administrator to fix the cause and press Resend.
* If the order details are accepted but the confirmation request fails, that is handled separately: only the confirmation is retried and the customer is never marked unreachable because of it.
* No delivery receipt after 2 hours (filter `ordercanon_delivery_check_delay`) is recorded as "delivery outcome unknown", never as unreachable.
* OrderCanon never cancels or approves an order on its own because of a send failure.

Limitations: error 131026 is also returned for reasons Meta does not distinguish (for example a user on an outdated app or who has not accepted WhatsApp's terms), so it is "reasonable evidence", not proof, of no account. Ambiguous codes such as 131049 / 130472 (Meta chose not to deliver) are deliberately treated as unknown. Delivery receipts can be delayed or missing (for example while the webhook endpoint is down), and "read" receipts depend on the customer's privacy settings. Template approval changes (rejected/paused) arrive on a different webhook field (message_template_status_update) that this version does not process; use the Test connection button to check template status.

== Setup ==

1. In Meta Business Manager create two approved UTILITY templates: (a) order details with the default variables {{1}} name, {{2}} store, {{3}} order number, {{4}} items with line prices, {{5}} subtotal/discount/delivery/total, {{6}} delivery address (the variable list is configurable); (b) confirmation with variable {{1}} order number and two Quick Reply buttons, button 1 "YES – Confirm Order", button 2 "NO – Cancel Order". Customer replies are answered inside WhatsApp's 24-hour window opened by their tap.
2. WooCommerce → OrderCanon: enter Phone number ID, permanent access token, App secret, both template names and the language.
3. In your Meta app → WhatsApp → Configuration, set the Callback URL and Verify token shown on the settings page and subscribe to the "messages" field.
4. Tick Enable.

== Changelog ==

= 1.0.0 =
* Initial release.
