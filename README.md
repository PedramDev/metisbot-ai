# MetisBot AI Connector

**English | فارسی | Français**

MetisBot AI Connector connects a WordPress/WooCommerce store to the MetisBot platform. It loads the MetisBot chat widget on the storefront and can securely send selected WooCommerce product changes from WordPress to MetisBot through signed, queued webhooks.

This repository is prepared for both **GitHub** and **WordPress.org SVN** publishing.

---

## English

### What this plugin does

MetisBot AI Connector is designed for store managers who want to connect their WooCommerce catalog to MetisBot without manually configuring WooCommerce webhooks.

The plugin can:

- Load the MetisBot chat widget on public pages.
- Connect the store to MetisBot with a pairing code or manual connection details.
- Send selected WooCommerce product changes from WordPress to MetisBot.
- Let the store manager choose which product changes should be sent.
- Queue product webhook events locally and retry them if the connection temporarily fails.
- Replace older pending updates for the same product with the latest update to avoid duplicate traffic.
- Send connector health information to MetisBot for easier support.
- Provide safe cron instructions for strict hosting environments.
- Support English, Persian, and French in the admin area.

### Main features

#### Chat widget loader

The plugin can load the MetisBot chat widget on the storefront using the configured MetisBot script URL and bot key. The widget can also be displayed with this shortcode:

```text
[metisbot_widget]
```

#### WooCommerce product webhooks

Product data is pushed from WordPress to MetisBot. For normal webhook delivery, MetisBot does not need to pull the same product back from WordPress.

Supported event groups include:

- New products
- Product details
- Deleted, trashed, or restored products
- Price changes
- Stock changes
- Variation changes
- Categories, tags, brands, and attributes
- Related, upsell, and cross-sell products

The store manager can turn these event groups on or off from the plugin settings.

#### Queue, retry, and duplicate reduction

Webhook events are saved in local WordPress tables before delivery. If the same product changes several times before the queued event is sent, the older pending event is replaced with the latest one. This reduces unnecessary requests and keeps MetisBot focused on the latest product state.

#### Secure signed delivery

Private endpoints do not accept tokens in URLs. The connector uses headers and signed webhook delivery:

- `X-MetisBot-Key`
- `Authorization: Bearer ...`
- `X-MetisBot-Timestamp`
- `X-MetisBot-Signature`
- `X-MetisBot-Signature-V2` + `X-MetisBot-Nonce` + `X-MetisBot-Protocol` (protocol 2)
- `X-MetisBot-Webhook-Cursor`

Connector tokens should never be placed in query strings or public links.

#### Cron support for strict hosting

The plugin works with normal WP-Cron. For production stores, a real server cron is recommended. The included `cron-runner.php` file is CLI-only and returns `403 Forbidden` if opened from the web.

Recommended server cron:

```bash
*/5 * * * * php -q /path/to/wp-content/plugins/metisbot-ai-connector/cron-runner.php >/dev/null 2>&1
```

The plugin also includes a Cron Help screen in the WordPress admin area.

### Requirements

| Requirement | Version |
|---|---:|
| WordPress | 5.8 or later |
| PHP | 7.4 or later |
| WooCommerce | 7.4 or later |
| WooCommerce tested up to | 10.9.3 |

WooCommerce is required for product sync features. The chat widget can still be used on a WordPress site, but product features depend on WooCommerce.

### WooCommerce compatibility

The plugin declares compatibility with WooCommerce High-Performance Order Storage (HPOS / custom order tables). Product sync uses WooCommerce product APIs such as `wc_get_product()` instead of direct SQL against WooCommerce product or order tables.

### Installation for store managers

1. Go to **Plugins > Add New > Upload Plugin** in WordPress Admin.
2. Upload the MetisBot AI Connector ZIP file.
3. Activate the plugin.
4. Go to **Settings > MetisBot**.
5. Use the setup wizard and enter the pairing code from the MetisBot panel.
6. Review the Widget, WooCommerce, Webhooks, Health Check, Cron Help, and Language tabs.

---

## فارسی

### این افزونه چه کاری انجام می دهد؟

افزونه **MetisBot AI Connector** برای مدیران فروشگاه های وردپرسی ساخته شده است تا بتوانند فروشگاه WooCommerce خود را بدون تنظیم دستی وب هوک های ووکامرس به MetisBot متصل کنند.

