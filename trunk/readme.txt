=== MetisBot AI Connector ===
Contributors: metisbot
Tags: chatbot, ai, support, woocommerce, products
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 7.4
WC tested up to: 11.3.1
Stable tag: 2.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add the MetisBot AI chat assistant to your site and keep its knowledge in sync with your posts, pages and WooCommerce products.

== Description ==

MetisBot AI Connector connects a WordPress site to MetisBot, an AI customer-support service. The plugin loads the MetisBot chat widget on your public pages and keeps the assistant's knowledge up to date with your published content and, on WooCommerce stores, your product catalog and order status.

**A MetisBot account is required.** The assistant, its answers and the knowledge it learns from run on the MetisBot service (see External services below). Which data can be synchronized depends on the MetisBot plan of the connected account; the plugin itself has no locked or trial code.

Setup takes one step: create a WordPress connection in the MetisBot panel and enter its pairing code under Settings > MetisBot. Nothing is sent to MetisBot before you do this.

Main features:

* Chat widget on public pages; it can be left out of the cart, checkout and account pages.
* Setup wizard with a one-time pairing code; no keys to copy.
* Synchronization of published posts, pages, public custom post types and taxonomies. Password-protected posts are never sent. Block markup and shortcodes are removed, and Elementor pages are read from their builder data.
* WooCommerce: simple, variable, grouped and external products with prices, stock, attributes and variations; order status in the chat after the customer proves the order with its email or phone number.
* Multilingual sites (WPML, Polylang): the assistant answers from the visitor's language and links to that language's page. You choose whether it learns your posts and pages in all languages or only in some.
* You choose which product changes are sent: new products, details, price, stock, variations, taxonomies, related products and deletions.
* Reliable delivery: a local latest-state queue, retries with backoff, a circuit breaker for outages, failed-delivery management and resumable initial synchronization in small batches.
* Signed requests (HMAC with a one-time nonce). Tokens are never put in URLs.
* Status dashboard, health check and a support report with keys and tokens removed.
* WP-Cron fallback and server cron help for cPanel, DirectAdmin, VPS and PHP-only hosting.
* Admin interface in English, Persian, Arabic, German, French, Spanish, Dutch and Turkish; Persian and Arabic use a right-to-left layout.
* WooCommerce HPOS compatible.

== Installation ==

1. In WordPress Admin, go to Plugins > Add New, search for "MetisBot AI Connector", then install and activate it. You can also upload the plugin ZIP under Plugins > Add New > Upload Plugin.
2. In the MetisBot panel, create a WordPress connection for your site and copy its pairing code.
3. In WordPress, go to Settings > MetisBot > Connection and enter the pairing code.
4. Review the Chat, WordPress Content, Products and Synchronization tabs. WooCommerce is optional and needed only for product and order features.

== Frequently Asked Questions ==

= Do I need a MetisBot account? =

Yes. The plugin is the WordPress side of the MetisBot service and does nothing until it is paired with a MetisBot account.

= Do I need WooCommerce? =

No. The chat widget and content synchronization work without WooCommerce. WooCommerce is needed only for product synchronization and order status.

= Does the plugin put tokens in URLs? =

No. Private endpoints accept the connection token only in the X-MetisBot-Key or Authorization: Bearer header, and requests to MetisBot are signed.

= Is the widget API key a secret? =

No. The widget API key is a public, non-privileged bot identifier because it is part of the public widget script URL. It never authorizes REST, webhook, pairing or management operations; the connection token stays private.

= What should I allow in the Content-Security-Policy (CSP) header? =

Allow https://metisbot.ir in script-src (the widget loader) and in frame-src (the chat window). The MetisBot chat service allows your site through its own frame-ancestors policy; the plugin cannot change headers returned by the chat service.

= What happens when a cache plugin keeps an old widget configuration? =

