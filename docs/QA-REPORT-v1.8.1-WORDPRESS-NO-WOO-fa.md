# گزارش QA — WordPress بدون WooCommerce — نسخه 1.8.1

## آزمون‌های انجام‌شده

1. بررسی syntax همه فایل‌های PHP با PHP 8.4 انجام شد؛ هیچ خطای syntax وجود ندارد.
2. افزونه در محیط stub وردپرس بدون تعریف کلاس `WooCommerce` بارگذاری شد:
   - `wp_enqueue_scripts` ثبت شد.
   - شورت‌کد `metisbot_widget` ثبت شد.
   - هوک‌های `woocommerce_new_product`، `post_updated` مربوط به محصول، `updated_post_meta` مربوط به محصول و `update_option_woocommerce_permalinks` ثبت نشدند.
3. همان آزمون با WooCommerce فعال تکرار شد و تمام listenerهای محصول ثبت شدند.
4. اجرای مستقیم `enqueue_widget()` بدون WooCommerce آزمایش شد؛ اسکریپت زیر با موفقیت register و enqueue شد:
   - `Widget/download/LoaderV3.js?apiKey=...`
5. مسیرهای WordPress content و taxonomy عمومی مستقل باقی ماندند.

## نتیجه

رفتار مورد درخواست تأیید شد: نبود WooCommerce مانع نمایش چت‌بات نیست و runtime ووکامرس تا زمان فعال بودن واقعی WooCommerce dormant می‌ماند.
