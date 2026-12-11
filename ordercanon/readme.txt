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

OrderCanon by ULA (Ultimate Leverage Arts) automates WooCommerce order confirmation through WhatsApp using the official Meta WhatsApp Business Cloud API.

New eligible orders (Cash on Delivery by default) are put On hold and the customer receives an order-details message plus a YES / NO confirmation request. Four confirmation states – Order Confirmed, Order Pending, Order Declined and Couldn't Reach on WhatsApp – are stored separately from WooCommerce statuses and shown as badges in the Orders list (HPOS and legacy storage).

See README.md in the repository for the full installation, Meta setup, webhook, template and testing guides.

== Installation ==

1. Upload and activate the plugin (WooCommerce required).
2. WooCommerce → OrderCanon → Settings: enter Phone Number ID, Business Account ID, Access Token, App Secret, template names.
3. Create the two approved Utility templates described in the README and configure the webhook URL shown under Diagnostics (subscribe to "messages").
4. Enable automation.

== Frequently Asked Questions ==

= Does it check whether a number has WhatsApp? =
No. Meta provides no reliable lookup. Orders are marked "Couldn't Reach on WhatsApp" only when delivery fails for reasons attributable to the recipient; other failures leave the order Pending / On hold.

= Does confirming mark an order as paid? =
Never. COD orders move to Processing unpaid; prepaid orders without recorded payment stay On hold.

== Changelog ==

= 1.0.0 =
* Initial release.
