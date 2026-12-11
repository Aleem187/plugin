=== OrderCanon – WhatsApp Order Confirmation for WooCommerce ===
Contributors: ula
Tags: woocommerce, whatsapp, order confirmation, cod, meta cloud api
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

Ask customers to confirm WooCommerce orders on WhatsApp and manage confirmation status from the Orders screen. By ULA (Ultimate Leverage Arts).

== Description ==

* Sends an approved WhatsApp template (Meta Cloud API) with Confirm / Cancel quick-reply buttons when an order reaches the statuses you choose.
* Webhook receives the customer's tap, verifies Meta's X-Hub-Signature-256, checks the sender matches the order phone, updates the order and replies.
* Orders list: "WhatsApp" status column, filter dropdown, bulk actions, per-order Send/Resend/Confirm/Cancel links; order screen meta box. Works with HPOS and legacy storage.
* Optional: change order status on confirm, cancel the order on customer cancel.

== Setup ==

1. In Meta Business Manager create a UTILITY template with three body variables ({{1}} first name, {{2}} order number, {{3}} total) and two Quick Reply buttons (Confirm, Cancel). Wait for approval.
2. WooCommerce → OrderCanon: enter Phone number ID, permanent access token, App secret, template name and language.
3. In your Meta app → WhatsApp → Configuration, set the Callback URL and Verify token shown on the settings page, and subscribe to the "messages" field.
4. Tick Enable and choose the trigger statuses.

== Changelog ==

= 1.0.0 =
* Initial release.
