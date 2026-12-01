# بله‌پی (BalePay) v1.2.0

![Version](https://img.shields.io/badge/version-1.2.0-blue.svg)
![WordPress](https://img.shields.io/badge/wordpress-%E2%89%A56.0-21759b?logo=wordpress&logoColor=white)
![PHP](https://img.shields.io/badge/php-%E2%89%A57.4-777BB4?logo=php&logoColor=white)
![WooCommerce](https://img.shields.io/badge/woocommerce-%E2%89%A55.0-96588A?logo=woocommerce&logoColor=white)
![License](https://img.shields.io/badge/license-GPL--2.0-green.svg)

یک افزونه **کاملاً خودمختار و بدون وابستگی به سرویس شخص ثالث** برای ووکامرس که دو روش پرداخت بومی ایران را یکجا پیاده می‌کند:

1. **👛 کیف پول الکترونیکی بله** — بر پایه API رسمی پیام‌رسان بله (`sendInvoice` / `createInvoiceLink` / `answerPreCheckoutQuery`)
2. **💳 کارت‌به‌کارت چند کارتی** — با تعریف نامحدود کارت مقصد، QR محلی، آپلود رسید و گردش تأیید/رد

> الهام‌گرفته از افزونه تجاری «بله پی» (rtl-theme.com) ولی کاملاً مستقل؛ هیچ درخواست بیرونی جز `tapi.bale.ai` انجام نمی‌شود.

---

## ✨ قابلیت‌ها در یک نگاه

| دسته | جزئیات |
|---|---|
| **درگاه کیف پول بله** | ارسال فاکتور رسمی، مدیریت `pre_checkout_query` با بودجه زمانی ۱۰ ثانیه‌ای، پردازش `successful_payment` از طریق وبهوک یا Long-Polling |
| **درگاه کارت‌به‌کارت** | هر تعداد کارت مقصد با اعتبارسنجی Luhn + شبا ISO 13616 (mod-97)، انتخاب بصری در چک‌اوت Classic و Blocks |
| **QR Code** | تولید محلی PNG با GD (بدون سرویس خارجی مثل qrserver.com) + هدرهای `nocache_headers()` |
| **آپلود رسید** | JPEG/PNG/PDF تا ۲MB، تشخیص MIME واقعی با `finfo`، آپلود مجدد توسط مشتری، دریافت رسید از ربات بله و ذخیره به‌عنوان پیوست ووکامرس (`wp_handle_sideload`) |
| **احراز خودکار** | ماژول اختیاری اتصال به Safir OTP برای تأیید SMS تراکنش‌های کارت‌به‌کارت |
| **تأیید و رد** | تک‌تکی، دسته‌جمعی، از پیشخوان یا REST API، با یادداشت مدیریتی و ایمیل خودکار به مشتری |
| **ضدتقلب** | موتور ریسک‌سنجی با امتیازدهی به مغایرت مبلغ، IP پروکسی/VPN، سابقه سفارش و رفتار غیرعادی |
| **انقضا و پاک‌سازی** | WP-Cron برای لغو خودکار سفارش‌های معوق، Re-validation مبالغ، حذف رسیدهای یتیم |
| **Long-Polling** | فیلتر `cron_schedules` اختصاصی (بازه ۳۰ ثانیه) + بررسی `get_webhook_info()` برای جلوگیری double-processing |
| **REST API** | اندپointهای وضعیت تراکنش، تأیید/رد رسید، آمار و فهرست کارت‌ها (ماسک‌شده) |
| **WooCommerce Blocks** | اسکریپت‌های React مجزا برای هر دو گیت‌وی (`balepay-blocks.js`, `balepay-blocks-wallet.js`) |
| **HPOS** | اعلان رسمی سازگاری با `custom_order_tables` و `cart_checkout_blocks` |
| **فارسی/RTL** | تاریخ شمسی (الگوریتم Kamalipour)، ارقام فارسی، جداکننده هزارگان، CSS راست‌چین کامل |
| **امنیت داده** | رمزنگاری AES-256-GCM توکن‌ها در دیتابیس، ماسک شماره کارت/شبا/تلفن در DOM، کپی مقدار واقعی صرفاً از طریق AJAX با nonce |

---

## 🚀 شروع سریع

### نیازمندی‌ها
- WordPress ≥ 6.0
- PHP ≥ 7.4 (توصیه: 8.1+)
- WooCommerce ≥ 5.0 (تست‌شده تا 9.x)
- کتابخانه GD فعال (برای تولید QR محلی)
- HTTPS معتبر (برای وبهوک؛ در غیر اینصورت Long-Polling جایگزین فعال می‌شود)

### نصب

1. پوشه `balepay-plugin` را داخل `wp-content/plugins/` قرار دهید یا فایل ZIP را از مسیر **افزونه‌ها ← افزودن ← بارگذاری افزونه** نصب کنید.
2. افزونه را فعال کنید — جدول‌ها، گزینه‌ها و رویدادهای CRON خودکار ساخته می‌شوند.
3. **ووکامرس ← پیکربندی ← پرداخت‌ها**: درگاه‌های «بله‌پی | کارت‌به‌کارت» و «بله‌پی | کیف پول بله» را فعال کنید.
4. **بله‌پی ← کارت‌های مقصد**: حداقل یک کارت بانکی معتبر اضافه کنید (Luhn و شبا mod-97 سمت سرور بررسی می‌شوند).
5. **بله‌پی ← تنظیمات افزونه**: Bot Token و Provider Token را از `@botfather` در بله وارد کنید و روی **«ثبت وبهوک»** بزنید.

### تست در حالت Sandbox

کلاینت بله از توکن شبیه‌ساز رسمی پشتیبانی می‌کند:

```
Provider Token = WALLET-TEST-1111111111111111
```

با این مقدار، متد `validate_provider_token()` بدون تماس شبکه نتیجه `{ valid: true, sandbox: true }` برمی‌گرداند و می‌توانید کل جریان پرداخت را قبل از راه‌اندازی عملیاتی آزمایش کنید.

---

## 🔌 انطباق با مستندات رسمی بله (docs.bale.ai)

| محور | پیاده‌سازی |
|---|---|
| دامنه API | `https://tapi.bale.ai/bot<token>/<method>` و `file/bot<token>/<path>` |
| `sendInvoice` | شامل `chat_id`, `title`, `description`, `payload`, `provider_token`, `currency: IRR`, آرایه `prices` |
| واحد پول | ریال خام؛ اگر ارز فروشگاه `IRT/TOMAN/TMN` باشد تبدیل ×۱۰ هوشمندانه اعمال می‌شود |
| محدودیت Payload | فرمت `bp:{order_id}:{tx_id}:{nonce8}` — همیشه زیر ۱۲۸ بایت |
| سقف ۱۰ ثانیه `pre_checkout_query` | Fast-path مبتنی بر `microtime()`؛ در صورت کندی محاسبه ریسک، fail-open/fail-closed قطعی می‌شود |
| `inquireTransaction` | استعلام آنلاین وضعیت بدون وابستگی به تلگرام |
| `setWebhook` / `deleteWebhook` / `getUpdates` | هر سه متد در `BalePay_Bale_Client` پیاده شده‌اند |
| امضای وبهوک | HMAC-SHA256 روی بدنه + مقایسه constant-time با `hash_equals` |

---

## 🗂️ ساختار پروژه

```
balepay-plugin/
├── balepay.php                              # بوت‌استرپ، HPOS، ثابت‌ها، autoload
├── uninstall.php                            # پاک‌سازی کامل هنگام حذف
├── README.md
│
├── assets/
│   ├── css/
│   │   ├── balepay.css                      # RTL صفحه چک‌اوت
│   │   └── balepay-admin.css                # پیشخوان
│   └── js/
│       ├── balepay.js                       # اعتبارسنجی client-side + re-upload
│       ├── balepay-blocks.js                # WooCommerce Blocks — C2C
│       └── balepay-blocks-wallet.js         # WooCommerce Blocks — Wallet
│
├── includes/
│   ├── class-balepay-install.php            # Schema v1.2 + activation/deactivation
│   ├── class-balepay-helpers.php            # Jalali، ارقام فارسی، mask_phone/sheba، QR local
│   ├── class-balepay-transactions.php       # CRUD + upsert اتمیک + get()/find_pending_by_bale_chat()
│   ├── class-balepay-cards.php              # Luhn + mod-97 Sheba + save اتمیک
│   ├── class-balepay-log.php                # File log + rotation 500KB
│   ├── class-balepay-cron.php               # Expiry + orphan cleanup + نوتیفیکیشن لغو
│   ├── class-balepay-upload-handler.php     # handle_receipt_upload + store_downloaded_receipt
│   ├── class-balepay-bale-client.php        # API بله + encrypt/decrypt + set/get/deleteWebhook
│   ├── class-balepay-risk-engine.php        # Score fraud detection
│   ├── class-balepay-notifier.php           # Email + Bale chat templates
│   ├── class-balepay-event-processor.php    # Dispatcher مشترک webhook/poller
│   ├── class-balepay-webhook.php            # REST receiver با HMAC verification
│   ├── class-balepay-longpoller.php         # Fallback polling با cron_schedules
│   ├── class-balepay-rest-api.php           # اندپointهای داخلی + webhook handler
│   │
│   ├── gateways/
│   │   ├── class-balepay-gateway-wallet.php
│   │   └── class-balepay-gateway-cardtocard.php
│   │
│   ├── admin/
│   │   ├── class-balepay-admin-menu.php     # Dashboard + Transactions + Cards + Logs
│   │   └── class-balepay-settings.php       # Settings API + encrypt_sensitive_option
│   │
│   └── frontend/
│       └── class-balepay-frontend.php       # Thank-you + view-order + re-upload form
│
├── languages/                               # .pot + ترجمه‌های fa_IR
└── templates/                               # قالب‌های قابل override توسط پوسته
```

---

## 🔐 مدل امنیتی

### لایه‌های دفاع
- **Nonce:** تمام فرم‌ها (checkout، admin، re-upload، bulk verify) مجهز به `wp_nonce_field` یا `wp_nonce_url` هستند.
- **Capability:** `current_user_can('manage_woocommerce')` + متد دفاع‌درعمق `guard_cap()` روی همه صفحات render.
- **SQL Injection:** تمام کوئری‌ها از طریق `$wpdb->prepare` پارامتری‌شده‌اند؛ هیچ interpolations خام وجود ندارد.
- **XSS:** Escape کامل خروجی (`esc_html`, `esc_attr`, `esc_url`) + نمایش ماسک‌شده مقادیر حساس.
- **File Upload:** `finfo_file()` برای MIME واقعی، whitelist `image/jpeg,image/png,application/pdf`، محدودیت ۲MB، `post_status = private`.
- **Token Encryption:** AES-256-GCM برای `balepay_bot_token`, `balepay_provider_token`, `balepay_webhook_secret`, `balepay_safir_client_secret` هنگام ذخیره؛ decrypt شفاف هنگام مصرف.
- **Constant-Time Comparison:** `hash_equals()` برای مقایسه secret token وبهوک.
- **Race Conditions:** Upsert تراکنش با شرط `IF(status IN (...), keep, VALUES())` تا وضعیت verified/rejected/expired به pending برنگردد.
- **Atomic Card Save:** `START TRANSACTION / COMMIT / ROLLBACK` برای جلوگیری پنجره «بدون default».

### مقادیر ماسک‌شده در UI
| داده | نحوه نمایش | دسترسی به مقدار واقعی |
|---|---|---|
| شماره کارت | `6037 **** **** 1234` | AJAX `balepay_copy_value` با nonce |
| شبا | `IR00••••••••••••••••1234` | همان مسیر بالا |
| تلفن | `09xx****xx` | فقط سمت سرور |

---

## 🪝 REST API

همه اندپointها زیر namespace `balepay/v1` ثبت می‌شوند:

| Endpoint | Method | Auth | توضیح |
|---|---|---|---|
| `/transaction/{ref}` | GET | عمومی (rate-limited) | وضعیت تراکنش بر اساس payload/reference |
| `/receipt/verify` | POST | `manage_woocommerce` | تأیید/رد رسید با یادداشت |
| `/stats` | GET | `manage_woocommerce` | آمار کلی + روند ماهانه درآمد |
| `/cards` | GET | `manage_woocommerce` | فهرست کارت‌ها (شماره ماسک‌شده) |
| `/webhook` | POST | HMAC-SHA256 header | دریافت رویدادهای رسمی بله |
| `/copy-value` | POST | nonce + login/session | بازگرداندن مقدار واقعی کارت/شبا برای clipboard |

مثال فراخوانی تأیید رسید:

```bash
curl -X POST https://example.com/wp-json/balepay/v1/receipt/verify \
  -u admin:application-password \
  -H "Content-Type: application/json" \
  -d '{"receipt_id": 123, "approve": true, "note": "مبلغ تطبیق یافت"}'
```

---

## ⏰ زمان‌بندی‌ها (WP-Cron)

| Hook | بازه | وظیفه |
|---|---|---|
| `balepay_expire_transactions` | هر ۵ دقیقه | لغو سفارش‌های on-hold گذشته از مهلت + ایمیل `order_cancelled_timeout` |
| `balepay_revalidate` | ساعتی | تطبیق مجدد مبالغ، صحت کارت مقصد، مهلت زمانی |
| `balepay_cleanup_orphans` | روزانه | حذف رکوردهای رسید بدون attachment موجود |
| `balepay_long_poll` | هر ۳۰ ثانیه (فیلتر `balepay_30sec`) | دریافت `getUpdates` و dispatch به event processor |

> اگر `balepay_use_webhook = yes` باشد یا `get_webhook_info().url` پر باشد، long-poller خودش را deactivate می‌کند تا double-processing رخ ندهد.

---

## 🧩 توسعه‌دهندگان

### Hook های در دسترس

| Action | آرگیومان | زمان اجرا |
|---|---|---|
| `balepay_loaded` | — | پس از بارگذاری کامل افزونه |
| `balepay_transaction_created` | `(int $tx_id, WC_Order $order)` | بلافاصله بعد از insert تراکنش |
| `balepay_receipt_uploaded` | `(int $receipt_id, int $tx_id, string $mime)` | پس از ذخیره پیوست |
| `balepay_receipt_verified` | `(int $tx_id, int $user_id, string $note)` | پس از تأیید دستی/API |
| `balepay_receipt_rejected` | `(int $tx_id, int $user_id, string $note)` | پس از رد |
| `balepay_refund_requested` | `(int $tx_id, float $amount, string $reason, WC_Order $order)` | هنگام درخواست refund |
| `balepay_risk_score_calculated` | `(array $result, ?WC_Order $order)` | پس از اجرای risk engine |

### فیلترها

| Filter | کاربرد |
|---|---|
| `balepay_allowed_mime_types` | تغییر whitelist فرمت‌های رسید |
| `balepay_max_receipt_size` | تغییر سقف حجم آپلود (bytes) |
| `balepay_payment_timeout_minutes` | override مهلت پیش‌فرض |
| `balepay_encrypt_key` | تزریق کلید AES دلخواه (پیش‌فرض از `AUTH_KEY` وردپرس مشتق می‌شود) |
| `balepay_gateway_instructions` | شخصی‌سازی متن راهنمای پرداخت |

### Override قالب‌ها

پوشه `templates/` با ساختار زیر قابل override در پوسته فعال است:

```
yourtheme/balepay/
├── checkout/cardtocard.php
├── checkout/wallet.php
├── order/view-receipts.php
└── emails/customer-verified.php
```

---

## 🔄 ارتقا از نسخه ۱.۱.x

نسخه ۱.۲.۰ شامل موارد زیر است که هنگام activation به‌صورت idempotent اعمال می‌شوند:

- مهاجرت schema به `BALEPAY_DB_VERSION = '1.2'`
- رمزنگاری خودکار توکن‌های plain-text قدیمی (detect via `decrypt_sensitive` returning same value → skip)
- افزودن index جدید روی `_balepay_bale_chat_id` postmeta برای `find_pending_by_bale_chat`
- Backfill نوتیفیکیشن‌های ایمیل در مسیرهای تأیید/رد

هیچ داده موجودی حذف یا بازنویسی نمی‌شود. برای اطمینان، قبل از ارتقا backup بگیرید.

---

## 🐛 عیب‌یابی

| نشانه | علت احتمالی | راه‌حل |
|---|---|---|
| `Fatal error: Call to undefined method BalePay_Transactions::get()` | کش OPcache قدیمی | `wp cache flush` + reload |
| Webhook ثبت نمی‌شود | HTTPS نامعتبر یا firewall | `curl -I https://yoursite/wp-json/balepay/v1/webhook` را تست کنید |
| Double-processing رویدادها | همزمان webhook + poller فعال | `get_webhook_info()` را چک کنید؛ poller باید auto-deactivate شود |
| مبلغ ×۱۰ اشتباه | Currency code فروشگاه | مطمئن شوید `get_currency()` مقدار `IRR` یا `IRT/TOMAN/TMN` برگرداند |
| QR خالی نمایش داده می‌شود | GD غیرفعال | `php -m \| grep gd` — اگر نیست، extension را فعال کنید یا phpqrcode را در vendor قرار دهید |
| توکن decrypted نمی‌شود | AUTH_KEY عوض شده | کلید رمزنگاری از `AUTH_KEY` مشتق می‌شود؛ اگر عوض شود توکن‌های قبلی خوانده نمی‌شوند — مجدداً وارد کنید |

---

## 📦 بسته‌بندی و انتشار

```bash
# از ریشه مخزن
cd balepay-plugin
composer install --no-dev --optimize-autoloader   # اگر composer.json دارید
zip -r ../balepay-v1.2.0.zip . -x "*.git*" "*node_modules*" "*.DS_Store"
```

فایل `balepay-v1.2.0.zip` آماده آپلود در اسلاگ وردپرس یا توزیع خصوصی است.

---

## 🤝 مشارکت

PRها و Issues خوش آمدند. لطفاً قبل از ارسال:

1. `php -l` روی هر فایل تغییریافته اجرا شود.
2. PHPCS با استاندارد `WordPress-VIP-Go` پاس شود (اختیاری ولی توصیه‌شده).
3. سناریوی شکست (fail-case) برای تغییرات مربوط به پول/وضعیت ذکر شود.
4. changelog در `CHANGELOG.md` به‌روز شود.

---

## 📝 Changelog

### v1.2.0 — 2026-11-30
- ➕ `BalePay_Transactions::get()` alias + `find_pending_by_bale_chat()`
- ➕ `Upload_Handler::store_downloaded_receipt()` برای sideload رسیدهای بله
- 🔒 رمزنگاری AES-256-GCM توکن‌ها در save/load
- 🔒 حذف فیلد PIN از Blocks Wallet (الزامات قانونی)
- 🔒 `nocache_headers()` روی endpoint QR
- ♻️ تبدیل فرم‌های تو در تو admin به لینک‌های `wp_nonce_url`
- 📧 اتصال نوتیفیکیشن‌های ایمیل به تمام مسیرهای تأیید/رد
- 💱 تبدیل خودکار تومان→ریال (×۱۰) در bale-client و risk-engine
- 🧪 پشتیبانی از توکن sandbox `WALLET-TEST-1111111111111111`
- ⏰ فیلتر `cron_schedules` برای بازه ۳۰ ثانیه‌ای long-poller
- 🛡️ رفع race condition upsert وضعیت تراکنش
- 🛡️ الگوریتم صحیح شبا mod-97 (ISO 13616)
- 🛡️ `masked_phone()` helper برای جلوگیری از fatal در Safir flow
- 🎯 تولید QR محلی (GD/phpqrcode) به‌جای api.qrserver.com
- 💰 اصلاح currency code از `IRT` به `IRR` مطابق SDK بله

### v1.1.0
- اولین نسخه آزاد با هر دو گیت‌وی، داشبورد، REST API و Blocks support.

---

## ⚖️ مجوز

GPL-2.0-or-later — [متن کامل](https://www.gnu.org/licenses/gpl-2.0.html)

---

## 🙏 قدردانی

- تیم بله برای مستندات شفاف API کیف پول
- جوامع وردپرس و ووکامرس فارسی‌زبان
- همه contributorهایی که در ری‌ویوها و گزارش باگ کمک کردند

---

**تماس:** Issues این مخزن · **مرکز دانلود:** Releases · **مستندات:** docs.bale.ai