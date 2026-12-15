# Technical Documentation - MetisBot AI Connector

**Languages:** English | فارسی | Français  
**Audience:** Developers, maintainers, integrators, WordPress/WooCommerce engineers.

---

## English

### 1. Purpose

MetisBot AI Connector connects a WordPress/WooCommerce store to the MetisBot platform. Its main responsibilities are:

- Load the MetisBot storefront chat widget.
- Pair the WordPress store with a MetisBot bot/integration.
- Push selected WooCommerce product changes from WordPress to the MetisBot backend.
- Keep webhook delivery reliable with a local queue, retry handling, event cursor, duplicate reduction, and logs.
- Send connector health data to MetisBot so support and administrators can see the store connection status.

The current production direction is **WordPress to .NET push** for product webhook delivery. The .NET backend should not pull the same product back from WordPress during the normal webhook path.

### 2. Repository structure

```text
assets/
  banner-772x250.png
  banner-1544x500.png
  icon-128x128.png
  icon-256x256.png
  screenshot-*.png

trunk/
  metisbot-ai.php
  cron-runner.php
  uninstall.php
  readme.txt
  license.txt
  .htaccess
  index.php
  includes/
    class-metisbot-ai-webhook-store.php
    index.php
  languages/
    metisbot-ai.pot
    metisbot-ai-fa_IR.po
    metisbot-ai-fa_IR.mo
    metisbot-ai-fr_FR.po
    metisbot-ai-fr_FR.mo
    index.php

docs/
  TECHNICAL.md
  PLUGIN-FLOW.md
  FAQ-DEVELOPER.md
  FAQ-SITE-ADMIN.md
```

### 3. Main plugin files

#### `trunk/metisbot-ai.php`

Main plugin bootstrap file. It contains:

- Plugin headers for WordPress and WooCommerce.
- Constants.
- Activation/deactivation hooks.
- Admin settings screen.
- REST route registration.
- WooCommerce hook registration.
- Widget loader output.
- Health reporting.
- Cron/self runner wiring.
- Webhook event detection and enqueueing.

#### `trunk/includes/class-metisbot-ai-webhook-store.php`

Responsible for the local webhook queue and log tables:

- Installing/upgrading queue tables.
- Enqueueing webhook events.
- Replacing pending events for the same object.
- Reserving jobs for delivery.
- Marking events as sent or failed.
- Cleaning old logs and sent queue rows.
- Returning queue status for diagnostics.

#### `trunk/cron-runner.php`

A CLI-only runner for strict hosting environments. It should be executed by server cron and must not be exposed as a public URL.

### 4. WordPress tables created by the plugin

The plugin creates two custom tables.

#### Queue table

```text
wp_metisbot_ai_webhook_queue
```

Purpose: persistent local delivery queue for product webhook events.

Important columns:

- `id`: local queue row id.
- `event_cursor`: monotonic event cursor.
- `dedupe_key`: unique key used to replace older pending events for the same object.
- `event_name`: normalized event name, such as `product.updated`.
- `object_type`: usually `product` or `variation`.
- `object_id`: WooCommerce object id.
- `parent_id`: parent product id for variations when available.
- `status`: `pending`, `locked`, `sent`, `failed`, or similar internal status.
- `attempts`: delivery attempts count.
- `available_at_gmt`: next retry time.
- `locked_until_gmt`: temporary lock timeout.
- `payload`: full JSON payload to push to MetisBot.

#### Log table

```text
wp_metisbot_ai_webhook_logs
```

Purpose: operational logs for webhook delivery and queue behavior.

Important columns:

- `queue_id`
- `event_cursor`
- `event_name`
- `object_id`
- `level`
- `message`
- `http_status`
- `attempt`
- `context`
- `created_at_gmt`

Logs older than the configured retention period are cleaned automatically. Default retention is 30 days.

### 5. Product webhook model

The plugin does not rely on WooCommerce native webhooks as the primary path. Instead, it listens to WooCommerce and WordPress hooks, normalizes product changes, and pushes a signed payload to MetisBot.

