# SECURITY-CHECKLIST — چک‌لیست امنیتی قبل از Production

این چک‌لیست روی **هر Feature و هر Release** اعمال می‌شود. هر آیتم باید [x] یا مستند به‌عنوان N/A شود. جزئیات هر مورد در `docs/05-security/` (S-01 تا S-52).

## ۱. ورودی و اعتبارسنجی
- [ ] همه‌ی ورودی‌ها با Validator/DTO اعتبارسنجی شده‌اند (S: Mass Assignment — DTO صریح)
- [ ] هیچ `unserialize` روی ورودی کاربر نیست (JSON به‌جای آن)
- [ ] مسیر فایل‌ها: `basename`/`realpath` + whitelist — بدون Path Traversal
- [ ] URLهای خروجی/ریدایرکت: whitelist — بدون Open Redirect
- [ ] Headerهای ساخته‌شده از ورودی کاربر عاری از `\r\n` هستند (Header Injection)
- [ ] محدودیت اندازه‌ی Body/Upload/File اعمال شده (جلوگیری از DoS)

## ۲. خروجی و XSS
- [ ] هر خروجی HTML با `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')` escape شده
- [ ] JSON درون HTML/JS با `json_encode` + فلگ‌های امن (JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)
- [ ] URLهای تولیدشده با `rawurlencode` ساخته شده‌اند
- [ ] `Content-Security-Policy` تنظیم شده (Nonce/Hash، بدون `unsafe-inline` اگر ممکن)
- [ ] هدرهای `X-Frame-Options`، `X-Content-Type-Options: nosniff`، `Referrer-Policy`، `Permissions-Policy` روی همه‌ی پاسخ‌ها

## ۳. دیتابیس
- [ ] فقط Prepared Statement؛ صفر کوئری از concat رشته‌ای
- [ ] نام جدول/ستون داینامیک با whitelist ثابت اعمال شده
- [ ] `EMULATE_PREPARES=false` (در درایورهایی که پشتیبانی می‌کنند)
- [ ] تراکنش‌ها برای عملیات چندگانه؛ بررسی Race Condition در منطق حساس (موجودی، شمارش)
- [ ] IDOR: هر Query Scoped به مالکیت کاربر/tenant (`WHERE user_id = ?`)

## ۴. احراز هویت
- [ ] رمزها: `password_hash(PASSWORD_ARGON2ID)` + `password_verify` + `password_needs_rehash`
- [ ] Session Fixation: `session_regenerate_id(true)` پس از Login
- [ ] کوکی Session: `HttpOnly + Secure + SameSite=Strict + use_strict_mode`
- [ ] توکن Remember/Reset/Verify: `random_bytes`، ذخیره‌ی **هش** توکن در DB، انقضا، یک‌بارمصرف
- [ ] پیام‌های خطای یکسان برای User Enumeration (Login/Reset/Registration)
- [ ] Account Lockout با Rate Limit (S-09) و Rate Limiter روی Login/Reset/API
- [ ] مقایسه‌ی همه‌ی توکن‌ها/امضاها با `hash_equals`
- [ ] JWT: امضا با HMAC-SHA256 و `hash_equals`؛ ردِ `alg=none`؛ بررسی `exp/nbf/iss/aud`

## ۵. CSRF و فرم‌ها
- [ ] هر فرم State-Changing توکن CSRF دارد (امضاشده با HMAC — `scaffolds/csrf.php`)
- [ ] Double Submit / SameSite=Strict به‌عنوان لایه‌ی دوم
- [ ] Old Input و Error Display بدون نشت داده‌ی حساس

## ۶. رمزنگاری
- [ ] رمزنگاری متقارن فقط با `sodium_crypto_secretbox`؛ Nonce تصادفی و ذخیره‌شده کنار Ciphertext
- [ ] امضا/مقایسه با HMAC؛ کلیدها از Secret خارج از webroot
- [ ] مشتق کلید: `sodium_crypto_pwhash` یا `hash_pbkdf2` با نمک و iteration کافی
- [ ] فقط `random_bytes`/`random_int`

## ۷. فایل و آپلود
- [ ] MIME واقعی با `finfo` (نه extension و نه Content-Type ارسالی)
- [ ] ذخیره خارج از webroot؛ نام تصادفی؛ سرو استریم‌شده با Content-Type درست
- [ ] محدودیت سایز/نوع/تعداد؛ محافظت از Decompression Bomb در GD/Image

## ۸. زیرساخت و پیکربندی
- [ ] `display_errors=Off`، `log_errors=On`، `expose_php=Off` در Production
- [ ] `disable_functions` و `open_basedir` تنظیم شده (سند S-45)
- [ ] `.env`/Secretها: خارج از webroot، chmod 600، بدون commit، خارج از Error
- [ ] nginx/Apache: جلوگیری از دسترسی به `src/`، `config/`، `data/`، `var/`، dotfiles
- [ ] HTTPS + HSTS؛ Redirect 301 از HTTP
- [ ] Directory Listing غیرفعال

## ۹. لاگ و مانیتورینگ
- [ ] Login موفق/ناموفق، تغییر Role، دسترسی غیرمجاز لاگ می‌شوند (بدون رمز/توکن در لاگ)
- [ ] Log Injection: خط جدید/کنترل‌کننده در ورودیِ لاگ‌شده پاک‌سازی می‌شود
- [ ] Error Handling: در Production فقط Error ID + پیام عمومی؛ Stack Trace فقط در فایل لاگ
- [ ] Audit Log برای تغییرات مهم (چه‌کسی/چه‌زمانی/چه‌تغییری)

## ۱۰. درِ نهایی (Gates)
- [ ] `bin/php tests/security-audit.php` → 0 تخلف
- [ ] `bin/php scripts/scan-dependencies.php` → 0 تخلف
- [ ] مرور Threat Modeling سبک برای Feature جدید (STRIDE — سند S-49)
- [ ] تست امنیتی حداقلی نوشته شده (CSRF/Authorization/Rate Limit — سند T-32)
- [ ] Security Council (وتوی مطلق) علامت زده است
