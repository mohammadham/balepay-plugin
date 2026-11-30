# بله‌پی (BalePay) v1.1.0 — نسخه آزاد و مستقل

یک افزونه ووکامرس کاملاً **خودمختار** برای پرداخت **کارت‌به‌کارت** و **کیف پول بله**، الهام‌گرفته از افزونه تجاری «بله پی» (rtl-theme.com / barsamweb.com) ولی بدون هیچ وابستگی به سرویس شخص ثالث.

## ویژگی‌ها

### 💳 کارت‌به‌کارت
- تعریف هر تعداد **کارت مقصد** با اعتبارسنجی Luhn و شبا mod-97
- انتخاب بصری کارت در صفحه چک‌اوت (Classic + Blocks)
- نمایش کامل شماره کارت، شبا، نام صاحب حساب و بانک
- **آپلود رسید اجباری یا اختیاری** با محدودیت نوع (JPEG/PNG/PDF) و حجم (۲MB) سمت سرور
- تشخیص MIME واقعی فایل با `finfo` (نه فقط پسوند)
- **آپلود مجدد رسید** توسط مشتری از صفحه مشاهده سفارش
- کد رهگیری / ۱۰ رقم آخر کارت مبدأ (اختیاری)

### 👛 کیف پول بله
- فرم ورود شماره موبایل + رمز دوم (PIN)
- اعتبارسنجی فرمت 09xxxxxxxxx سمت سرور
- ⚠️ در این نسخه آزاد، پردازش واقعی PIN انجام نمی‌شود؛ سفارش On-Hold می‌ماند تا مدیر تأیید کند

### ✅ تأیید و مدیریت
- **تأیید/رد دستی رسید** از پیشخوان با یادداشت مدیریتی
- **تأیید دسته‌جمعی** چند رسید همزمان
- تغییر خودکار وضعیت سفارش (`payment_complete` / `failed`)
- ارسال ایمیل ووکامرس به مشتری پس از تأیید/رد
- **اعتبارسنجی مجدد تراکنش** (Re-validation): تطبیق مبلغ، صحت کارت مقصد، مهلت زمانی
- **انقضای خودکار** پرداخت‌های معوق با WP-Cron
- **پاک‌سازی رسیدهای یتیم** (attachment حذف‌شده ولی رکورد مانده)

### 📊 گزارش‌گیری و داشبورد
- داشبورد خلاصه: مجموع دریافتی، در انتظار، کل تراکنش‌ها
- لیست تراکنش‌ها با فیلتر وضعیت + صفحه‌بندی
- روند ماهانه درآمد تأییدشده
- لاگ سیستم با چرخش خودکار فایل (۵۰۰KB max)

### 🔌 WooCommerce Blocks
- پشتیبانی کامل از Block Checkout برای هر دو گیت‌وی
- JS integration مجزا (`balepay-blocks.js`, `balepay-blocks-wallet.js`)

### 🗄️ HPOS
- سازگاری با High-Performance Order Storage (ووکامرس ۸+)

### 🔐 امنیت
- Nonce در تمام فرم‌ها (checkout، admin، re-upload)
- `current_user_can('manage_woocommerce')` برای عملیات مدیریتی
- Sanitize/Escape کامل خروجی‌ها
- آپلود خصوصی (`post_status = private`)
- الگوریتم Luhn برای کارت + mod-97 ISO/IEC 7064 برای شبا
- REST API با permission callback مناسب

### 🌐 رابط فارسی
- تاریخ شمسی (جلالی) با الگوریتم Kamalipour/jalaali-js
- ارقام فارسی در نمایش مبالغ
- قالب‌بندی عدد با جداکننده هزارگان
- CSS راست‌چین (RTL)

### 🪝 REST API داخلی

| Endpoint | Method | Auth | توضیح |
|---|---|---|---|
| `/wp-json/balepay/v1/transaction/{ref}` | GET | عمومی (محدود) | وضعیت تراکنش بر اساس شناسه پیگیری |
| `/wp-json/balepay/v1/receipt/verify` | POST | manage_woocommerce | تأیید/رد رسید |
| `/wp-json/balepay/v1/stats` | GET | manage_woocommerce | آمار کلی + روند ماهانه |
| `/wp-json/balepay/v1/cards` | GET | manage_woocommerce | فهرست کارت‌ها (ماسک‌شده) |

### ↩️ بازگشت وجه
- پشتیبانی از WC Refund API برای هر دو گیت‌وی
- ثبت یادداشت و تغییر وضعیت محلی

## نیازمندی‌ها
- WordPress ≥ 6.0
- PHP ≥ 7.4
- WooCommerce ≥ 5.0 (تست‌شده تا 9.x)

## نصب
1. پوشه `balepay-plugin` را داخل `wp-content/plugins/` قرار دهید.
2. افزونه را فعال کنید (جدول‌ها و CRON خودکار ساخته می‌شوند).
3. ووکامرس → پرداخت → «بله‌پی | کارت‌به‌کارت» و «بله‌پی | کیف پول بله» را فعال کنید.
4. از منوی «بله‌پی → کارت‌های مقصد» کارت‌های فروشگاه را اضافه کنید.
5. حداقل یک کارت فعال لازم است تا گیت‌وی کارت‌به‌کارت در چک‌اوت ظاهر شود.

## ساختار فایل‌ها
```
balepay.php                              ← بوت‌استرپ + HPOS + Blocks declaration
uninstall.php                            ← پاک‌سازی کامل (جدول‌ها، گزینه‌ها، پیوست‌ها، CRON)
README.md                                ← همین فایل
assets/
├── css/balepay.css                      ← RTL checkout
├── css/balepay-admin.css                ← پیشخوان
├── js/balepay.js                        ← Client-side validation
├── js/balepay-blocks.js                 ← Blocks C2C
└── js/balepay-blocks-wallet.js          ← Blocks Wallet
includes/
├── class-balepay-install.php            ← Schema v1.1 (UNIQUE key + indexes)
├── class-balepay-transactions.php       ← CRUD + revalidate + count_by_status
├── class-balepay-cards.php              ← Luhn + mod-97 Sheba + mask
├── class-balepay-log.php                ← File log + rotation
├── class-balepay-cron.php               ← Expiry + revalidation + orphan cleanup
├── class-balepay-helpers.php            ← Jalali + Persian digits + format_amount
├── class-balepay-rest-api.php           ← REST endpoints داخلی
├── gateways/
│   ├── class-balepay-gateway-wallet.php
│   └── class-balepay-gateway-cardtocard.php
├── admin/
│   └── class-balepay-admin-menu.php     ← Dashboard + Transactions + Cards + Logs + Bulk
└── frontend/
    └── class-balepay-frontend.php       ← Thank-you + view-order + re-upload form
```

## محدودیت‌های عمدی نسخه آزاد
- پردازش واقعی PIN/OTP کیف پول بله پیاده‌سازی نشده (نیازمند قرارداد رسمی با پلتفرم بله است).
- تأیید خودکار واریز از طریق SMS بانک وجود ندارد؛ مسیر فعلی «آپلود رسید + تأیید مدیر» است.
- بازگشت وجه واقعی به کارت مبدأ انجام نمی‌شود؛ فقط یادداشت و تغییر وضعیت محلی.

## Hook های قابل استفاده توسط توسعه‌دهندگان
- `balepay_loaded` — پس از بارگذاری کامل افزونه
- `balepay_refund_requested` — هنگام درخواست بازگشت وجه `(int $tx_id, float $amount, string $reason, WC_Order $order)`

## مجوز
GPL-2.0-or-later