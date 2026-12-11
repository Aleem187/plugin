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

* New storefront orders are placed On hold, then the customer gets two WhatsApp messages (Meta Cloud API): order details, then a confirmation question with YES / NO quick-reply buttons.
* Four confirmation states, stored as order meta separately from WooCommerce statuses: Order Confirmed, Order Pending, Order Declined, Couldn't Reach on WhatsApp.
* YES / NO updates the confirmation state and (configurable) the WooCommerce order status. Webhook verifies Meta's X-Hub-Signature-256 and that the sender matches the order phone.
* If the customer can't be reached on WhatsApp the order is marked "Couldn't Reach on WhatsApp" for manual handling in the dashboard. No email or admin WhatsApp alerts.
* Orders list: colour badges, confirmation-state filter, bulk and per-order actions, order meta box. Works with HPOS and legacy storage.

== Setup ==

1. In Meta Business Manager create two approved UTILITY templates: (a) order details with variables {{1}} name, {{2}} order number, {{3}} items, {{4}} total; (b) confirmation with variable {{1}} order number and two Quick Reply buttons, YES first and NO second.
2. WooCommerce → OrderCanon: enter Phone number ID, permanent access token, App secret, both template names and the language.
3. In your Meta app → WhatsApp → Configuration, set the Callback URL and Verify token shown on the settings page and subscribe to the "messages" field.
4. Tick Enable.

== Changelog ==

= 1.0.0 =
* Initial release.