Typical source hooks include:

```text
woocommerce_new_product
woocommerce_update_product
woocommerce_new_product_variation
woocommerce_update_product_variation
before_delete_post
wp_trash_post
untrashed_post
added_post_meta
updated_post_meta
deleted_post_meta
set_object_terms
```

The plugin maps raw changes into event groups that can be enabled or disabled by the site manager:

- New products
- Product details
- Deleted or restored products
- Price changes
- Stock changes
- Variation changes
- Categories, tags, brands, and attributes
- Related, upsell, and cross-sell products

### 6. Webhook payload direction

Normal product webhook flow:

```text
WooCommerce product changes
  -> MetisBot plugin maps the product
  -> MetisBot plugin stores event in local queue
  -> MetisBot plugin pushes full payload to .NET backend
  -> .NET backend verifies signature
  -> .NET backend identifies IntegrationAccount and Bot
  -> .NET backend upserts/deletes the local product data
```

The normal path is not:

```text
.NET backend receives webhook
  -> .NET backend calls WordPress to fetch the product again
```

Product pull endpoints remain only for initial sync, recovery, diagnostics, or future delta sync.

### 7. Dedupe and replacement strategy

The queue uses a `dedupe_key` based on the object being changed, for example:

```text
product:125
variation:884
```

If a product is updated multiple times before the pending event is delivered, the previous pending row is replaced with the newest payload and a newer cursor. This prevents unnecessary duplicate traffic and keeps MetisBot aligned with the latest product state.

### 8. Cursor and resume behavior

Every event gets an `event_cursor`. The cursor is included in:

- Local queue row.
- Webhook payload.
- Delivery headers.
- Log records.

The backend can use the cursor to detect repeated delivery attempts and keep webhook handling idempotent.

The plugin can resume delivery because events are stored locally before delivery. Failed delivery attempts stay in the queue until they are retried or marked failed after the configured attempt limit.

### 9. Security model

#### Token handling

Connector tokens must not be sent in query strings or public URLs.

Allowed authentication patterns:

```http
X-MetisBot-Key: CONNECTOR_TOKEN
```

or:

```http
Authorization: Bearer CONNECTOR_TOKEN
```

For webhook delivery to MetisBot, the plugin signs requests instead of placing the raw token in the payload.

#### Connector protocol 2 (#449)

The paired connector token is not used directly. HKDF-SHA256 (RFC 5869, no salt, 32 bytes) derives two keys from it:

- **inbound key** (info `metisbot-connector-v2 inbound`): signs every request the plugin sends to MetisBot;
- **outbound key** (info `metisbot-connector-v2 outbound`, 64 lowercase hex): what MetisBot sends as `X-MetisBot-Key` to a site on protocol 2.

A leaked outbound key cannot sign webhooks, and a signature reveals neither key.

The v2 signature is `v2=` + HMAC-SHA256(inbound key, canonical string), where the canonical string is:

```text
v2\n{METHOD}\n{path, lower case}\n{integration id, lower case}\n{unix timestamp}\n{nonce}\n{sha256(body) hex}
```

The nonce is 16 random bytes (32 lowercase hex), new for every request. MetisBot keeps each nonce for 21 minutes (the ±10 minute timestamp window, twice), so a captured request is accepted once, on its own endpoint only, also after a 429/503 answer.

Rollout:

- Until MetisBot answers a v2 request with `X-MetisBot-Protocol: 2`, the plugin also sends the protocol 1 signature (`sha256=` HMAC of `timestamp.body` with the token), so an older server keeps working. After that answer (stored as runtime state `platform_protocol`) it sends v2 only. A 401 clears that state.
- The pairing request says `connectorProtocol: 2`; MetisBot answers with the protocol it stored for the connection.
- MetisBot moves a connection to protocol 2 on a pairing by a v2 plugin or on the first valid v2 request. From then on it refuses v1-only requests and sends the outbound key instead of the token. Sites paired with an older plugin stay on protocol 1 until they update; a plugin paired with protocol 2 sends v2 only from the start.
- The plugin's REST routes accept the token itself (protocol 1, the site's own self-runner) or the outbound key.

