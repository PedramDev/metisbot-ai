# Plugin Flow - MetisBot AI Connector

**Languages:** English | فارسی | Français  
**Audience:** Developers, technical support, and site administrators who need to understand the plugin behavior.

---

## English

### 1. Installation flow

```text
Site manager installs the plugin
  -> WordPress activates the plugin
  -> Plugin creates webhook queue and log tables
  -> Plugin registers cron/self-runner tasks
  -> Site manager connects the store to MetisBot
  -> Plugin starts loading the widget and reporting health
```

### 2. Connection flow

```text
Site manager enters connection details or pairing information
  -> Plugin stores the connector token securely in WordPress options
  -> Plugin tests the connection with MetisBot
  -> MetisBot backend maps the token to an IntegrationAccount and Bot
  -> Plugin status changes to connected
```

Important: the connector token should not be shared, placed in URLs, or shown in screenshots.

### 3. Widget flow

```text
Public page loads
  -> Plugin checks widget settings
  -> Plugin outputs MetisBot widget script
  -> Visitor opens chat
  -> Chat conversation continues on MetisBot platform
```

The widget can also be inserted manually with:

```text
[metisbot_widget]
```

### 4. Product webhook flow

```text
A WooCommerce product changes
  -> Plugin checks enabled webhook event groups
  -> Plugin builds the latest product payload
  -> Plugin stores/updates the event in the local queue
  -> Self-runner tries to send the event quickly
  -> WP-Cron or server cron retries if needed
  -> MetisBot backend verifies the signed request
  -> Backend upserts or deletes product data for the mapped bot
```

### 5. Duplicate reduction flow

```text
Product 125 changes
  -> Event is added to queue with dedupe_key = product:125
Product 125 changes again before delivery
  -> Existing pending row is replaced
  -> New event_cursor is assigned
Only the latest product state is delivered
```

### 6. Retry flow

```text
Webhook delivery fails
  -> Plugin writes a log row
  -> attempts count increases
  -> next retry time is calculated
  -> event remains in queue
  -> worker retries later
```

The event is not deleted just because the first request fails.

### 7. Health report flow

```text
Scheduled health event runs
  -> Plugin collects status data
  -> Plugin sends health payload to MetisBot
  -> Backend stores health/log data
  -> Admin dashboard can show connector status
```

Health data can include:

- Plugin version.
- WordPress version.
- WooCommerce version.
- PHP version.
- Queue status.
- Enabled webhook event groups.
- Cron status.
- Possible plugin conflict warnings.

### 8. Cron flow

Normal hosting:

```text
WP-Cron runs
  -> health report runs
  -> webhook worker runs
  -> cleanup runs
```

Strict hosting:

```text
Server cron executes cron-runner.php
  -> plugin worker runs
  -> wp_cron() runs
```

Recommended strict cron:

```bash
*/5 * * * * php -q /path/to/wp-content/plugins/metisbot-ai-connector/cron-runner.php >/dev/null 2>&1
```

### 9. Cleanup flow

```text
Cleanup task runs
  -> old webhook logs are deleted
  -> old sent queue rows are deleted
  -> pending/failed events are preserved as needed
```

Default retention: 30 days.

### 10. Admin troubleshooting flow

```text
Site manager opens plugin settings
  -> checks connection status
  -> checks health report
  -> checks webhook queue status
  -> checks cron help
  -> contacts support with diagnostic data if needed
```

---

## فارسی

### 1. روند نصب

```text
مدیر سایت افزونه را نصب می کند
  -> وردپرس افزونه را فعال می کند
  -> افزونه جدول های صف و لاگ وب هوک را می سازد
  -> افزونه cron و self-runner را آماده می کند
  -> مدیر سایت فروشگاه را به MetisBot وصل می کند
  -> ویجت و health report فعال می شوند
```

### 2. روند اتصال

```text
مدیر سایت اطلاعات اتصال یا کد اتصال را وارد می کند
  -> افزونه token اتصال را در تنظیمات وردپرس ذخیره می کند
  -> افزونه اتصال را با MetisBot تست می کند
  -> backend متیس بات token را به IntegrationAccount و Bot وصل می کند
  -> وضعیت افزونه Connected می شود
```

توکن نباید در URL، screenshot یا فایل عمومی دیده شود.

### 3. روند نمایش ویجت

```text
صفحه سایت باز می شود
  -> افزونه تنظیمات ویجت را بررسی می کند
  -> اسکریپت ویجت MetisBot لود می شود
  -> کاربر چت را باز می کند
  -> ادامه گفتگو در پلتفرم MetisBot انجام می شود
```

Shortcode:

```text
[metisbot_widget]
```

### 4. روند وب هوک محصول

