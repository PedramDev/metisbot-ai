# گزارش QA نسخه 1.8.0

## تست‌های انجام‌شده

- PHP lint تمام فایل‌های PHP: موفق.
- JavaScript syntax check با Node.js: موفق.
- اجرای Runtime Smoke برای ۹ صفحه مدیریت با محیط Stub وردپرس: موفق و بدون Fatal Error.
- Render صفحه‌های Dashboard، Connection، Widget، WordPress، WooCommerce، Synchronization، Diagnostics، Advanced و Language: موفق.
- شمارش کلیدهای ترجمه: ۲۹۱ کلید در هر سه زبان و بدون کلید مفقود.
- بارگذاری فایل MO با `gettext.GNUTranslations`: موفق برای `fa_IR` و `fr_FR`.
- بررسی تمام فراخوانی‌های `t()` و وجود کلید ترجمه: بدون مورد مفقود.
- بررسی بصری Dashboard فارسی در عرض ۱۴۴۰ پیکسل و RTL: موفق.
- بررسی ساختار ZIP و CRC تمام فایل‌ها: در مرحله بسته‌بندی اجرا شده است.

## مواردی که در این محیط اجرا نشده‌اند

- نصب واقعی در یک WordPress Production یا Staging.
- Pairing واقعی با TopShippingAI و دریافت policy زنده.
- اجرای واقعی WooCommerce hooks با کاتالوگ فروشگاه.
- تست موبایل داخل پوسته واقعی wp-admin؛ Responsive CSS در Preview و تحلیل DOM بررسی شده است.

قبل از Production پیشنهاد می‌شود ZIP روی Staging نصب و سناریوی Pairing، ایجاد محصول، تغییر Price/Stock و Queue Retry یک‌بار End-to-End اجرا شود.