The test vectors in `tests/suites/128-connector-protocol-v2.php` are the same as in the MetisBot WordPress regression suite.

#### Signed webhook headers

Typical headers:

```http
X-MetisBot-Timestamp: 1765200000
X-MetisBot-Protocol: 2
X-MetisBot-Nonce: 00112233445566778899aabbccddeeff
X-MetisBot-Signature-V2: v2=...
X-MetisBot-Signature: sha256=...   (only until MetisBot confirms protocol 2)
X-MetisBot-Integration-Id: 0b5e8f2a-9c1d-4e7f-8a6b-3c2d1e0f9a8b
X-MetisBot-Site: https://example.com
X-MetisBot-Plugin: 1.5.0
X-MetisBot-Webhook-Cursor: 123
```

The backend verifies:

- Timestamp freshness (±10 minutes).
- The v2 signature (or, for a connection still on protocol 1, the v1 signature).
- The nonce was not used before (after the signature verified).
- Integration status and bot mapping.
- Optional quota/plan limits.

#### Private REST endpoints

Private endpoints should require `X-MetisBot-Key` or `Authorization: Bearer`.

Examples:

```text
/wp-json/metisbot/v1/status
/wp-json/metisbot/v1/health
/wp-json/metisbot/v1/diagnostic
/wp-json/metisbot/v1/products
/wp-json/metisbot/v1/products/{id}
/wp-json/metisbot/v1/worker/run
/wp-json/metisbot/v1/webhooks/status
```

Tokens should not be accepted as `?token=...` or `?api_key=...`.

### 10. Cron and self runner

The plugin supports three execution paths:

1. Normal WP-Cron.
2. Self-runner kickout through local WordPress REST call.
3. Strict hosting CLI runner through `cron-runner.php`.

Recommended production cron:

```bash
*/5 * * * * php -q /path/to/wp-content/plugins/metisbot-ai-connector/cron-runner.php >/dev/null 2>&1
```

`cron-runner.php` is CLI-only. If opened through the browser, it returns `403 Forbidden`.

### 11. WooCommerce compatibility

The plugin uses WooCommerce product APIs such as `wc_get_product()` and product object methods. It should not directly query WooCommerce order storage tables.

The plugin declares HPOS compatibility for custom order tables. Since this connector currently focuses on products and not order sync, HPOS should not affect the normal product webhook path.

If WooCommerce introduces stable custom product tables in the future, the plugin should remain safer than direct SQL implementations because product data is read through WooCommerce APIs. Still, explicit compatibility testing should be done once that feature becomes generally available.

### 11a. Stock written by WooCommerce, and the MetisBot rate limit (2.3.4)

Measured in the local lab (WooCommerce 11.3.1, real Store API checkouts, fake MetisBot on loopback):

| Path | Hooks that fired | `_stock` meta hook | Reached MetisBot on 2.3.3 |
|---|---|---|---|
| Checkout, simple product | `woocommerce_update_product`, `woocommerce_product_set_stock`, `woocommerce_reduce_order_stock` | no (direct SQL) | as `product.updated`, only while "product updated" is on |
| Checkout, variation | `woocommerce_update_product_variation`, `woocommerce_variation_set_stock`, parent `woocommerce_update_product` | no (direct SQL) | as `product.variation_changed` / `product.updated`, only while those are on |
| Order cancelled (restock) | `woocommerce_variation_set_stock`, `woocommerce_restore_order_stock` | no | same as above |
| Refund with restock | `woocommerce_product_set_stock`, `woocommerce_restock_refunded_item` | no | same as above |
| Admin stock edit | `updated_post_meta _stock`, `woocommerce_product_set_stock`, `woocommerce_update_product` | yes | yes |

