=== Ads Tracking Toolkit ===
Contributors: adamjohnson
Tags: woocommerce, meta conversions api, google ads, enhanced conversions, server-side tracking
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 1.0.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Server-side conversion tracking for Meta Conversions API and Google Ads Enhanced Conversions.

== Description ==

Moves WooCommerce conversion tracking server-side by sending events from WordPress to a
FastAPI event server that forwards them to Meta Conversions API and Google Ads Enhanced
Conversions.

Features:

* Server-side WooCommerce ViewContent, AddToCart, InitiateCheckout and Purchase events
* Deterministic `event_id` values shared with the browser Meta Pixel for deduplication
* Browser Meta Pixel and gtag base code with thin event script
* GA4 / GTM dataLayer purchase push and REST Purchase fallback
* Order-level purchase guard so each order is tracked once
* Admin dashboard and Event Log with per-platform delivery status
* Shared secret (`X-ATT-Secret`) or nonce protected REST endpoint

== Installation ==

1. Copy the `wp-plugin` folder to `wp-content/plugins/ads-tracking-toolkit`.
2. Activate **Ads Tracking Toolkit** in Plugins.
3. Configure the event server URL, shared secret, Meta Pixel ID and Google conversion ID
   under **Settings -> Ads Tracking**.
4. Deploy the FastAPI event server from the `event-server` directory and set the same
   shared secret in `EVENT_SERVER_SECRET`.

== Frequently Asked Questions ==

= Does this require WooCommerce? =

No. The Meta Pixel / gtag base code and REST endpoint work without WooCommerce; the
WooCommerce event hooks load only when WooCommerce is active.

= Will browser and server events be counted twice? =

No. Both use the same deterministic `event_id` (`purchase_{order_number}` for purchases),
so Meta deduplicates them, and the event server deduplicates repeated event IDs.

== Changelog ==

= 1.0.0 =
* Initial release.