این افزونه می تواند:

- ابزار چت MetisBot را در سایت نمایش دهد.
- فروشگاه را با کد اتصال یا اطلاعات اتصال دستی به MetisBot وصل کند.
- تغییرات انتخاب شده محصولات WooCommerce را از WordPress به MetisBot ارسال کند.
- به مدیر سایت اجازه دهد مشخص کند کدام تغییرات محصول ارسال شوند.
- وب هوک های محصول را در صف داخلی ذخیره کند و در صورت خطای موقت دوباره ارسال کند.
- اگر یک محصول چند بار قبل از ارسال تغییر کرد، فقط آخرین تغییر را ارسال کند تا درخواست اضافی ایجاد نشود.
- وضعیت سلامت اتصال را برای پشتیبانی بهتر به MetisBot ارسال کند.
- راهنمای Cron امن برای هاست های سخت گیرانه ارائه دهد.
- از زبان های انگلیسی، فارسی و فرانسه در بخش مدیریت پشتیبانی کند.

### قابلیت های اصلی

#### نمایش ابزار چت

افزونه می تواند ابزار چت MetisBot را با استفاده از آدرس اسکریپت و کلید ربات در سایت نمایش دهد. همچنین می توانید از این shortcode استفاده کنید:

```text
[metisbot_widget]
```

#### وب هوک محصولات WooCommerce

اطلاعات محصول از سمت WordPress به MetisBot ارسال می شود. در حالت عادی، MetisBot برای هر وب هوک نیاز ندارد دوباره همان محصول را از WordPress دریافت کند.

گروه رویدادهای قابل انتخاب:

- محصولات جدید
- اطلاعات اصلی محصول
- محصولات حذف شده، منتقل شده به زباله دان یا بازیابی شده
- تغییرات قیمت
- تغییرات موجودی
- تغییرات تنوع محصول
- دسته ها، برچسب ها، برندها و ویژگی ها
- محصولات مرتبط، upsell و cross-sell

مدیر سایت می تواند این موارد را از تنظیمات افزونه روشن یا خاموش کند.

#### صف داخلی، ارسال دوباره و جلوگیری از ارسال تکراری

رویدادهای وب هوک قبل از ارسال در جدول های داخلی WordPress ذخیره می شوند. اگر یک محصول چند بار قبل از ارسال تغییر کند، رویداد قبلی با آخرین وضعیت محصول جایگزین می شود. این کار تعداد درخواست های غیرضروری را کم می کند.

#### ارسال امن

Endpointهای خصوصی توکن را از داخل URL قبول نمی کنند. افزونه از header و امضای درخواست استفاده می کند:

- `X-MetisBot-Key`
- `Authorization: Bearer ...`
- `X-MetisBot-Timestamp`
- `X-MetisBot-Signature`
- `X-MetisBot-Signature-V2` + `X-MetisBot-Nonce` + `X-MetisBot-Protocol` (protocol 2)
- `X-MetisBot-Webhook-Cursor`

توکن اتصال نباید در query string، لینک عمومی یا screenshot قرار بگیرد.

#### پشتیبانی از Cron برای هاست های سخت گیرانه

افزونه با WP-Cron معمولی کار می کند. برای فروشگاه های واقعی و پرترافیک، بهتر است از server cron استفاده شود. فایل `cron-runner.php` فقط از CLI اجرا می شود و اگر از مرورگر باز شود، `403 Forbidden` برمی گرداند.

نمونه cron پیشنهادی:

```bash
*/5 * * * * php -q /path/to/wp-content/plugins/metisbot-ai-connector/cron-runner.php >/dev/null 2>&1
```

در پنل افزونه، بخش Cron Help هم برای مدیر سایت وجود دارد.

### نیازمندی ها

| مورد | نسخه |
|---|---:|
| WordPress | نسخه 5.8 یا بالاتر |
| PHP | نسخه 7.4 یا بالاتر |
| WooCommerce | نسخه 7.4 یا بالاتر |
| تست شده تا WooCommerce | 10.9.3 |

برای قابلیت های مربوط به محصول، WooCommerce لازم است. ابزار چت می تواند روی سایت WordPress فعال باشد، اما همگام سازی محصول به WooCommerce وابسته است.