`wc_update_product_stock()` writes `_stock` with a direct SQL UPDATE in the data store, so `added/updated_post_meta` never sees an order. With "product updated" (or "variation changed") switched off, 2.3.3 sent nothing for a sale. 2.3.4 also listens to `woocommerce_product_set_stock` and `woocommerce_variation_set_stock` (they fire once per product or variation after every such write, so `woocommerce_reduce_order_stock` / `_restore_order_stock` add nothing) and queues `product.stock_changed`. A variation's stock change sends its parent under `product.stock_changed` instead of `product.variation_changed`, so it only needs the stock subscription. The queue is latest-wins per product and debounced, so an admin edit that fires all three hooks still sends one webhook.

MetisBot admits `woocommerce.webhooks.per.minute` per connection (one WooCommerce capacity unit is 30 a minute) and answers 429 `webhook_rate_limited` with Retry-After above it. 2.3.3 counted 429 as a transport failure: three in a row opened the platform circuit (health reports paused with it) and each throttled delivery used an attempt. 2.3.4: a 429 closes the circuit like any concrete answer; the job keeps its attempt; the whole queue waits for Retry-After (60 s without one, at most 15 minutes, state `webhook_platform_throttle_until`) and the worker claims nothing meanwhile.

**First pairing turns synchronization on (2.3.4, owner decision 15 Dec).** Before 2.3.4 `apply_remote_capabilities()` granted the plan but left
`wordpress_sync_enabled`, `wordpress_taxonomy_sync_enabled`, `woo_endpoint_enabled` and `webhook_enabled` at `0`, so the `start_initial_sync()` that
pairing calls marked every part done and sent nothing. Now `resolve_pairing_code()` calls `auto_enable_granted_sync_switches()` when the site was
never paired (`setup_completed` is not `1`) and the admin never saved a synchronization tab (`sync_settings_saved`, set by `save_settings` on the
`dashboard`, `wordpress`, `woocommerce` and `webhooks` tabs = `SYNC_SETTING_TABS`). It turns on each switch whose capability and connector policy
(including `master_enabled`) are granted, Woo only while WooCommerce is active, and `webhook_enabled` when any of them was turned on. It never turns
anything off. The redirect carries `auto_enabled=<parts>` and the notice lists them (`pairing_auto_enabled`, 8 languages); without parts it shows
the manual steps (`pairing_next_steps`) as before. Later plan refreshes keep the old rule: a plan grants, only the admin turns on.

### 11b. Widget cache after pairing (2.3.3)

The widget is a `<script>` tag in every public page: `{platform}/Widget/download/LoaderV3.js?apiKey=<bot key>&ver=<plugin version>-<revision>`.
A page cache or CDN that stored a page before a pairing keeps serving the previous bot's key until it expires
(Hostinger CDN: `Cache-Control: public, max-age=604800`, seven days).

- **When the plugin purges.** `persist_option_verified()` is the only writer of the connector options. After each durable write it compares
  `widget_embed_signature()` before and after: empty when no page embeds the widget (widget off or no key), otherwise a hash of the widget switch,
  bot key, integration id, load mode, page exclusions and optimizer attributes. A change calls `purge_widget_page_cache()` once per request.
  This covers pairing, pairing again, the widget tab, and any later write. `activate()` and `deactivate()` purge when the stored widget is on.
- **What it purges.** Every cache whose API is present (`function_exists` / `class_exists` / `has_action`), each call in its own `try`:
  LiteSpeed Cache (`litespeed_purge_all`), WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, Cache Enabler, SiteGround Optimizer, Breeze,
  Nginx Helper, Kinsta, WP Engine, Cloudflare (official plugin), Hummingbird, WP-Optimize, Comet Cache, Swift Performance, Pantheon,
  Proxy Cache Purge, Autoptimize; then the action `metisbot_ai_purge_page_cache` with the list of cache ids.
