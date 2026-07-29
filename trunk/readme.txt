=== MetisBot AI Connector ===
Contributors: metisbot
Tags: chatbot, ai, support, woocommerce, products
Requires at least: 6.2
Tested up to: 7.0
Requires PHP: 7.4
WC requires at least: 7.4
WC tested up to: 10.9.3
Stable tag: 1.8.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Load the MetisBot chat widget and synchronize WordPress content or WooCommerce catalog data only when the active MetisBot plan includes the corresponding capability.

== Description ==

MetisBot AI Connector connects a WordPress site to the MetisBot platform. It can load the MetisBot chat widget on public pages and synchronize published WordPress content or WooCommerce catalog data through secure signed webhooks. Data synchronization is controlled by capabilities issued by the active MetisBot price plan; local WordPress settings cannot grant a capability that the platform has not issued.

The plugin is designed for WordPress site managers and WooCommerce store managers. Setup can be completed with a pairing code from the MetisBot panel or by entering the connection details manually.

Main features:

* Chat widget loader for public pages.
* Setup wizard for connecting the site to MetisBot.
* Triple-gated synchronization of published WordPress posts, pages, public custom post types, and public taxonomies: active plan, TopShippingAI panel policy, and local WordPress switches.
* Optional WooCommerce product update webhooks when WooCommerce is active and the plan includes WooCommerce Basic.
* WooCommerce Pro gating for variations, attributes, and product relations.
* Server-issued capability lease with fail-closed behavior after expiry.
* Resumable initial synchronization in small batches with token-based locking.
* Manager-controlled event selection: new products, product details, price, stock, variations, categories/tags/brands/attributes, related products, and deleted/restored products.
* Latest-state local queue with retry: repeated changes to the same product, post, or taxonomy replace the queued payload instead of creating an unbounded event backlog.
* Queue and synchronization-state screens for queued, sending, failed, dropped, accepted, and never-queued objects.
* Stable object identity based on WordPress/WooCommerce IDs; permalink changes send the new canonical URL without creating duplicate knowledge objects.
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
5. Review Dashboard, WordPress Content, Products, Chat Widget, Synchronization, Diagnostics, Advanced, and Language. Each locked feature shows whether the plan, MetisBot panel, WordPress setting, or secure delivery configuration is blocking it.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. WooCommerce is optional. The chat widget and basic WordPress connection can work without WooCommerce. WooCommerce is required only for product sync, variation sync, inventory/price sync, and order-related store features.

= Does the plugin put tokens in URLs? =

No. Private endpoints accept tokens only through the X-MetisBot-Key header or Authorization: Bearer header. Webhooks are signed before they are sent to MetisBot.

= Can I choose which product changes are sent? =

Yes. In the Synchronization tab, the store manager can choose which events are sent, including price, stock, new products, deleted products, URL changes, variations, taxonomy changes, and related products. Each unavailable option shows why it is locked.

= What happens if the site cannot reach MetisBot for a short time? =

The plugin stores webhook events in a local queue and retries them. If the same product changes several times before being sent, only the latest queued update is sent.

= What if WP-Cron is disabled? =

Use the Advanced tab. It shows server cron examples for cPanel, DirectAdmin, VPS, and PHP-only hosting panels.

= Is the plugin compatible with WooCommerce HPOS? =

Yes. The plugin declares compatibility with WooCommerce custom order tables. Product sync uses WooCommerce product APIs instead of querying order tables directly.

= What languages are available in the admin area? =

English, Persian, and French are available. The language can be set to automatic or selected manually in Settings > MetisBot > Language.

== Privacy ==

When enabled, the plugin sends connector health information to the MetisBot platform. When the active plan grants WordPress Content Sync, published WordPress content can be sent. When it grants WooCommerce capabilities and WooCommerce is active, selected product information can also be sent. The connector token is kept private and is not sent in URLs. Diagnostic reports remove private tokens and keys before export.

== Screenshots ==

1. Dashboard with connection, plan, queue, and unsynchronized-item summaries.
2. Connection page with pairing status and purchased capabilities.
3. WordPress and WooCommerce feature gates with exact lock reasons.
4. Synchronization queue with human-readable object, event, and status labels.
5. Chat widget settings with basic and advanced sections.
6. Diagnostics and safe support report.
7. Language selector for complete English, Persian, and French administration text.

