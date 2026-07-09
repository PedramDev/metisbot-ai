# Site Manager FAQ - MetisBot AI Connector

**Languages:** English | فارسی | Français

---

## English

### What does this plugin do?

It connects your WooCommerce store to MetisBot. It can show the MetisBot chat widget on your site and send selected product changes to MetisBot so the bot can stay updated.

### Do I need technical knowledge to use it?

Usually no. You need the connection details from your MetisBot account. After that, most settings can be managed from the plugin screen.

### What is the connector token?

It is a private key that connects your store to your MetisBot bot. Do not share it publicly and do not put it in screenshots.

### Will the plugin send all product changes?

Only the event types you enable. You can choose whether to send price changes, stock changes, new products, product details, variations, categories, related products, and more.

### Can I stop sending price changes?

Yes. Turn off the Price changes option in the Webhooks section.

### Can I stop sending stock changes?

Yes. Turn off the Stock changes option in the Webhooks section.

### Does the plugin slow down my store?

The plugin is designed to avoid unnecessary requests. Product events are placed in a local queue and repeated pending updates for the same product are replaced with the latest update.

### What happens if MetisBot is temporarily unavailable?

The plugin keeps the event in the queue and tries again later. You do not need to update the product manually again.

### What is Cron Help?

Cron Help explains how to make background tasks run reliably. On busy or production stores, a real server cron is recommended.

### Should I use server cron?

For production stores, yes. Ask your hosting provider or developer to add this command:

```bash
*/5 * * * * php -q /path/to/wp-content/plugins/metisbot-ai-connector/cron-runner.php >/dev/null 2>&1
```

### Is my token safe in the URL?

Tokens should not be placed in URLs. The plugin uses secure headers and signed requests.

### What languages are supported?

The current admin languages are:

- English
- Persian
- French

### Does it support WooCommerce?

Yes. WooCommerce is required for product webhook features.

### Does it support the latest WooCommerce storage changes?

The plugin is designed to work with WooCommerce product APIs and declares compatibility with HPOS. HPOS mainly affects orders, while this plugin currently focuses on products.

### What should I send to support if something is wrong?

Send:

- Plugin version.
- WordPress version.
- WooCommerce version.
- Connection status.
- Health or diagnostic report.
- Recent webhook status.

Do not send your connector token publicly.

---

## فارسی

### این افزونه چه کاری انجام می دهد؟

این افزونه فروشگاه ووکامرس شما را به MetisBot وصل می کند. می تواند ویجت چت را در سایت نمایش دهد و تغییرات انتخاب شده محصولات را برای MetisBot ارسال کند.

### برای استفاده از آن دانش فنی لازم است؟

معمولا نه. فقط اطلاعات اتصال را از حساب MetisBot خود وارد می کنید و بقیه تنظیمات از داخل صفحه افزونه انجام می شود.

### Connector Token چیست؟

یک کلید خصوصی برای اتصال فروشگاه شما به ربات MetisBot است. آن را عمومی نکنید و داخل screenshot نشان ندهید.

### آیا همه تغییرات محصولات ارسال می شود؟

نه. فقط مواردی ارسال می شوند که شما فعال کرده باشید. می توانید ارسال قیمت، موجودی، محصول جدید، اطلاعات محصول، variation، دسته ها و محصولات مرتبط را کنترل کنید.

### می توانم تغییر قیمت را ارسال نکنم؟

بله. در بخش Webhooks گزینه Price changes را خاموش کنید.

### می توانم تغییر موجودی را ارسال نکنم؟

بله. در بخش Webhooks گزینه Stock changes را خاموش کنید.

### آیا افزونه باعث کندی سایت می شود؟

افزونه طوری طراحی شده که درخواست اضافه ایجاد نکند. تغییرات محصول وارد صف می شوند و اگر یک محصول چند بار پشت سر هم تغییر کند، فقط آخرین وضعیت ارسال می شود.

### اگر MetisBot موقتا در دسترس نباشد چه می شود؟

event داخل صف می ماند و افزونه بعدا دوباره تلاش می کند.

### Cron Help چیست؟

راهنمای Cron توضیح می دهد چطور کارهای پشت صحنه افزونه به صورت مطمئن اجرا شوند. برای فروشگاه های جدی بهتر است server cron تنظیم شود.

### آیا باید server cron تنظیم کنم؟

برای سایت production بهتر است بله. این دستور باید توسط هاست یا برنامه نویس تنظیم شود:

```bash
*/5 * * * * php -q /path/to/wp-content/plugins/metisbot-ai-connector/cron-runner.php >/dev/null 2>&1
```

### آیا token داخل URL امن است؟

نه. token نباید داخل URL باشد. افزونه از header و request امضا شده استفاده می کند.

### چه زبان هایی پشتیبانی می شود؟

- انگلیسی
- فارسی
- فرانسه

### آیا ووکامرس لازم است؟

برای امکانات مربوط به محصول و وب هوک، بله. بدون ووکامرس، بخش های مربوط به محصول فعال نیستند.

### اگر مشکلی داشتم چه چیزی برای پشتیبانی بفرستم؟

- نسخه افزونه
- نسخه وردپرس
- نسخه ووکامرس
- وضعیت اتصال
- گزارش Health یا Diagnostic
- وضعیت آخرین وب هوک ها

توکن اتصال را عمومی ارسال نکنید.

---

## Français

### Que fait ce plugin ?

Il connecte votre boutique WooCommerce à MetisBot. Il peut afficher le widget de chat MetisBot et envoyer les changements de produits sélectionnés à MetisBot.

### Dois-je être développeur pour l’utiliser ?

Non dans la plupart des cas. Vous avez besoin des informations de connexion fournies par MetisBot, puis vous pouvez gérer les réglages depuis WordPress.

### Qu’est-ce que le connector token ?

C’est une clé privée qui connecte votre boutique à votre bot MetisBot. Ne la partagez pas publiquement et ne la montrez pas dans les captures d’écran.

### Le plugin envoie-t-il tous les changements produits ?

Non. Il envoie uniquement les types d’événements que vous activez.

### Puis-je désactiver les changements de prix ?

Oui. Désactivez l’option Price changes dans la section Webhooks.

### Puis-je désactiver les changements de stock ?

Oui. Désactivez l’option Stock changes dans la section Webhooks.

### Le plugin ralentit-il ma boutique ?

Le plugin est conçu pour limiter les requêtes inutiles. Les événements sont mis en queue et les changements répétés du même produit sont remplacés par le dernier état.

### Que se passe-t-il si MetisBot est temporairement indisponible ?

L’événement reste dans la queue et le plugin réessaie plus tard.

### Qu’est-ce que Cron Help ?

C’est une aide pour exécuter les tâches en arrière-plan de manière fiable. Pour une boutique en production, un cron serveur est recommandé.

### Dois-je utiliser un cron serveur ?

Pour une boutique en production, oui. Exemple:

```bash
*/5 * * * * php -q /path/to/wp-content/plugins/metisbot-ai-connector/cron-runner.php >/dev/null 2>&1
```

### Le token dans l’URL est-il sûr ?

Non. Le token ne doit pas être placé dans une URL. Le plugin utilise des headers et des requêtes signées.

### Quelles langues sont supportées ?

- English
- فارسی
- Français

### WooCommerce est-il requis ?

Oui pour les fonctions liées aux produits et aux webhooks.

### Que dois-je envoyer au support ?

- Version du plugin
- Version WordPress
- Version WooCommerce
- Statut de connexion
- Rapport Health ou Diagnostic
- Statut récent des webhooks

Ne partagez pas publiquement votre token.
