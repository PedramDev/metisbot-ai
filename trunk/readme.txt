=== MetisBot AI Connector ===
Contributors: metisbot
Tags: chatbot, ai, support, woocommerce, products
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 7.4
WC tested up to: 10.9.3
Stable tag: 2.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add the MetisBot AI chat assistant to your site and keep its knowledge in sync with your posts, pages and WooCommerce products.

== Description ==

MetisBot AI Connector connects a WordPress site to the MetisBot platform. It can load the MetisBot chat widget on public pages and synchronize published WordPress content or WooCommerce catalog data through secure signed webhooks. Data synchronization is controlled by capabilities issued by the active MetisBot price plan; local WordPress settings cannot grant a capability that the platform has not issued.

The plugin is designed for WordPress site managers and WooCommerce store managers. Setup is completed with a pairing code from the MetisBot panel. The MetisBot platform address is fixed by the plugin and is not editable by site managers.

Main features:

* Chat widget loader for public pages.
* Setup wizard for connecting the site to MetisBot.
* Triple-gated synchronization of published WordPress posts, pages, public custom post types, and public taxonomies: active plan, MetisBot panel policy, and local WordPress switches. Password-protected posts are never sent.
* Readable content for the assistant: block-editor markup and shortcode tags are removed, and Elementor pages are read from their builder data.
* Optional WooCommerce product update webhooks when WooCommerce is active and the plan includes WooCommerce Basic.
* WooCommerce Basic sends simple and variable products with their attributes and variations; WooCommerce Pro adds related products.
* Server-issued capability lease with fail-closed behavior after expiry.
* Resumable initial synchronization in small batches with token-based locking.
* Manager-controlled event selection: new products, product details, price, stock, variations, categories/tags/brands/attributes, related products, and deleted/restored products.
* Latest-state local queue with retry: repeated changes to the same product, post, or taxonomy replace the queued payload instead of creating an unbounded event backlog.
* Queue and synchronization-state screens for queued, sending, failed, dropped, accepted, and never-queued objects.
* Stable object identity based on WordPress/WooCommerce IDs; permalink changes send the new canonical URL without creating duplicate knowledge objects.
* Self-runner and WP-Cron fallback for sending queued updates.
* Signed requests using HMAC headers. Tokens are not accepted in URLs.
* Operational status dashboard with verified connection state, queue health, bounded 24-hour runtime diagnostics, circuit-breaker state, and safe support report.
* Failed-delivery management with per-item and bulk manual retry that reuses the existing queue record instead of creating duplicate events.
* Circuit breaker for transient network, HTTP 408/429, and server 5xx failures with bounded cooldown and half-open recovery probes.
* Health check and diagnostic report for support.
* Cron help for cPanel, DirectAdmin, VPS, and PHP-only hosting panels (using WordPress core's wp-cron.php).
* Admin interface in the eight MetisBot languages: English, Persian, Arabic, German, French, Spanish, Dutch and Turkish. Persian and Arabic use a right-to-left layout.
* WooCommerce HPOS compatibility declaration when WooCommerce is installed.

== Installation ==

1. In WordPress Admin, go to Plugins > Add New > Upload Plugin.
2. Upload the plugin ZIP file and activate it. WooCommerce is optional unless you need product sync features.
3. Go to Settings > MetisBot.
4. Open Connection and enter the pairing code from the MetisBot panel.
5. Review Overview, WordPress Content, Products, Chat, Synchronization, and Diagnostics. On Persian WordPress administration screens, technical scheduling controls are intentionally kept out of the main navigation.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. WooCommerce is optional. The chat widget and basic WordPress connection can work without WooCommerce. WooCommerce is required only for product sync, variation sync, inventory/price sync, and order-related store features.

= Does the plugin put tokens in URLs? =

No. Private endpoints accept tokens only through the X-MetisBot-Key header or Authorization: Bearer header. Webhooks are signed before they are sent to MetisBot.

= Is the widget API key a secret? =

No. The widget API key is a public, non-privileged bot identifier because it is intentionally present in the public LoaderV3.js URL. It must never authorize privileged REST, webhook, pairing, or management operations. The integration token remains private and is sent only through authenticated headers/signatures.

= What should I allow in the Content-Security-Policy (CSP) header? =

The public page must allow the MetisBot loader origin in script-src. If the chat iframe is served from https://metisbot.ir, frame-src must allow https://metisbot.ir as well. If MetisBot later serves the iframe from another documented origin, that exact iframe origin must also be allowlisted. The remote chat service must permit the customer site through its own frame-ancestors policy; the WordPress plugin cannot override headers returned by the remote iframe service.

= What happens when a cache plugin stores an old widget configuration? =

When a saved Chat/Widget setting actually changes the rendered loader configuration, the plugin performs best-effort cache invalidation for WP Rocket, LiteSpeed Cache, W3 Total Cache, and WP Super Cache when their supported runtime APIs are available. The loader also carries anti-delay/anti-optimization attributes for common optimizers. A third-party cache purge failure does not roll back the already-saved MetisBot configuration.

= Can I choose which product changes are sent? =

Yes. In the Synchronization tab, the store manager can choose which events are sent, including price, stock, new products, deleted products, URL changes, variations, taxonomy changes, and related products. Each unavailable option shows why it is locked.

= What happens if the site cannot reach MetisBot for a short time? =

The plugin stores webhook events in a local queue and retries them. Repeated transient failures temporarily open a circuit breaker so the site does not keep hammering an unavailable platform. If an item reaches its automatic retry limit, it remains visible under Failed deliveries and can be retried manually after the underlying issue is fixed. If the same product changes several times before being sent, only the latest queued update is sent.

= What if WP-Cron is disabled? =

Use the Advanced tab. It shows server cron examples for cPanel, DirectAdmin, VPS, and PHP-only hosting panels.

= Is the plugin compatible with WooCommerce HPOS? =

Yes. The plugin declares compatibility with WooCommerce custom order tables. Product sync uses WooCommerce product APIs instead of querying order tables directly.

= What languages are available in the admin area? =

English, Persian, Arabic, German, French, Spanish, Dutch and Turkish, the same languages the MetisBot platform offers. By default the plugin follows the WordPress administration language; you can also choose a language in the Language tab. When the WordPress administration locale is Persian, the manager interface always uses Persian.

== External services ==

This plugin connects your site to the MetisBot platform at https://metisbot.ir, run by MetisBot. The platform runs the chat assistant and stores the knowledge it answers from, so the plugin does not work without it. Nothing is sent before an administrator enters a pairing code.

What is sent, and when:

* Pairing (once, when an administrator enters a pairing code): the code, the site address and REST address, and the plugin, WordPress, PHP and WooCommerce versions.
* Chat widget (on every public page while the widget is on): visitors' browsers load the widget from metisbot.ir with the assistant's public key. Messages that visitors type in the chat are sent to MetisBot.
* Content synchronization (only when the plan includes it and an administrator turns it on): the title, address, excerpt, text and categories/tags of published public posts, pages and public custom post types, sent when they are published, changed or removed. Password-protected posts are never sent.
* Product synchronization (WooCommerce only, when the plan includes it and an administrator turns it on): product name, description, SKU, price, stock, image addresses, categories, attributes, variations and related products.
* Order status (WooCommerce only, when the plan includes order tracking): MetisBot asks the site for an order's status after the customer's order number and email or phone number match. Addresses are never shared.
* Health reports and technical logs (every few minutes while connected): plugin, WordPress and PHP versions, check results and queue counts. Keys and tokens are removed before sending.

MetisBot terms of use: https://metisbot.ir/terms
MetisBot privacy policy: https://metisbot.ir/Home/Privacy

== Privacy ==

When enabled, the plugin sends connector health information to the MetisBot platform. When the active plan grants WordPress Content Sync, published WordPress content can be sent. When it grants WooCommerce capabilities and WooCommerce is active, selected product information can also be sent. The connector token is kept private and is not sent in URLs. Diagnostic reports remove private tokens and keys before export.

== Screenshots ==

1. Dashboard with connection, plan, queue, and unsynchronized-item summaries.
2. Connection page with pairing status and purchased capabilities.
3. WordPress and WooCommerce feature gates with exact lock reasons.
4. Synchronization queue with human-readable object, event, and status labels.
5. Chat widget settings with basic and advanced sections.
6. Diagnostics and safe support report.
7. Persian manager UI with simplified primary navigation and technical controls kept secondary.

== Changelog ==

= 2.3.0 =
* Connection security: requests to MetisBot (health reports, logs and webhooks) are signed with connector protocol 2: keys derived from the connection token (HKDF) and a one-time nonce per request, so a captured request cannot be replayed. The previous signature is sent as well until MetisBot confirms protocol 2, so the plugin keeps working with an older MetisBot server.
* WooCommerce: variation and attribute options are sent with their slugs as well as their names, so «Add to cart» in the MetisBot chat picks the right variation when attribute terms have Persian or other non-Latin names.
* WooCommerce: catalog visibility and backorders are sent for every product, the published children of a grouped product (at most 50), and the link and button text of an external product.
* Content sync: <style>, <script> and similar code, HTML comments and media embeds are no longer learned as text. Page-builder template types (Elementor library, block templates and similar layouts) and the WooCommerce shop, cart, checkout and account pages are not sent; ones an earlier version sent are removed by the next full synchronization. Sites can adjust the list with the metisbot_ai_syncable_post_types filter.
* While MetisBot cannot be reached, queued changes wait without using up their attempts, only one test delivery is made when the pause is over, and changes that failed during the outage are queued again automatically after a delivery succeeds, so «Retry all failed» is no longer needed.
* Synchronization keeps running when the automatic health report cannot get through. On stores with Action Scheduler (for example on Hostinger) the report could not be scheduled at all, so the plan information ran out about 30 minutes after setup and product and content changes stopped silently. The report is now built and sent by its own WordPress cron event, every accepted delivery also renews the plan information, and changes made while it is out of date are still queued (for up to 7 days; after a longer break a full synchronization runs when MetisBot answers again).
* A job that Action Scheduler refuses is scheduled with WP-Cron instead of being lost.
* Diagnostics: «Automatic health reports» now shows when the last automatic report actually reached MetisBot, instead of only checking that a scheduler exists.
* Product text sent to MetisBot (descriptions, short descriptions, names, attributes, categories, tags, image texts, variations, grouped products, the external-product button and order items) no longer contains the code inside <script>, <style>, <noscript> and similar tags, so it cannot appear in chat answers.
* Titles and names are sent as plain text: post and page titles, category and tag names, product names, attribute names and options, and image texts. HTML entities such as &#8217; are decoded and tags are removed, so the knowledge page and chat answers show «Can't», not «Can&#8217;t».
* A post published together with its page-builder data in one request (REST API, importers, Elementor template imports, WP-CLI) is no longer learned without its text. Each post published in a request is built again when the request ends, after WordPress has saved its meta, and is queued again only if its text changed.

= 2.2.0 =
* Order status: the order card shows the Iran Post parcel code from Persian WooCommerce Shipping / Tapin (post_barcode) first, then the newest WooCommerce Shipment Tracking / Advanced Shipment Tracking entry, then the plain tracking fields. The carrier is sent too, so MetisBot can link an Iran Post code to tracking.post.ir.
* Order status: the expected delivery day is sent when a delivery-date plugin stores one on the order (Order Delivery Date Lite/Pro, Iconic Delivery Slots, Orderable, Coderockz Delivery & Pickup). Other sites can give it with the metisbot_ai_order_estimated_delivery filter (Y-m-d or a timestamp). No personal data is added.
* Complementary products: a product's WooCommerce cross-sells are now sent on WooCommerce Basic too (not only Pro), so the MetisBot chat can offer «often bought with this» after a visitor adds a product to the cart. A cross-sell change without Pro is sent as a product update. Related products and up-sells stay WooCommerce Pro.

= 2.1.3 =
* Order lookup: phone numbers are compared as national numbers. Persian and Arabic digits, spaces, dashes, a leading 00 and the leading zero are ignored, and a number matches with or without its country code (09123456789, +98 912 345 6789, 0098…, 98…), for Iranian and foreign numbers alike. The matched part must have at least 8 digits; there are still no partial or last-digits matches. Email and order-key checks are unchanged.

= 2.1.2 =
* Widget: the MetisBot loader tag now carries this store's WooCommerce Store API, cart and checkout addresses, so the chat's «Add to cart» can add a product straight to the visitor's cart. Only when WooCommerce is active; public URLs only, no keys.

= 2.1.1 =
* Order lookup: a mobile number now matches with or without the country code or leading zero (09121234567, +98 912 123 4567, 00989121234567), and Persian or Arabic digits count as digits. Used by MetisBot's order status in chat.

= 2.1.0 =
* WooCommerce: a variable product is sent with all its variations (price, sale price, stock, SKU, image and attribute values of each), so the MetisBot product catalog gets the whole product in one update. A variation change or deletion sends its parent product.
* WooCommerce: attributes say whether they are used for variations and whether they are visible; products say whether stock is managed.
* Variations and attributes no longer need the WooCommerce Pro plan; only related products do.

= 2.0.0 =
* Connection: pairing and signed requests follow the current MetisBot platform contract (pairing exchange, connector token, integration id header). Earlier versions can no longer pair.
* Fixed: on MySQL/MariaDB, logs, the initial synchronization and diagnostics were never saved, and queued updates were claimed but never sent.
* Content: pages and posts without categories are learned; password-protected posts are never sent and are removed when protected; block markup and shortcode tags are removed; Elementor pages are read from their builder data.
* Platform plan or subscription answers are shown as plan limits, not as authentication failures; a retried update is recognised as a duplicate.
* Clear pairing messages: pairing closed, wrong or used code, assistant not ready, too many attempts.
* Removed the manual connection key and the "regenerate token" switch: the platform issues the token at pairing.
* Removed cron-runner.php; PHP-only hosting panels can run WordPress core's wp-cron.php.
* Admin interface in eight languages: English, Persian, Arabic, German, French, Spanish, Dutch and Turkish.
= 1.9.8 =
* Fixed free-form log/diagnostic credential redaction so key/value forms such as token=..., api_key:..., password=..., secret=..., and authorization=... cannot survive sanitization.
* Removed durable database logging for unauthenticated REST token failures to prevent public request probing from becoming database write amplification; invalid credentials still fail closed with HTTP 401.
* Added deterministic regression coverage for free-form credential redaction and zero-write invalid-auth rejection.

= 1.9.7 =
* Moved all MetisBot-owned durable writes from wp_options/transients into site-prefixed metis_* tables for configuration, runtime state, locks, counters, queue, logs, and synchronization state.
* Added idempotent legacy migration guarded by legacy MetisBot table presence so stale wp_options data cannot resurrect after uninstall and fresh reinstall.
* Added WP Rocket nowprocket exclusion and best-effort page-cache invalidation for WP Rocket, LiteSpeed Cache, W3 Total Cache, and WP Super Cache when widget-rendering settings change.
* Documented the public/non-privileged widget key boundary and CSP/frame requirements for the remote chat iframe.
* Made settings, pairing credentials, platform capability/policy refresh, activation checkpoints, schema stamps, and control-plane option writes fail closed with durable read-back verification.
* Made Initial Sync resumable across scheduler loss, checkpoint write failure, completion-metadata failure, and process re-entry without duplicate continuation events.
* Added durable taxonomy fanout checkpoints with pagination recovery, scheduler-loss repair, corruption filtering, delete cleanup, and idempotent completion semantics.
* Queue scheduling now verifies Action Scheduler/WP-Cron persistence so enqueue and retry paths cannot report phantom queued/rescheduled work.
* Pairing no longer commits new credentials if transport circuit state cannot be durably reset; configuration and synchronization remain uncommitted.
* Added explicit admin failure notices for settings persistence, synchronization scheduling, required configuration persistence, and failed diagnostic-log deletion.
* Local log, worker-result, runtime diagnostics, circuit breaker, self-runner throttle, and legacy option-cleanup persistence failures are now observable instead of silently disappearing.
* Expanded deterministic regression coverage for durable configuration, scheduler recovery, Initial Sync, taxonomy fanout, control-plane persistence, observability persistence, and delete-option failure injection.

= 1.9.5 =
* Fail closed when webhook queue DB reads, claim writes, delivery commits, or cursor allocation fail instead of reporting empty/completed state.
* Prevent stale connection-local LAST_INSERT_ID values from being reused as event cursors after a failed atomic increment.
* Fail closed on durable sync-state upsert/transition DB errors so queue delivery state cannot silently outrun sync-state observability.
* Added deterministic DB I/O fault-injection state-machine coverage for cursor, claim, sync-state, delivery-commit, retry-commit, and retry reconciliation read failures.
* Quarantine queue rows when durable sync-state ownership cannot be created or transitioned; manual retries compensate back to failed rather than exposing orphan pending work.
* Bulk retry and cleanup now distinguish database errors from empty/successful work, and admin bulk retry surfaces persistence failures explicitly.
* Worker lock acquire/renew/release database failures are explicit `db-error` results rather than ordinary lock contention or successful completion.
* Runtime status now exposes database health instead of rendering DB read failures as an empty healthy queue.
* Corrupt authoritative queue metadata is quarantined before HTTP egress, and a still-identifiable sync-state owner is closed as failed instead of being stranded in `sending`.

= 1.9.4 =
* Expanded regression coverage and hardened remote payload, admin input, diagnostic redaction, and log secret boundaries.
* Hardened persisted capability/policy leases, upgrade checkpoints, REST date parsing, cron re-entry, WordPress/WooCommerce legacy payload boundaries, order customer proof, and hook-order contracts.
* Added no-store operational REST responses, bounded DLQ batch retry, Store/Connector entitlement-policy parity, Unicode/HMAC round-trip coverage, and real multi-process retry race tests.

= 1.9.3 =
* Added Runtime/File/Database version visibility and SHA-256 package-file integrity verification using a release manifest.
* The Persian manager UI now reports a simple re-upload/reinstall instruction when versions or packaged files do not match.
* Added build-integrity health/diagnostic data, database version checkpointing after the local schema is ready, and extensive regression tests for version/file mismatch scenarios.
* Expanded the regression program with JavaScript behavior tests, source/security invariants, coverage inventory, and package-manifest verification.

= 1.9.2 =
* Added comprehensive WordPress, WooCommerce, REST, queue, security, and real multi-process concurrency regression tests.
* Fixed webhook event cursor allocation race by using connection-local LAST_INSERT_ID(expr) semantics.


= 1.9.1 =
* Added a standalone CLI regression suite for the 1.9.x operational contracts, including platform-origin enforcement, circuit breaking, DLQ retry invariants, diagnostics bounds, and Persian admin coverage.
* Fixed runtime diagnostics so every transport operation contributes to 24-hour aggregate counters while only the 20 most recent latency samples are retained.
* Added a PowerShell 7 test runner for deterministic local validation without requiring a live WordPress or Production MetisBot environment.

= 1.9.0 =
* Split the built-in administration language catalog from the runtime connector class to keep future Persian UI work isolated from delivery logic.
* Added failed-delivery (DLQ-style) management with safe per-item and bulk manual retry on the existing queue rows.
* Added a lightweight circuit breaker for transient MetisBot transport failures with exponential cooldown, single half-open probes, and no tripping on 401/403 authentication failures.
* Added bounded 24-hour runtime diagnostics for worker runs, successful/terminal deliveries, interrupted-job recovery, manual retries, and platform request latency.
* Added evidence-based connection/authentication status and a simplified operational dashboard with actionable warnings.
* Locked every paired remote endpoint to HTTPS on the exact metisbot.ir host and removed editable delivery/log endpoint fields from the manager UI.
* Removed the legacy server_url option from the active connector contract; old saved values are discarded during activation/read.
* Moved platform transport, circuit breaking, and runtime diagnostics into small focused classes without rewriting the existing queue/runtime foundation.

= 1.8.3 =
* Fixed the MetisBot platform address to https://metisbot.ir and removed the editable server-address fields from Connection and Chat settings.
* Prevented pairing responses, old saved options, or manager form submissions from redirecting the connector to a different platform address.
* Made Persian WordPress administration authoritative for the plugin UI and replaced manager-facing English/technical jargon with clearer Persian wording.
* Simplified Persian primary navigation by keeping scheduling/language internals out of the store-manager path.
* Adapted MoboCore's presentation-only Iran date pattern so Persian administration timestamps render in Jalali date and Asia/Tehran time without changing runtime UTC data.
* Localized queue status, event fallbacks, log levels, diagnostic messages, and unknown technical messages shown to Persian managers.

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

= 2.3.0 =
Strongly recommended: synchronization no longer stops 30 minutes after setup on stores with Action Scheduler, requests use connector protocol 2, and «Add to cart» picks the right variation for non-Latin attribute names.

= 2.2.0 =
Recommended for order status in the MetisBot chat: Iran Post tracking codes and the expected delivery day on the order card. Cross-sells are sent on WooCommerce Basic for complementary products.

= 2.1.3 =
Recommended for order status in the MetisBot chat: a phone number matches whether or not the customer types the country code.

= 2.1.2 =
Required for «Add to cart» in the MetisBot chat widget on WooCommerce stores.

= 2.1.1 =
Recommended for order status in the MetisBot chat: mobile numbers match in every common form.

= 2.1.0 =
Required for the MetisBot product catalog: variable products are sent with their variations.

= 2.0.0 =
Required to connect to MetisBot. Fixes synchronization on MySQL/MariaDB and adds five admin languages. After updating, pair the site again with a new code from your MetisBot panel.

= 1.8.3 =
Recommended for Persian WordPress administration. The platform address is fixed to metisbot.ir, manager-facing configuration is simpler, and Persian dates/diagnostics are clearer.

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
