# Developer FAQ - MetisBot AI Connector

**Languages:** English | فارسی | Français

---

## English

### Is the plugin using WooCommerce native webhooks?

Not as the primary delivery mechanism. The plugin implements its own webhook queue and delivery system so MetisBot can control payload format, signing, retries, deduplication, event selection, logs, and health reporting.

### Why is the normal product flow WordPress to .NET?

Because product data already exists in WordPress at the moment of change. Sending the full mapped payload avoids an extra backend-to-WordPress request and reduces load on the customer store.

### Are product REST endpoints still needed?

Yes, but not for the normal webhook path. They are useful for:

- Initial full sync.
- Manual recovery.
- Future delta sync.
- Diagnostics.
- Support investigations.

They should remain protected by header authentication.

### Does the webhook require a token?

Yes. The connector token identifies the integration. For outgoing webhooks, the raw token should not be sent in the payload. The request is signed with HMAC and the backend verifies the signature against known active integration tokens.

### How does the backend know which bot owns the webhook?

The backend matches the request signature to an active IntegrationAccount token. That account belongs to a user and is mapped to a bot. After verification, logs and product updates are stored against that bot/integration.

### Why should tokens not be sent in URLs?

URLs are commonly stored in access logs, reverse proxy logs, browser history, analytics, and referrer headers. Tokens must be sent through headers or used only for HMAC signing.

### How does dedupe work?

The queue uses a dedupe key such as `product:125` or `variation:884`. If another pending event for the same object exists, it is replaced with the newest payload and a newer `event_cursor`.

### What is `event_cursor` used for?

It gives each event an ordered local identifier. It helps with logs, support diagnostics, retry handling, and backend idempotency.

### What happens if delivery fails?

The event remains in the local queue. The plugin increases the attempt count, stores the failure log, calculates a new retry time, and tries again later through the worker.

### What happens if the site has WP-Cron disabled?

If a real server cron runs `cron-runner.php`, the plugin remains functional. If both WP-Cron and server cron are unavailable, queued webhook delivery and health reporting become unreliable.

### Is `cron-runner.php` safe?

It is designed to be CLI-only. If opened through a browser, it should return `403 Forbidden`.

### Which endpoints are private?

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

They should require `X-MetisBot-Key` or `Authorization: Bearer`.

### Is HPOS supported?

The plugin declares HPOS compatibility and does not directly query WooCommerce order tables. The current sync scope is products, so HPOS should not affect the main webhook flow.

### Why use custom tables?

Custom tables keep webhook queue and delivery logs separate from WordPress options/transients. This is more reliable for retry, locking, cleanup, and diagnostics.

### What should be tested before release?

- Activation without SQL errors.
- Queue table creation.
- Callback existence for all WordPress hooks.
- Private REST endpoint authentication.
- Webhook signature verification.
- Product update event.
- Product delete/trash/restore event.
- Price/stock disabled scenarios.
- Server cron execution.
- Translation loading.

---

## فارسی

### آیا افزونه از webhook داخلی ووکامرس استفاده می کند؟

نه به عنوان مسیر اصلی. افزونه سیستم وب هوک اختصاصی خودش را دارد تا payload، امضا، retry، dedupe، انتخاب eventها، لاگ و health report تحت کنترل خود MetisBot باشد.

### چرا مسیر محصول از وردپرس به .NET است؟

چون محصول همان لحظه داخل وردپرس وجود دارد. ارسال payload کامل از وردپرس باعث می شود .NET دوباره به سایت مشتری request نزند و فشار اضافی ایجاد نشود.

### endpointهای product هنوز لازم هستند؟

بله، ولی برای مسیر عادی وب هوک نیستند. کاربرد آن ها:

- initial full sync
- recovery دستی
- delta sync آینده
- diagnostic
- بررسی پشتیبانی

این endpointها باید با header امن شوند.

### وب هوک token لازم دارد؟

بله. token اتصال برای تشخیص integration لازم است. اما token خام نباید داخل payload ارسال شود. request با HMAC امضا می شود و backend آن را بررسی می کند.

### backend از کجا می فهمد وب هوک مربوط به کدام bot است؟

backend امضا را با tokenهای integrationهای فعال match می کند. بعد از پیدا شدن IntegrationAccount، مالک و Bot مربوطه مشخص می شود.