- **Hostinger.** Hostinger documents no PHP API for its CDN. Hostinger Tools 3.0.79+ purges the CDN through the Hostinger API when LiteSpeed Cache
  fires `litespeed_purged_all` (only on the Hostinger platform, `$_SERVER['H_PLATFORM']`), so `litespeed_purge_all` covers both there.
  Without LiteSpeed Cache the CDN cannot be cleared from PHP: after every successful pairing the admin shows a notice with the hPanel steps
  (Websites → Manage site → Performance → CDN → Flush cache; server cache: Cache Manager).
- **Loader revision.** `ver` is `VERSION-` plus the first 10 hex characters of `sha256(apiKey|integrationAccountId)`, so a new connection gets a
  new loader URL even with the same key. The key is already public in the same URL.
- **Server side (MetisBot, not this plugin).** A page that a CDN still serves with an old key keeps loading the old bot until the cache expires.
  The backend should refuse the widget key of a WordPress connection that a newer pairing replaced (the loader and widget session answer
  "this widget was replaced" instead of opening the old bot). This is a separate MetisBot change.

### 12. Internationalization

Text domain:

```text
metisbot-ai
```

Translation files:

```text
languages/metisbot-ai.pot
languages/metisbot-ai-fa_IR.po
languages/metisbot-ai-fa_IR.mo
languages/metisbot-ai-fr_FR.po
languages/metisbot-ai-fr_FR.mo
```

When adding new admin strings, wrap them with WordPress i18n functions such as:

```php
esc_html__( 'Text', 'metisbot-ai' );
esc_attr__( 'Text', 'metisbot-ai' );
```

### 13. Developer release checklist

Before release:

- Run PHP syntax checks.
- Confirm all `add_action` and `add_filter` callbacks exist.
- Confirm private endpoints reject requests without a token/header.
- Confirm `cron-runner.php` is CLI-only.
- Confirm queue tables install without reserved SQL keywords.
- Confirm no token is visible in URLs, logs, screenshots, or readme examples.
- Confirm `.pot`, `.po`, and `.mo` files are updated.
- Confirm `readme.txt` stable tag matches the plugin version.
- Confirm WordPress.org assets are not inside `trunk`.

---

## فارسی

### 1. هدف افزونه

MetisBot AI Connector فروشگاه وردپرس و ووکامرس را به پلتفرم MetisBot وصل می کند. وظیفه های اصلی افزونه این موارد هستند:

- نمایش ویجت چت MetisBot در سایت.
- اتصال فروشگاه به ربات یا integration داخل MetisBot.
- ارسال تغییرات انتخاب شده محصولات ووکامرس از وردپرس به backend متیس بات.
- نگهداری وب هوک ها در صف داخلی، تلاش مجدد، cursor، جلوگیری از ارسال تکراری و ثبت لاگ.
- ارسال وضعیت سلامت افزونه برای اینکه مدیر یا تیم پشتیبانی بتواند وضعیت اتصال را ببیند.

مسیر اصلی فعلی برای محصول ها این است:

```text
WordPress -> .NET
```

یعنی وقتی محصول تغییر می کند، خود وردپرس payload محصول را به .NET ارسال می کند. در مسیر عادی، .NET نباید دوباره همان محصول را از وردپرس دریافت کند.

### 2. ساختار اصلی فایل ها

```text
trunk/metisbot-ai.php
```

فایل اصلی افزونه است و این بخش ها را دارد:

- اطلاعات افزونه.
- hookهای فعال سازی و غیر فعال سازی.
- تنظیمات ادمین.
- REST endpointها.
- hookهای ووکامرس.
- لود ویجت.
- health report.
- cron و self runner.
- تشخیص تغییرات محصول و قرار دادن event در صف.

```text
trunk/includes/class-metisbot-ai-webhook-store.php
```

مسئول صف وب هوک و لاگ ها است:

- ساخت جدول ها.
- ذخیره eventها.
- جایگزین کردن event قبلی برای همان محصول.
- قفل کردن event هنگام ارسال.
- ثبت موفقیت یا شکست.
- پاک سازی لاگ های قدیمی.