== Changelog ==

= 1.8.2 =
* Kept the chat widget fully available on WordPress-only websites.
* Hid WooCommerce-only controls when WooCommerce is not active.
* Improved built-in translation fallback and administrator guidance.
* Added a resilient copy-to-clipboard fallback for older browsers.


= 1.8.1 =
* Kept the public chatbot loader and shortcode fully independent from WooCommerce.
* Registered product, variation, product-meta, and WooCommerce permalink listeners only when WooCommerce is actually active.
* Added runtime guards so direct or stale product callbacks stop safely when WooCommerce is unavailable.
* Prevented WooCommerce synchronization from becoming effective solely from plan and panel settings on a WordPress-only site.

= 1.8.0 =
* Added a store-manager dashboard with connection, plan, pending queue, unsynchronized-item, and last-contact summaries.
* Rebuilt the admin layout with responsive cards, clearer hierarchy, RTL support, mobile layouts, and accessible status badges.
* Added exact four-stage feature explanations: purchased plan, MetisBot panel policy, local WordPress selection, and secure delivery readiness.
* Renamed technical controls so WooCommerce and automatic data synchronization switches match their real backend behavior.
* Moved tokens, endpoints, raw policy JSON, queue internals, and cron details into protected advanced or diagnostic sections.
* Added human-readable product, post, taxonomy, event, and queue status labels while retaining technical IDs for support.
* Added manager-facing help on pairing, content selection, queue replacement, retries, widget loading, and diagnostics.
* Loaded the standard WordPress text domain and regenerated complete Persian and French PO/MO files while preserving the manual language selector.
* Added confirmation before integration-token regeneration and copy controls for technical connection values.
* Corrected the English WordPress tab label and translated health, log, status, and event output shown in the administration UI.

= 1.7.0 =
* Added authoritative connector panel policy in addition to price-plan entitlement and local WordPress settings.
* Added separate product create, update, price, stock, URL, variation, taxonomy, relation, and delete gates.
* Added WordPress and WooCommerce taxonomy create/update/delete webhooks with bounded affected-object fan-out.
* Added object-level latest-wins queue replacement for products, variations, WordPress content, and taxonomy terms.
* Made queue replacement atomic across concurrent WordPress requests and kept terminal failures out of automatic retry loops until a newer object state arrives.
* Compacted worker and health snapshots to prevent recursive queue-status growth while preserving central diagnostics.
* Added persistent synchronization-state tracking and lists for queued, sending, failed, dropped, accepted, and never-queued objects.
* Added resumable initial taxonomy synchronization.
* Added stable URL-change handling without using permalinks as object identity.
* Added platform-side object cursor checks and distributed locks so stale Hangfire jobs cannot overwrite newer product or content state.

= 1.6.0 =
* Added authoritative price-plan capabilities for WordPress content, WooCommerce Basic, WooCommerce Pro, and order tracking.
* Added plan-gated synchronization of published posts, pages, and public custom post types.
* Added resumable initial synchronization for WordPress content and WooCommerce products in bounded batches.
* Added fail-closed capability leases refreshed through pairing and health responses.
* Added token-based worker and initial-sync locks.
* Added platform drop handling for revoked or missing plan capabilities without retry storms.
* Fixed dotted event names such as product.updated being altered during sanitization.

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

= 1.8.2 =
Recommended for WordPress-only and mixed deployments. WooCommerce-only controls are hidden when unavailable, multilingual guidance is complete, and the chatbot remains independent from WooCommerce.

= 1.8.1 =
The chatbot remains available without WooCommerce while product listeners stay dormant until WooCommerce is active.

= 1.8.0 =
Recommended for all users. Replaces the technical administration screens with a multilingual store-manager dashboard while preserving the same plan-gated backend behavior.

= 1.5.2 =
Final Plugin Check cleanup for admin request verification and real-time queue database operations.

= 1.5.1 =
Security and WordPress.org packaging hardening. WordPress 6.2 or later is required.