When the widget on your pages changes (pairing to a bot, pairing again, a new bot key, turning the widget on or off, its load rules, or activating or deactivating the plugin), the plugin asks every page cache it finds to clear all pages: LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, Cache Enabler, SiteGround Speed Optimizer, Breeze, Nginx Helper, Hummingbird, WP-Optimize, Comet Cache, Swift Performance, Proxy Cache Purge, Autoptimize, Cloudflare (official plugin), Kinsta, WP Engine and Pantheon. On Hostinger, the Hostinger Tools plugin also clears the Hostinger CDN when LiteSpeed Cache clears its cache. A CDN or host cache that cannot be cleared from WordPress must be cleared in its own panel; after pairing the plugin shows how (Hostinger: hPanel, Websites, Manage site, Performance, CDN, Flush cache). The widget script URL also changes with each connection, so a browser never reuses the previous bot's script. Developers can clear other caches on the metisbot_ai_purge_page_cache action.

= What happens if the site cannot reach MetisBot for a while? =

Changes wait in a local queue and are sent when MetisBot can be reached again. If one object changes several times, only its latest state is sent. Items that fail permanently are listed under Failed deliveries and can be retried.

= What if WP-Cron is disabled? =

The Advanced tab shows server cron examples for common hosting panels.

= Which languages does the admin interface use? =

It follows the WordPress administration language (English, Persian, Arabic, German, French, Spanish, Dutch or Turkish). You can also pick a language in the Language tab.

== External services ==

This plugin connects your site to the MetisBot service at https://metisbot.ir, operated by MetisBot. The service runs the chat assistant and stores the knowledge it answers from, so the plugin does not work without it. Nothing is sent before an administrator enters a pairing code from the MetisBot panel; deactivating the plugin stops all requests.

What is sent, and when:

* Pairing (once, when an administrator enters a pairing code): the code, the site and REST API addresses, and the plugin, WordPress, PHP and WooCommerce versions.
* Chat widget (on public pages while the widget is on): visitors' browsers load the widget script and chat window from metisbot.ir with the assistant's public key; on WooCommerce stores the script tag also carries the store's public cart and checkout addresses. Messages that visitors type in the chat, and the usual technical request data of their browser (such as IP address and user agent), go to MetisBot.
* Content synchronization (only when the plan includes it and an administrator turns it on): the title, address, language (WPML and Polylang sites), excerpt, text, last-modified date and categories/tags of published public posts, pages and public custom post types, when they are published, changed or removed.
* Product synchronization (WooCommerce only, when the plan includes it and an administrator turns it on): product name, language (WPML and Polylang sites), descriptions, SKU, prices, stock, image addresses, categories, tags, attributes, variations and related products.
* Order status (WooCommerce only, when the plan includes order tracking): MetisBot asks your site for one order after the customer has given its order number and the matching billing email or phone number. Your site answers with the order number, status, date, items, total, payment method name, customer name, tracking code and expected delivery date. Addresses, emails and phone numbers are not sent.
* Health reports and technical logs (every few minutes while connected): plugin, WordPress, PHP and WooCommerce versions, the store currency, the active theme name, which of a known list of cache, optimization and security plugins are active (for example WP Rocket, LiteSpeed Cache, Wordfence), check results, queue counts and the last 20 entries of the plugin's own log. Keys and tokens are removed first.

MetisBot terms of use: https://metisbot.ir/terms
MetisBot privacy policy: https://metisbot.ir/Home/Privacy

== Privacy ==

Add a note to your site's privacy policy that the chat on your site is provided by MetisBot and that chat messages are processed by MetisBot. The plugin stores its settings, queue and logs in its own database tables (prefix metis_), which are removed when the plugin is deleted.

== Screenshots ==

1. Dashboard with connection, plan, queue, and unsynchronized-item summaries.
2. Connection page with pairing status and purchased capabilities.
3. WordPress and WooCommerce feature gates with exact lock reasons.
4. Synchronization queue with human-readable object, event, and status labels.
5. Chat widget settings with basic and advanced sections.
6. Diagnostics and safe support report.
7. Persian manager UI with simplified primary navigation and technical controls kept secondary.

== Changelog ==