```text
trunk/cron-runner.php
```

برای هاست های سخت گیرانه است و فقط از طریق CLI اجرا می شود.

### 3. جدول های افزونه

افزونه دو جدول می سازد:

```text
wp_metisbot_ai_webhook_queue
wp_metisbot_ai_webhook_logs
```

جدول queue برای نگهداری eventهایی است که باید به MetisBot ارسال شوند. جدول logs برای ثبت وضعیت ارسال، خطاها، کد HTTP و اطلاعات عیب یابی است.

نام ستون cursor به صورت `event_cursor` استفاده شده تا با کلمات حساس MySQL تداخل نداشته باشد.

### 4. مدل وب هوک اختصاصی

افزونه از Webhook داخلی ووکامرس به عنوان مسیر اصلی استفاده نمی کند. خودش روی تغییرات محصول گوش می دهد، payload را می سازد و به backend ارسال می کند.

گروه های event قابل انتخاب هستند:

- محصول جدید
- اطلاعات محصول
- حذف یا بازیابی محصول
- تغییر قیمت
- تغییر موجودی
- تغییر variation
- دسته، برچسب، برند و ویژگی ها
- محصولات مرتبط، upsell و cross sell

مدیر سایت می تواند هر کدام را روشن یا خاموش کند.

### 5. جلوگیری از ارسال تکراری

اگر محصولی در صف باشد و قبل از ارسال دوباره تغییر کند، event قبلی جایگزین می شود. مثلا اگر محصول 125 سه بار پشت سر هم تغییر کند، فقط آخرین وضعیت آن ارسال می شود.

این کار باعث می شود:

- درخواست های اضافی کم شود.
- فشار روی سایت مشتری کمتر شود.
- backend فقط آخرین وضعیت محصول را بگیرد.

### 6. امنیت

توکن نباید در URL باشد. این مدل ممنوع است:

```text
/wp-json/metisbot/v1/products?token=...
```

روش درست:

```http
X-MetisBot-Key: TOKEN
```

یا:

```http
Authorization: Bearer TOKEN
```

برای وب هوک های ارسالی هم افزونه request را امضا می کند و توکن خام را داخل payload نمی فرستد.

### 7. Cron

افزونه با WP-Cron کار می کند، اما برای سایت های واقعی بهتر است server cron تنظیم شود:

```bash
*/5 * * * * php -q /path/to/wp-content/plugins/metisbot-ai-connector/cron-runner.php >/dev/null 2>&1
```

فایل `cron-runner.php` فقط از خط فرمان اجرا می شود. اگر از مرورگر باز شود، 403 برمی گرداند.

### 8. سازگاری با ووکامرس

افزونه برای محصول ها از API خود ووکامرس استفاده می کند، نه query مستقیم به جدول ها. این برای سازگاری آینده بهتر است.

برای HPOS هم اعلام سازگاری شده است. چون افزونه فعلا سفارش ها را sync نمی کند و تمرکز آن روی محصول است، HPOS نباید مسیر اصلی افزونه را خراب کند.

### ۸الف. موجودی که خود ووکامرس می‌نویسد، و سقف ارسال MetisBot (۲.۳.۴)

در آزمایشگاه محلی (WooCommerce 11.3.1، خرید واقعی با Store API) ثابت شد که سفارش، لغو سفارش، استرداد با بازگشت موجودی و ویرایش سفارش، `_stock` را با SQL مستقیم می‌نویسند (`wc_update_product_stock`)، پس هیچ هوک `*_post_meta`ی اجرا نمی‌شود. فقط `woocommerce_product_set_stock` و `woocommerce_variation_set_stock` اجرا می‌شوند. در ۲.۳.۳ اگر «به‌روزرسانی محصول» (یا «تغییر متغیرها») خاموش بود، فروش هیچ پیامی به MetisBot نمی‌فرستاد. ۲.۳.۴ این دو هوک را هم گوش می‌دهد و `product.stock_changed` می‌فرستد؛ صف برای هر محصول فقط آخرین وضعیت را یک بار می‌فرستد.

