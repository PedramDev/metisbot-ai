=== MetisBot AI Connector ===
Contributors: metisbot
Tags: chatbot, ai, support, woocommerce, products
Requires at least: 6.2
Tested up to: 7.0
Requires PHP: 7.4
WC requires at least: 7.4
WC tested up to: 10.9.3
Stable tag: 1.5.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Load the MetisBot chat widget on WordPress and optionally connect WooCommerce product data when WooCommerce is active.

== Description ==

MetisBot AI Connector connects a WordPress site to the MetisBot platform. It can load the MetisBot chat widget on public pages. When WooCommerce is active, it can also send selected product changes to MetisBot by secure signed webhooks.

The plugin is designed for WordPress site managers and WooCommerce store managers. Setup can be completed with a pairing code from the MetisBot panel or by entering the connection details manually.

Main features:

* Chat widget loader for public pages.
* Setup wizard for connecting the site to MetisBot.
* Optional WooCommerce product update webhooks when WooCommerce is active.
* Manager-controlled event selection: new products, product details, price, stock, variations, categories/tags/brands/attributes, related products, and deleted/restored products.
* Local queue with retry, so product updates are not lost when a temporary connection issue occurs.
* Self-runner and WP-Cron fallback for sending queued updates.
* Signed requests using HMAC headers. Tokens are not accepted in URLs.
* Health check and diagnostic report for support.
* Cron help for cPanel, DirectAdmin, VPS, and PHP-only hosting panels.
* Admin interface in English, Persian, and French.
* WooCommerce HPOS compatibility declaration when WooCommerce is installed.

== Installation ==

1. In WordPress Admin, go to Plugins > Add New > Upload Plugin.
2. Upload the plugin ZIP file and activate it. WooCommerce is optional unless you need product sync features.
3. Go to Settings > MetisBot.
4. Use the Setup Wizard and enter the pairing code from the MetisBot panel.
5. Review Widget, WooCommerce, Webhooks, Health Check, Cron Help, and Language tabs. The WooCommerce tab can be ignored on non-store sites.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. WooCommerce is optional. The chat widget and basic WordPress connection can work without WooCommerce. WooCommerce is required only for product sync, variation sync, inventory/price sync, and order-related store features.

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

When enabled, the plugin sends connector health information to the MetisBot platform. If WooCommerce sync is enabled and WooCommerce is active, selected product information can also be sent. The connector token is kept private and is not sent in URLs. Diagnostic reports remove private tokens and keys before export.

== Screenshots ==

1. Setup wizard for connecting a WordPress site or WooCommerce store to MetisBot.
2. Widget settings for controlling the chat widget on the storefront.
3. WooCommerce connection settings and product sync status.
4. Webhook event selection for choosing which product changes are sent.
5. Health check and diagnostic report for support.
6. Cron help with safe server cron examples.
7. Language selector for English, Persian, and French admin text.

== Changelog ==

= 1.5.2 =
* Kept nonce verification and posted settings parsing in the same admin request handler for stricter static analysis.
* Documented intentional no-cache behavior for real-time queue, webhook log, cleanup, and uninstall database operations.
* Cleared the remaining WordPress Plugin Check warnings reported after version 1.5.1.

= 1.5.1 =
* Hardened admin actions with nonce-first request handling and field-level sanitization.
* Reworked custom-table SQL to use identifier placeholders available in WordPress 6.2 and later.
* Removed files not permitted in WordPress.org plugin packages.
* Updated the CLI cron runner with direct-access protection and prefixed runtime variables.
* Added explicit widget loader versioning and removed the inline script example from the settings source.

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

= 1.5.2 =
Final Plugin Check cleanup for admin request verification and real-time queue database operations.

= 1.5.1 =
Security and WordPress.org packaging hardening. WordPress 6.2 or later is required.
