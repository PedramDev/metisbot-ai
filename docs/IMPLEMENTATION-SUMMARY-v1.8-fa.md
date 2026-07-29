# خلاصه پیاده‌سازی MetisBot AI Connector 1.8.0

نسخه 1.8.0 لایه مدیریت افزونه را بازطراحی می‌کند و منطق Sync نسخه 1.7 را تغییر نمی‌دهد. قفل‌های پلن، policy پنل TopShippingAI، تنظیم محلی وردپرس و آمادگی ارسال امن همچنان authoritative هستند.

## تغییرات اصلی

- داشبورد جدید برای وضعیت اتصال، قابلیت‌های پلن، تعداد آیتم‌های در انتظار، موارد همگام‌نشده و آخرین ارتباط با پلتفرم.
- نمایش علت دقیق غیرفعال بودن هر قابلیت در چهار مرحله: پلن، پنل MetisBot، تنظیم وردپرس و ارسال امن.
- اصلاح عنوان گمراه‌کننده `Enable product endpoint` به «فعال‌سازی همگام‌سازی محصولات ووکامرس»؛ نام option داخلی برای سازگاری تغییر نکرده است.
- اصلاح مفهوم Webhook به «همگام‌سازی خودکار» در UI؛ نام فنی و قرارداد API در لایه داخلی حفظ شده است.
- جداسازی تنظیمات روزمره مدیر فروشگاه از Token، Endpoint، JSON خام، Cron و تنظیمات Worker.
- نمایش نام واقعی محصول، نوشته یا دسته در صف؛ شناسه فنی همچنان برای پشتیبانی قابل مشاهده است.
- ترجمه نام رویدادها و وضعیت‌های `pending`, `processing`, `failed`, `sent`, `synced`, `not_queued`, `dropped`.
- راهنمای داخل هر صفحه برای Pairing، انتخاب محتوا، رفتار Latest-Wins صف، Retry، Widget و Diagnostics.
- تأیید صریح قبل از تولید مجدد Integration Token.
- فایل CSS و JavaScript مدیریت جداگانه، Responsive و دارای RTL.

## چندزبانگی

- English، فارسی و Français پوشش کامل و هم‌تعداد کلید دارند.
- `load_plugin_textdomain()` اضافه شده است.
- فایل‌های POT/PO/MO از نو تولید شده‌اند.
- انتخاب دستی زبان افزونه حفظ شده و حالت Auto از Text Domain استاندارد وردپرس استفاده می‌کند.

## سازگاری بک‌اند

هیچ قرارداد Payload، نام event، endpoint، entitlement یا policy تغییر نکرده است. UI جدید همان کلیدهای موجود نسخه 1.7 را می‌خواند:

- `capabilities.wordpress_content`
- `capabilities.woocommerce_basic`
- `capabilities.woocommerce_pro`
- `remote_policy.master_enabled`
- `remote_policy.wordpress_content_enabled`
- `remote_policy.wordpress_taxonomies_enabled`
- `remote_policy.woocommerce_products_enabled`
- policy جداگانه هر event

بنابراین برای این بازطراحی Migration یا تغییر بک‌اند لازم نیست.