MetisBot بالاتر از سقف دقیقه‌ای پلن پاسخ 429 می‌دهد. در ۲.۳.۳ سه پاسخ 429 پشت سر هم قطع‌کن (circuit breaker) را باز می‌کرد و هر بار یک تلاش ارسال مصرف می‌شد. در ۲.۳.۴ پاسخ 429 قطع‌کن را باز نمی‌کند، تلاشی مصرف نمی‌شود و کل صف تا پایان Retry-After صبر می‌کند (بی Retry-After شصت ثانیه، حداکثر ۱۵ دقیقه).

**اولین اتصال همگام‌سازی را روشن می‌کند (۲.۳.۴، تصمیم مالک ۱۵ دسامبر).** تا ۲.۳.۳ اتصال پلن را اعمال می‌کرد ولی کلیدهای همگام‌سازی محلی خاموش می‌ماندند و همگام‌سازی اولیه چیزی نمی‌فرستاد. حالا اگر سایت هیچ‌وقت متصل نشده باشد (`setup_completed`) و مدیر هیچ‌وقت بخش‌های داشبورد، محتوای وردپرس، ووکامرس یا همگام‌سازی را ذخیره نکرده باشد (`sync_settings_saved`)، اولین اتصال موفق دقیقاً همان کلیدهایی را روشن می‌کند که پلن و سیاست اتصال اجازه داده‌اند و همگام‌سازی اولیه را شروع می‌کند. اتصال دوباره انتخاب مدیر را تغییر نمی‌دهد، این کار هیچ کلیدی را خاموش نمی‌کند و همهٔ کلیدها قابل ویرایش می‌مانند. پیام بعد از اتصال به هشت زبان می‌گوید چه چیزهایی روشن شد.

### ۸ب. کش ویجت بعد از اتصال (۲.۳.۳)

ویجت یک تگ `<script>` در همهٔ صفحه‌هاست و کلید ربات در نشانی آن است. اگر کش صفحه یا CDN صفحه را قبل از اتصال ذخیره کرده باشد، تا پایان عمر کش ربات قبلی نمایش داده می‌شود (CDN هاستینگر: هفت روز).

- هر بار که تنظیمات افزونه ذخیره می‌شود (`persist_option_verified`) و آنچه صفحه‌ها نشان می‌دهند عوض شده باشد (اتصال به ربات دیگر، اتصال دوباره، کلید تازه، روشن یا خاموش کردن ویجت، قواعد بارگذاری، فعال یا غیرفعال کردن افزونه)، همهٔ کش‌های موجود پاک می‌شوند: LiteSpeed، WP Rocket، W3TC، WP Super Cache، WP Fastest Cache، Cache Enabler، SiteGround، Breeze، Nginx Helper، Kinsta، WP Engine، Cloudflare و چند مورد دیگر.
- هاستینگر: افزونهٔ Hostinger Tools (۳.۰.۷۹ به بعد) وقتی LiteSpeed کش را پاک می‌کند، CDN هاستینگر را هم پاک می‌کند. بدون LiteSpeed راهی از PHP نیست؛ بعد از هر اتصال پیامی مسیر hPanel را نشان می‌دهد (Websites ← Manage site ← Performance ← CDN ← Flush cache).
- نشانی اسکریپت ویجت با هر اتصال عوض می‌شود (`ver` = نسخه + خلاصهٔ کلید و شناسهٔ اتصال).
- سمت سرور (جدا از افزونه): MetisBot باید کلید ویجتِ اتصالی را که با اتصال تازه جایگزین شده رد کند تا صفحهٔ کش‌شده ربات قدیمی را باز نکند.

### 9. چند زبانه

افزونه این زبان ها را پشتیبانی می کند:

- انگلیسی
- فارسی
- فرانسه

فایل های ترجمه در پوشه `languages` هستند و text domain افزونه این است:

```text
metisbot-ai
```

### 10. چک لیست توسعه دهنده قبل از انتشار

- تست syntax همه فایل های PHP.
- بررسی اینکه همه callbackهای `add_action` و `add_filter` واقعا وجود دارند.
- بررسی اینکه endpointهای private بدون token جواب ندهند.
- بررسی اینکه token در URL یا screenshot دیده نشود.
- بررسی ساخت جدول ها روی MySQL/MariaDB.
- بررسی اجرای cron-runner فقط از CLI.
- بررسی به روز بودن فایل های ترجمه.
- بررسی هماهنگی نسخه افزونه با `Stable tag`.

---

## Français

### 1. Objectif

MetisBot AI Connector connecte une boutique WordPress/WooCommerce à la plateforme MetisBot. Le plugin permet de charger le widget de chat, de connecter la boutique à un bot MetisBot, et d’envoyer les changements de produits WooCommerce vers le backend MetisBot.

Le flux principal pour les produits est:

```text
WordPress -> .NET
```

Dans le flux normal, le backend .NET ne doit pas relire le même produit depuis WordPress après la réception du webhook. Le payload produit est envoyé directement par le plugin.

### 2. Fichiers principaux

```text
trunk/metisbot-ai.php
```

Fichier principal du plugin. Il contient les hooks WordPress, les routes REST, les réglages admin, le chargement du widget, les hooks WooCommerce, le health report et la logique de queue.

```text
trunk/includes/class-metisbot-ai-webhook-store.php
```

Gestion de la queue locale et des logs webhook.

```text
trunk/cron-runner.php
```

Runner CLI pour les hébergements stricts.

### 3. Tables créées

```text
wp_metisbot_ai_webhook_queue
wp_metisbot_ai_webhook_logs
```

La première table stocke les webhooks en attente. La seconde conserve les logs de livraison et de diagnostic.

### 4. Webhooks personnalisés

Le plugin n’utilise pas les webhooks natifs WooCommerce comme mécanisme principal. Il écoute les hooks WooCommerce/WordPress, normalise les changements, puis envoie un payload signé à MetisBot.

Groupes d’événements configurables:

- Nouveaux produits
- Détails produit
- Produits supprimés ou restaurés
- Prix
- Stock
- Variations
- Catégories, tags, marques et attributs
- Produits liés, upsell et cross-sell

### 5. Réduction des doublons

Si un produit est modifié plusieurs fois avant la livraison de l’événement en file d’attente, l’ancien événement en attente est remplacé par le plus récent. Cela réduit le trafic inutile et garde MetisBot aligné sur le dernier état du produit.

### 6. Sécurité

Les tokens ne doivent pas être placés dans les URLs. Les endpoints privés utilisent:

```http
X-MetisBot-Key: TOKEN
```

ou:

```http
Authorization: Bearer TOKEN
```

Les webhooks sortants sont signés avec HMAC.

### 7. Cron

Le plugin fonctionne avec WP-Cron. Pour les boutiques de production, un cron serveur est recommandé:

```bash
*/5 * * * * php -q /path/to/wp-content/plugins/metisbot-ai-connector/cron-runner.php >/dev/null 2>&1
```

`cron-runner.php` est uniquement CLI et retourne 403 s’il est appelé depuis le web.

### 8. Compatibilité WooCommerce

Le plugin utilise les APIs produit WooCommerce, comme `wc_get_product()`. Il ne dépend pas directement des tables de commandes. La compatibilité HPOS est déclarée.

### 9. Internationalisation

Langues actuelles:

- English
- فارسی
- Français

Text domain:

```text
metisbot-ai
```

### 10. Checklist développeur

- Vérifier la syntaxe PHP.
- Vérifier les callbacks WordPress.
- Vérifier les endpoints privés.
- Vérifier la création des tables.
- Vérifier le cron CLI.
- Mettre à jour les fichiers de traduction.
- Vérifier la version et le stable tag.