### چرا token نباید در URL باشد؟

چون URL در لاگ وب سرور، reverse proxy، browser history، analytics و referrer ممکن است ذخیره شود. token باید در header یا signature استفاده شود.

### dedupe چطور کار می کند؟

برای هر object یک dedupe key ساخته می شود، مثلا:

```text
product:125
variation:884
```

اگر event قبلی برای همان object هنوز pending باشد، با آخرین payload جایگزین می شود.

### `event_cursor` برای چیست؟

برای ترتیب، debug، retry، log و جلوگیری از پردازش تکراری سمت backend استفاده می شود.

### اگر ارسال وب هوک شکست بخورد چه می شود؟

event داخل queue می ماند، تعداد تلاش زیاد می شود، لاگ ثبت می شود و بعدا دوباره ارسال می شود.

### اگر WP-Cron خاموش باشد چه می شود؟

اگر server cron فایل `cron-runner.php` را اجرا کند، سیستم کار می کند. اگر WP-Cron و server cron هر دو نباشند، ارسال queue و health report قابل اعتماد نیست.

### آیا cron-runner امن است؟

بله، باید فقط از CLI اجرا شود. اگر از وب باز شود، باید 403 بدهد.

### endpointهای private کدامند؟

```text
/wp-json/metisbot/v1/status
/wp-json/metisbot/v1/health
/wp-json/metisbot/v1/diagnostic
/wp-json/metisbot/v1/products
/wp-json/metisbot/v1/products/{id}
/wp-json/metisbot/v1/worker/run
/wp-json/metisbot/v1/webhooks/status
```

همه باید token را از header بگیرند، نه از URL.

### HPOS پشتیبانی می شود؟

بله، افزونه اعلام سازگاری HPOS دارد و مستقیم به جدول سفارش ها query نمی زند. تمرکز فعلی sync روی محصول هاست.

### چرا جدول اختصاصی داریم؟

چون queue و log باید قابل اطمینان، قابل retry، قابل قفل گذاری و قابل پاک سازی باشند. options و transient برای این کار مناسب نیستند.

---

## Français

### Le plugin utilise-t-il les webhooks natifs WooCommerce ?

Pas comme mécanisme principal. Le plugin utilise son propre système de webhooks afin de contrôler le payload, la signature, les retries, la réduction des doublons, les logs et le health report.

### Pourquoi le flux produit est-il WordPress vers .NET ?

Le produit est déjà disponible dans WordPress au moment du changement. Envoyer le payload complet évite une requête supplémentaire du backend vers la boutique.

### Les endpoints produits sont-ils encore nécessaires ?

Oui, pour l’initial sync, la récupération, le futur delta sync, les diagnostics et le support. Ils doivent rester protégés par token/header.

### Un webhook nécessite-t-il un token ?

Oui. Le token identifie l’intégration. Pour les webhooks sortants, le token brut ne doit pas être envoyé dans le payload. La requête est signée avec HMAC.

### Comment le backend identifie-t-il le bot ?

Le backend vérifie la signature avec les tokens actifs. Une fois l’intégration trouvée, le bot associé est connu.

### Pourquoi ne pas mettre le token dans l’URL ?

Les URLs peuvent être stockées dans les logs serveur, proxy, historique navigateur et referrers. Le token doit être envoyé dans les headers ou utilisé pour la signature.

### Comment fonctionne la réduction des doublons ?

La queue utilise une clé comme `product:125`. Si un événement pending existe déjà pour ce produit, il est remplacé par le dernier payload.

### À quoi sert `event_cursor` ?

Il sert à l’ordre local des événements, aux logs, au retry et à l’idempotence côté backend.

### Que se passe-t-il en cas d’échec ?

L’événement reste dans la queue. Le plugin augmente le compteur de tentatives, écrit un log et réessaie plus tard.

### Que se passe-t-il si WP-Cron est désactivé ?

Si un cron serveur exécute `cron-runner.php`, le système reste fonctionnel. Sans WP-Cron ni cron serveur, la livraison devient peu fiable.

### `cron-runner.php` est-il sécurisé ?

Oui. Il est CLI-only et doit retourner 403 s’il est appelé depuis le web.

### HPOS est-il supporté ?

Oui. Le plugin déclare la compatibilité HPOS et ne lit pas directement les tables de commandes.