```text
محصول ووکامرس تغییر می کند
  -> افزونه بررسی می کند این نوع تغییر فعال است یا نه
  -> افزونه payload کامل محصول را می سازد
  -> event در صف داخلی ذخیره یا جایگزین می شود
  -> self-runner تلاش می کند سریع آن را ارسال کند
  -> اگر لازم باشد WP-Cron یا server cron دوباره تلاش می کند
  -> backend امضای request را بررسی می کند
  -> محصول برای همان bot به روز رسانی یا حذف می شود
```

### 5. روند جلوگیری از ارسال تکراری

```text
محصول 125 تغییر می کند
  -> event با dedupe_key = product:125 وارد صف می شود
محصول 125 دوباره قبل از ارسال تغییر می کند
  -> همان row قبلی جایگزین می شود
  -> cursor جدید ساخته می شود
فقط آخرین وضعیت محصول ارسال می شود
```

### 6. روند تلاش مجدد

```text
ارسال وب هوک خطا می دهد
  -> لاگ ثبت می شود
  -> تعداد تلاش ها زیاد می شود
  -> زمان تلاش بعدی محاسبه می شود
  -> event داخل صف می ماند
  -> worker بعدا دوباره تلاش می کند
```

### 7. روند Health Report

```text
زمان health report می رسد
  -> افزونه وضعیت سایت و اتصال را جمع می کند
  -> payload به MetisBot ارسال می شود
  -> backend وضعیت را ذخیره می کند
  -> مدیر می تواند وضعیت اتصال را ببیند
```

### 8. روند Cron

هاست معمولی:

```text
WP-Cron اجرا می شود
  -> health report اجرا می شود
  -> worker وب هوک اجرا می شود
  -> cleanup اجرا می شود
```

هاست سخت گیرانه:

```text
server cron فایل cron-runner.php را اجرا می کند
  -> worker اختصاصی افزونه اجرا می شود
  -> wp_cron() هم اجرا می شود
```

### 9. روند پاک سازی

```text
cleanup اجرا می شود
  -> لاگ های قدیمی حذف می شوند
  -> eventهای sent قدیمی حذف می شوند
  -> eventهای pending و failed تا زمان لازم باقی می مانند
```

پیش فرض: 30 روز.

---

## Français

### 1. Installation

```text
Le gestionnaire installe le plugin
  -> WordPress active le plugin
  -> Le plugin crée les tables de queue et de logs
  -> Le plugin prépare le cron et le self-runner
  -> La boutique est connectée à MetisBot
  -> Le widget et le health report deviennent actifs
```

### 2. Connexion

```text
Le gestionnaire saisit les informations de connexion
  -> Le plugin stocke le token
  -> Le plugin teste la connexion
  -> Le backend MetisBot associe le token à une intégration et à un bot
  -> Le statut devient connecté
```

### 3. Widget

```text
Une page publique se charge
  -> Le plugin vérifie les réglages
  -> Le script du widget est chargé
  -> Le visiteur ouvre le chat
  -> La conversation continue sur MetisBot
```

Shortcode:

```text
[metisbot_widget]
```

### 4. Webhook produit

```text
Un produit WooCommerce change
  -> Le plugin vérifie les événements activés
  -> Le plugin construit le payload produit
  -> L’événement est stocké dans la queue locale
  -> Le self-runner tente l’envoi rapidement
  -> WP-Cron ou le cron serveur réessaie si nécessaire
  -> Le backend vérifie la signature
  -> Le produit est mis à jour ou supprimé côté MetisBot
```

### 5. Réduction des doublons

```text
Le produit 125 change
  -> Événement avec dedupe_key = product:125
Le produit 125 change encore avant livraison
  -> L’événement en attente est remplacé
  -> Un nouveau cursor est assigné
Seul le dernier état du produit est envoyé
```

### 6. Retry

```text
La livraison échoue
  -> Un log est écrit
  -> Le nombre de tentatives augmente
  -> Une prochaine tentative est planifiée
  -> L’événement reste dans la queue
```

### 7. Health report

```text
La tâche health démarre
  -> Le plugin collecte l’état de la boutique
  -> Le payload est envoyé à MetisBot
  -> Le backend stocke l’état
  -> L’admin peut voir le statut du connecteur
```

### 8. Cron

Hébergement standard:

```text
WP-Cron s’exécute
  -> health report
  -> worker webhook
  -> cleanup
```

Hébergement strict:

```text
Le cron serveur lance cron-runner.php
  -> worker du plugin
  -> wp_cron()
```

### 9. Nettoyage

```text
La tâche cleanup démarre
  -> anciens logs supprimés
  -> anciennes lignes envoyées supprimées
  -> événements pending/failed conservés si nécessaire
```