### سازگاری با WooCommerce

افزونه با WooCommerce HPOS / custom order tables اعلام سازگاری می کند. برای محصولات از APIهای رسمی WooCommerce مثل `wc_get_product()` استفاده می شود و افزونه مستقیماً به جدول های سفارش یا محصول query نمی زند.

### نصب برای مدیر سایت

1. وارد WordPress Admin شوید.
2. از مسیر **Plugins > Add New > Upload Plugin** فایل ZIP افزونه را آپلود کنید.
3. افزونه را فعال کنید.
4. وارد **Settings > MetisBot** شوید.
5. کد اتصال را از پنل MetisBot وارد کنید.
6. تب های Widget، WooCommerce، Webhooks، Health Check، Cron Help و Language را بررسی کنید.

---

## Français

### À quoi sert cette extension ?

**MetisBot AI Connector** aide les responsables de boutique à connecter leur catalogue WooCommerce à MetisBot sans configurer manuellement les webhooks WooCommerce.

L’extension peut :

- Charger le widget de chat MetisBot sur le site.
- Connecter la boutique à MetisBot avec un code d’association ou des paramètres manuels.
- Envoyer à MetisBot les changements produits sélectionnés depuis WordPress.
- Permettre au responsable du site de choisir les types de changements à envoyer.
- Mettre les webhooks produits en file d’attente locale et les réessayer en cas d’échec temporaire.
- Remplacer les anciens événements en attente pour le même produit par le dernier changement.
- Envoyer des informations de santé du connecteur à MetisBot pour faciliter le support.
- Fournir des instructions Cron adaptées aux hébergements stricts.
- Prendre en charge l’anglais, le persan et le français dans l’administration.

### Fonctionnalités principales

#### Chargement du widget de chat

L’extension peut afficher le widget MetisBot sur le site en utilisant l’URL du script et la clé du bot configurées. Le widget peut aussi être affiché avec ce shortcode :

```text
[metisbot_widget]
```

#### Webhooks produits WooCommerce

Les données produits sont envoyées de WordPress vers MetisBot. Pour la livraison normale des webhooks, MetisBot n’a pas besoin de relire le même produit depuis WordPress.

Groupes d’événements disponibles :

- Nouveaux produits
- Détails du produit
- Produits supprimés, mis à la corbeille ou restaurés
- Changements de prix
- Changements de stock
- Changements de variations
- Catégories, étiquettes, marques et attributs
- Produits associés, upsell et cross-sell

Le responsable du site peut activer ou désactiver ces groupes depuis les réglages de l’extension.

#### File d’attente, relance et réduction des doublons

Les événements webhook sont enregistrés dans des tables locales WordPress avant l’envoi. Si le même produit change plusieurs fois avant l’envoi, l’ancien événement en attente est remplacé par le plus récent. Cela réduit les requêtes inutiles.

#### Livraison sécurisée

Les endpoints privés n’acceptent pas les tokens dans les URL. L’extension utilise des en-têtes et une signature de requête :

- `X-MetisBot-Key`
- `Authorization: Bearer ...`
- `X-MetisBot-Timestamp`
- `X-MetisBot-Signature`
- `X-MetisBot-Signature-V2` + `X-MetisBot-Nonce` + `X-MetisBot-Protocol` (protocol 2)
- `X-MetisBot-Webhook-Cursor`

Le token de connexion ne doit jamais être placé dans une query string, un lien public ou une capture d’écran.

#### Support Cron pour hébergements stricts

L’extension fonctionne avec WP-Cron. Pour une boutique en production, un vrai cron serveur est recommandé. Le fichier `cron-runner.php` est réservé à la CLI et retourne `403 Forbidden` s’il est ouvert depuis le web.

Exemple de cron recommandé :

```bash
*/5 * * * * php -q /path/to/wp-content/plugins/metisbot-ai-connector/cron-runner.php >/dev/null 2>&1
```

Un écran Cron Help est également disponible dans l’administration.

### Prérequis

| Élément | Version |
|---|---:|
| WordPress | 5.8 ou plus récent |
| PHP | 7.4 ou plus récent |
| WooCommerce | 7.4 ou plus récent |
| WooCommerce testé jusqu’à | 10.9.3 |

