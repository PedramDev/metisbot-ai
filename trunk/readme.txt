=== MetisBot AI Connector ===
Contributors: metisbot
Tags: chatbot, woocommerce, ai, support, products
Requires at least: 5.8
Tested up to: 7.0
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 7.4
WC tested up to: 10.9.3
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WooCommerce to MetisBot, show the chat widget, and send selected product changes securely.

== Description ==

MetisBot AI Connector connects a WooCommerce store to the MetisBot platform. It can load the MetisBot chat widget on the storefront and send selected product changes to MetisBot by secure signed webhooks.

The plugin is designed for store managers. Setup can be completed with a pairing code from the MetisBot panel or by entering the connection details manually.

Main features:

* Chat widget loader for public pages.
* Setup wizard for connecting the store to MetisBot.
* WooCommerce product update webhooks.
* Manager-controlled event selection: new products, product details, price, stock, variations, categories/tags/brands/attributes, related products, and deleted/restored products.
* Local queue with retry, so product updates are not lost when a temporary connection issue occurs.
* Self-runner and WP-Cron fallback for sending queued updates.
* Signed requests using HMAC headers. Tokens are not accepted in URLs.
* Health check and diagnostic report for support.
* Cron help for cPanel, DirectAdmin, VPS, and PHP-only hosting panels.
* Admin interface in English, Persian, and French.
* WooCommerce HPOS compatibility declaration.

== Installation ==

1. In WordPress Admin, go to Plugins > Add New > Upload Plugin.
2. Upload the plugin ZIP file and activate it.
3. Go to Settings > MetisBot.
4. Use the Setup Wizard and enter the pairing code from the MetisBot panel.
5. Review Widget, WooCommerce, Webhooks, Health Check, Cron Help, and Language tabs.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

WooCommerce is required for product sync features. The chat widget can still be loaded on a WordPress site, but product features require WooCommerce.

= Does the plugin put tokens in URLs? =

No. Private endpoints accept tokens only through the X-MetisBot-Key header or Authorization: Bearer header. Webhooks are signed before they are sent to MetisBot.

= Can I choose which product changes are sent? =

Yes. In the Webhooks tab, the store manager can choose which events are sent, including price changes, stock changes, new products, deleted products, variations, taxonomy changes, and related products.

= What happens if the site cannot reach MetisBot for a short time? =

The plugin stores webhook events in a local queue and retries them. If the same product changes several times before being sent, only the latest queued update is sent.

= What if WP-Cron is disabled? =

Use the Cron Help tab. It shows server cron examples for cPanel, DirectAdmin, VPS, and PHP-only hosting panels.

= Is the plugin compatible with WooCommerce HPOS? =

Yes. The plugin declares compatibility with WooCommerce custom order tables. Product sync uses WooCommerce product APIs instead of querying order tables directly.

= What languages are available in the admin area? =

English, Persian, and French are available. The language can be set to automatic or selected manually in Settings > MetisBot > Language.

== Privacy ==

When enabled, the plugin sends selected WooCommerce product information and connector health information to the MetisBot platform. The connector token is kept private and is not sent in URLs. Diagnostic reports remove private tokens and keys before export.

== Screenshots ==

1. Setup wizard for connecting a WooCommerce store to MetisBot.
2. Widget settings for controlling the chat widget on the storefront.
3. WooCommerce connection settings and product sync status.
4. Webhook event selection for choosing which product changes are sent.
5. Health check and diagnostic report for support.
6. Cron help with safe server cron examples.
7. Language selector for English, Persian, and French admin text.

== Changelog ==

= 1.5.0 =
* Prepared plugin for WordPress.org submission.
* Added French admin language support.
* Updated manager-facing wording across the admin screens.
* Added complete readme.txt sections, FAQ, privacy note, and compatibility information.
* Added translation template and Persian/French translation files.

= 1.4.10 =
* Fixed missing cron callback methods.
* Replaced custom recurring 300-second cron schedule with single-event self-rescheduling for stricter hosting environments.

= 1.4.9 =
* Fixed webhook table creation on MySQL/MariaDB by renaming the cursor column to event_cursor.
* Fixed missing table installation callback.

= 1.4.8 =
* Hardened REST authentication by removing query-string tokens.
* Made the webhook worker endpoint POST-only.
* Made cron-runner.php CLI-only to prevent public web triggering.
* Added WooCommerce compatibility headers and declared HPOS/custom order table compatibility.
* Added directory-listing hardening files.

= 1.4.6 =
* Renamed visible plugin branding to MetisBot.
* Added selectable webhook event subscriptions for created, updated, deleted, price, stock, variation, taxonomy and related-product changes.
* Reports webhook subscriptions to the platform through health and webhook payloads.
* Uses object-level dedupe so repeated queued changes for the same product are replaced before delivery.

== Upgrade Notice ==

= 1.5.0 =
Recommended before WordPress.org submission. Adds French admin text and cleaner manager-facing wording.