= 2.6.0 =
* Multilingual sites (WPML and Polylang): the plugin now tells MetisBot the language of every post, page, product and category and which of them are translations of each other, so the chat answers from the visitor's language and shows one product once, with the link of that language.
* All languages are synchronized, whatever language the page or the background job runs in. When you add a language, switch one off or switch the multilingual plugin on or off, the site is synchronized again by itself, and content of a switched-off language leaves the assistant's knowledge.
* New setting on the WordPress content tab: learn posts and pages in all languages, or only in the ones you choose (your main language is always included). Fewer languages use less of your learning quota.
* The chat follows the language of the page, among the languages your bot has.
* Nothing changes on sites with one language.

= 2.5.0 =
* Contacts in MetisBot: when you switch it on in your MetisBot panel, a customer's page in MetisBot shows their last 10 WooCommerce orders (found by the customer's email or phone), each with a link to the order in your WooCommerce admin.
* Recognise logged-in customers: when you switch it on in your MetisBot panel, the chat knows which of your site's registered users is writing (signed by the plugin, so it cannot be faked). Pages with this information are never stored in page caches.

= 2.4.1 =
* Smart chat messages: the chat now knows whether a visitor is on the cart, the checkout or a product page, so the messages you set up in MetisBot appear on the right pages and never interrupt a checkout.

= 2.4.0 =
* Help center: your bot's help center articles can now be shown on your own site. Create the help page from the plugin's Chat widget tab (or put [metisbot_help] on any page); categories and articles get their own addresses on your domain, appear in the site's sitemap and open the chat with "Ask the bot". You write the articles in the MetisBot panel.

= 2.3.6 =
* Your pages never wait for the chat: the widget is added after the page has loaded, so a slow or unreachable chat service never slows your store down.

= 2.3.5 =
* Order status now also shows the parcel tracking code saved by Postex, COD24 (Iran Post and Tipax), Woosalam / Basalam and three small Iran Post tracking plugins.

= 2.3.4 =
* WooCommerce stock changes from orders, cancellations, refunds with restock and order edits now always reach MetisBot as a stock change, also when product or variation updates are switched off.
* When MetisBot asks the site to slow down (HTTP 429, for example during the first sync of a large store), the queue waits and retries without using up delivery attempts or pausing the connection.
* The first pairing now turns on the synchronization your plan includes (WordPress content, categories, WooCommerce products and automatic synchronization) and starts the first sync right away, with a notice listing what was turned on. Re-pairing never changes a choice you made, and every switch stays editable.
* Pages excluded from the widget now also match when the path is in Persian or another non-Latin script (typed in letters or copied encoded from the address bar, on every supported PHP version), and Latin letters match without regard to case, so /Private also excludes /private.
* Release packages are built only after the full test suite passes.
* Password-protected products no longer share their description with the chatbot.
* Permanently deleted or trashed products are reliably removed from the chatbot catalog, and a deleted variation no longer comes back.
* The first sync no longer repeats itself when a synchronization switch is turned off while it runs.
* Publishing a product no longer re-sends every product of its categories.
* After pairing again, deletions made while the site was disconnected are sent to the new connection.
* Deleting the plugin on a multisite network cleans every site.
* Security: the connection to MetisBot uses only connector protocol 2. The plugin never sends the older protocol 1 signature, and its REST routes no longer accept the paired token itself, only the key derived from it, so the token never has to leave the site.
* A queue entry that crashes the sync worker no longer takes the entries sent with it down; only that entry stops being retried.
* A Persian product address copied from the browser into "Excluded paths" now hides the widget on that product only (before, it was saved as /product and hid it on every product page).
* With "delete product" switched off, a trashed product is still marked as trashed in the chatbot catalog.
* After pairing again, events are sent right away even if the previous connection was asked to slow down.
* The order numbers MetisBot sends after a site restore keep growing, so product and page changes made after restoring a backup are no longer ignored as old.
* Pairing again keeps the widget and remote logging switches as you left them; only the first pairing turns them on.
* An order lookup with the number of a refund answers "not found" instead of a server error.
* Deactivating or deleting the plugin also removes its jobs from the WooCommerce Action Scheduler.
* No setup redirect after activating several plugins at once, from the network admin or with WP-CLI.
* The readme lists everything the health report sends.
* A site updated from an older version that was never paired keeps its synchronization switches as they are at its first pairing.