WooCommerce est requis pour les fonctions de synchronisation produit. Le widget de chat peut être utilisé sur un site WordPress, mais les fonctions produits dépendent de WooCommerce.

### Compatibilité WooCommerce

L’extension déclare sa compatibilité avec WooCommerce HPOS / custom order tables. La synchronisation produit utilise les APIs WooCommerce comme `wc_get_product()` au lieu de requêtes SQL directes sur les tables produits ou commandes.

### Installation pour le responsable du site

1. Ouvrez l’administration WordPress.
2. Allez dans **Plugins > Add New > Upload Plugin**.
3. Téléversez le fichier ZIP de MetisBot AI Connector.
4. Activez l’extension.
5. Ouvrez **Settings > MetisBot**.
6. Saisissez le code d’association depuis le panneau MetisBot.
7. Vérifiez les onglets Widget, WooCommerce, Webhooks, Health Check, Cron Help et Language.

---

## Repository structure

This repository follows the WordPress.org SVN-style layout:

```text
assets/
  banner-772x250.png
  banner-1544x500.png
  icon-128x128.png
  icon-256x256.png
  screenshot-1.png
  screenshot-2.png
  screenshot-3.png
  screenshot-4.png
  screenshot-5.png
  screenshot-6.png
  screenshot-7.png
  README-ASSETS.md

trunk/
  metisbot-ai.php
  readme.txt
  cron-runner.php
  uninstall.php
  includes/
  languages/
  license.txt
  index.php
  .htaccess

README-UPLOAD.md
README.md
```

The WordPress plugin source is inside `trunk/`. The repository root is prepared for GitHub documentation and WordPress.org SVN publishing.

To create an installable plugin ZIP, package the plugin files under a plugin folder such as:

```text
metisbot-ai-connector/
  metisbot-ai.php
  readme.txt
  includes/
  languages/
  ...
```

Do not upload the entire GitHub repository ZIP directly to WordPress unless it has been packaged as a plugin ZIP.

## WordPress.org assets

Public plugin listing images are stored in the root `assets/` directory. Replace the placeholder images with final branded images while keeping the same file names:

```text
assets/banner-772x250.png
assets/banner-1544x500.png
assets/icon-128x128.png
assets/icon-256x256.png
assets/screenshot-1.png
assets/screenshot-2.png
assets/screenshot-3.png
assets/screenshot-4.png
assets/screenshot-5.png
assets/screenshot-6.png
assets/screenshot-7.png
```

Recommended screenshots:

1. Setup wizard
2. Widget settings
3. WooCommerce connection
4. Webhook event selection
5. Health check and diagnostics
6. Cron help
7. Language selector

Do not include real connector tokens, customer domains, API keys, private URLs, or production data in screenshots.

## Development notes

There is no Composer or npm build step required for the plugin itself.

Basic PHP syntax checks:

```bash
php -l trunk/metisbot-ai.php
php -l trunk/includes/class-metisbot-ai-webhook-store.php
php -l trunk/cron-runner.php
php -l trunk/uninstall.php
```

Before release, check:

- Plugin header version
- `METISBOT_AI_CONNECTOR_VERSION`
- `trunk/readme.txt` stable tag
- Changelog entry
- Translation files
- Screenshots and assets
- No real tokens or customer data in screenshots/docs

## Release checklist

1. Update version in `trunk/metisbot-ai.php`.
2. Update `Stable tag` in `trunk/readme.txt`.
3. Update changelog and upgrade notice.
4. Run PHP syntax checks.
5. Replace placeholder assets if needed.
6. Package plugin ZIP from `trunk/` contents.
7. Commit GitHub changes.
8. Publish to WordPress.org SVN when ready.

## Privacy

When enabled, the plugin sends selected WooCommerce product information and connector health information to the MetisBot platform. The store manager can choose which product event groups are sent.

The connector token is kept private and is not sent in URLs.

## License

GPLv2 or later. See `trunk/license.txt`.
---

## Documentation / مستندات / Documentation

Extended documentation is available in the `docs/` folder:

- [Technical Documentation](docs/TECHNICAL.md)
- [Plugin Flow](docs/PLUGIN-FLOW.md)
- [Developer FAQ](docs/FAQ-DEVELOPER.md)
- [Site Manager FAQ](docs/FAQ-SITE-ADMIN.md)

