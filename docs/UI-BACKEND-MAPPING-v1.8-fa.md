# تطبیق UI نسخه 1.8 با منطق بک‌اند

## قاعده مؤثر

یک قابلیت فقط در وضعیت «فعال» نمایش داده می‌شود که تمام شروط زیر برقرار باشند:

1. قابلیت در entitlement پلن وجود داشته باشد.
2. `master_enabled` و policy اختصاصی قابلیت در پنل MetisBot فعال باشند.
3. کلید محلی متناظر در وردپرس فعال باشد.
4. `webhook_url` و `integration_token` معتبر و موجود باشند.
5. برای قابلیت‌های فروشگاهی، WooCommerce فعال باشد.

## نگاشت کنترل‌ها

| عنوان UI | Option داخلی | کنترل بک‌اند |
|---|---|---|
| همگام‌سازی خودکار | `webhook_enabled` | `master_enabled` + entitlement |
| محتوای وردپرس | `wordpress_sync_enabled` | `wordpress_content_enabled` |
| دسته‌ها و طبقه‌بندی‌های وردپرس | `wordpress_taxonomy_sync_enabled` | `wordpress_taxonomies_enabled` |
| همگام‌سازی محصولات | `woo_endpoint_enabled` | `woocommerce_products_enabled` |
| محصول جدید | `webhook_event_product_created` | `product_created_enabled` |
| تغییر مشخصات محصول | `webhook_event_product_updated` | `product_updated_enabled` |
| حذف یا بازیابی محصول | `webhook_event_product_deleted` | `product_deleted_enabled` |
| تغییر قیمت | `webhook_event_price_changed` | `price_changed_enabled` |
| تغییر موجودی | `webhook_event_stock_changed` | `stock_changed_enabled` |
| تغییر آدرس محصول | `webhook_event_product_url_changed` | `product_url_changed_enabled` |
| تنوع محصول | `webhook_event_variation_changed` | WooCommerce Pro + `variation_changed_enabled` |
| دسته، برند و ویژگی | `webhook_event_taxonomy_changed` | `taxonomy_changed_enabled` |
| محصولات مرتبط | `webhook_event_related_changed` | WooCommerce Pro + `related_changed_enabled` |

## نکته سازگاری

نام optionها عمداً تغییر نکرده‌اند تا ارتقا از نسخه 1.7 باعث از دست رفتن تنظیمات یا نیاز به Migration نشود. فقط عنوان و توضیح UI با رفتار واقعی backend هماهنگ شده است.