= 2.3.3 =
* After pairing to another bot, visitors could keep chatting with the previous bot for days, because cached pages still embedded the old widget. Pairing, a new bot key, turning the widget on or off, its load rules and activating or deactivating the plugin now clear the page caches of about twenty cache plugins and hosts (LiteSpeed Cache with Hostinger CDN, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, Cache Enabler, SiteGround, Breeze, Nginx Helper, Cloudflare, Kinsta, WP Engine and others).
* After pairing, a notice explains how to clear a CDN or host cache that WordPress cannot reach (with the Hostinger hPanel steps), in all eight admin languages.
* The widget script URL carries a connection revision, so a new connection never reuses a cached copy of the previous one.

= 2.3.2 =
* WooCommerce Basic: "Variation changes" is no longer locked behind Pro in the Synchronization tab, and attribute changes are sent on Basic. Only related products and up-sells need Pro.
* The synchronization queue names product category, tag and attribute value changes instead of showing a technical event name.

= 2.3.1 =
* WordPress.org readiness: readme rewritten for the plugin directory (external services, data sent, tested with WordPress 7.2); the full history moved to changelog.txt.
* Fresh install: activation no longer prints or logs a "table doesn't exist" database error while it creates the plugin tables.
* Plugin Check: database calls on the plugin's own tables carry their review notes on the right lines. No behaviour change.

= 2.3.0 =
* Requests to MetisBot use connector protocol 2: HKDF-derived keys and a one-time nonce per request, so a captured request cannot be replayed.
* WooCommerce: variation and attribute slugs, catalog visibility, backorders, grouped-product children and external-product links are sent.
* Content sync no longer learns script/style code, page-builder templates or WooCommerce system pages; titles and names are sent as plain text.
* Synchronization keeps running when the automatic health report cannot get through, and queued changes wait without using up attempts while MetisBot cannot be reached.

= 2.2.0 =
* Order status shows Iran Post and shipment-tracking codes and the expected delivery day; cross-sells are sent on WooCommerce Basic.

The complete history is in changelog.txt.

== Upgrade Notice ==

= 2.6.0 =
Recommended for WPML and Polylang sites: answers, links and products in the visitor's language. After the update such a site is synchronized once more. No change on sites with one language.

= 2.5.0 =
Adds WooCommerce orders and logged-in customer recognition for MetisBot contacts. Both stay off until you switch them on in your MetisBot panel.

= 2.4.1 =
Recommended for WooCommerce stores that use MetisBot smart messages: they find the right product and stay away from the checkout.

= 2.4.0 =
Adds the help center page: show your bot's help articles on your own domain.

= 2.3.6 =
Recommended for every site: your pages load at full speed even when the chat service cannot be reached.

= 2.3.5 =
Recommended for Iranian stores: the chatbot finds the parcel tracking code of more shipping plugins (Postex, COD24, Woosalam / Basalam).

= 2.3.4 =
Recommended for WooCommerce stores: stock sold through orders always reaches the chatbot, the first pairing starts the sync without extra clicks, and large first syncs no longer stall on the MetisBot rate limit.

= 2.3.3 =
Recommended: after pairing to another bot, cached pages and CDNs no longer keep showing the previous bot's widget.

= 2.3.2 =
Stores on WooCommerce Basic: variation changes are synchronized again. Clearer event names in the synchronization queue.

= 2.3.1 =
WordPress.org release. Fresh installs no longer log a database error on activation; no other behaviour change.

= 2.3.0 =
Strongly recommended: synchronization no longer stops 30 minutes after setup on stores with Action Scheduler, and requests use connector protocol 2.
