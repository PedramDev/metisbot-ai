# MetisBot WordPress.org Assets

Listing images for the WordPress.org plugin page (slug `metisbot-ai`), approved 12 December 2026 for 2.3.2.
They are copied to the SVN `assets/` folder (not into `trunk/`) by `tools/Stage-WPOrgSvn.ps1 -IncludeAssets`.

## Languages

WordPress.org can show localized banners and screenshots: a locale suffix on the file name, full (`fa_IR`) or partial (`fa`).
See https://developer.wordpress.org/plugins/wordpress-org/plugin-assets/

- Files without a suffix are the default for every language: **English**.
- Files with `-fa_IR` are shown on the Persian directory (fa.wordpress.org): **Persian** banner and screenshots, sample Iranian store, prices in Toman.
- No `-rtl` banner. It would also be shown to Arabic and Hebrew visitors.
- The icon has no localized form, so the same icon is used for every language.

## Files

| File | What |
|---|---|
| `banner-772x250.png`, `banner-1544x500.png` | English banner (dark, mascot, sample chat with a product card) |
| `banner-772x250-fa_IR.png`, `banner-1544x500-fa_IR.png` | Persian banner, same design mirrored for RTL; sample chat about saffron, price «۴۸۰٬۰۰۰ تومان» |
| `icon-128x128.png`, `icon-256x256.png` | Mascot icon, all languages |
| `screenshot-1.png` … `screenshot-7.png` | English admin, demo store "Harbor Roast Coffee" (EUR) |
| `screenshot-1-fa_IR.png` … `screenshot-7-fa_IR.png` | Persian admin (fa_IR), demo store «خشکبار و زعفران آفتاب» (Toman) |

The screenshots are 1280x800 PNGs from the real plugin 2.3.2 admin on a throwaway local WordPress 7.1.5 + WooCommerce 11.3.1 site.
The plan is WooCommerce Basic. A local stand-in answered the MetisBot platform requests. No real account, token, key, domain or customer data is visible; the bot key shown in screenshot 5 is a dummy value.

## Screenshot captions (`trunk/readme.txt`)

1. Dashboard with connection, plan, queue, and unsynchronized-item summaries.
2. Connection page with pairing status and purchased capabilities.
3. WordPress and WooCommerce feature gates with exact lock reasons.
4. Synchronization queue with human-readable object, event, and status labels.
5. Chat widget settings with basic and advanced sections.
6. Diagnostics and safe support report.
7. Persian manager UI with simplified primary navigation and technical controls kept secondary.

Keep one `screenshot-N` file (and one `screenshot-N-fa_IR` file) per caption line, with the same numbering.

## Persian captions for translate.wordpress.org

Captions come from the readme. Persian visitors see Persian captions once the readme is translated into fa_IR on translate.wordpress.org (the plugin's readme project).
Suggested translations of the seven caption lines:

1. پیشخوان با خلاصه‌ی وضعیت اتصال، پلن، صف ارسال و موارد همگام‌نشده.
2. صفحه‌ی اتصال با وضعیت جفت‌سازی و قابلیت‌های خریداری‌شده.
3. دروازه‌های قابلیت وردپرس و ووکامرس با دلیل دقیق قفل بودن هر مورد.
4. صف همگام‌سازی با نام خوانای مورد، رویداد و وضعیت.
5. تنظیمات ابزارک گفتگو با بخش‌های پایه و پیشرفته.
6. عیب‌یابی و گزارش پشتیبانی امن.
7. رابط مدیریت فارسی با منوی اصلی ساده و تنظیمات فنی در بخش جداگانه.

## Sources and licences

- **Mascot and logo:** the MetisBot UiKit brand files (`metis-robot.png`, `mark-gradient.svg`), copied without changes.
- **Fonts in the banners:**
  - English text: Inter. Copyright 2016 The Inter Project Authors (https://github.com/rsms/inter), SIL Open Font License 1.1.
  - Persian text: Vazirmatn. Copyright 2015 The Vazirmatn Project Authors (https://github.com/rastikerdar/vazirmatn), SIL Open Font License 1.1.
  - Both font files and their OFL texts were copied from the MetisBot UiKit. The OFL allows the fonts to be used in images; the images do not embed or redistribute the font files.
- **How they were made:** the banners are HTML sources (`banner.html`, `banner-fa.html`), rendered headless at 1544x500 and again at half scale for 772x250. The icon source is `icon.html`.
- **Rebuilding:** the HTML sources, the brand copies and the screenshot-lab scripts (demo store seeds, platform stand-in, headless driver) are kept with the listing working files (`WPORG_ASSETS_PREVIEW/source/` in the MetisBot workspace), not in this repository.
