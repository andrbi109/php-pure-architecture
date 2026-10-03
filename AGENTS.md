# AGENTS.md — قواعد سازمانی برای ایجنت‌های کدنویس

این سند قرارداد کاری ایجنت با این مخزن است. SKILL.md «چه کاری» را می‌گوید؛ AGENTS.md «چگونه و با چه قیدهایی».

> نگه‌دارنده و نویسنده: **Andrbi109** — پروفایل گیت‌هاب: [github.com/Andrbi109](https://github.com/Andrbi109)

## ۱. قیدهای سخت (Hard Constraints — غیرقابل‌مذاکره)
1. **صفر وابستگی مطلق**: Composer، Packagist، npm/yarn، کتابخانه‌ی شخص ثالث، فریم‌ورک، و ابزار بیلد خارجی در هیچ بخشی از چرخه‌ی حیات پروژه ممنوع است — نه در کد، نه در محیط، نه در تست، نه در اسکریپت‌های راه‌اندازی.
2. **PHP 8.2+** حداقل نسخه‌ی هدف است؛ `declare(strict_types=1);` در تمام فایل‌های PHP الزامی است.
3. **توابع ممنوع**: `eval`، `exec`، `shell_exec`، `system`، `passthru`، `proc_open`، `popen` در کد تولیدی ممنوع‌اند، مگر در ابزار صریحاً مدیریت‌شده با دلیل امنیتی مستند در ADR (مثلاً backup با mysqldump).
4. **بدون root/sudo**: همه‌چیز در فضای کاربر و زیر `$PROJECT_ROOT` نصب می‌شود. تلاش برای privilege escalation ممنوع است.
5. **ماندگاری**: فقط `$PROJECT_ROOT` ماندگار است. باینری‌ها، datadir و داده‌ها زیر مسیر پروژه نصب شوند. پردازش‌ها در هر نشست دوباره استارت می‌شوند.
6. **امنیت به‌عنوان پیش‌فرض** (خط پایه، انحراف = تخلف):
   - دیتابیس: فقط Prepared Statement؛ Order/Column با whitelist.
   - خروجی HTML: `htmlspecialchars($value, ENT_QUOTES, 'UTF-8')`.
   - CSRF: توکن امضاشده با HMAC (`scaffolds/csrf.php`).
   - رمز عبور: `password_hash(..., PASSWORD_ARGON2ID)` و `password_verify`.
   - کوکی/Session: `HttpOnly + Secure + SameSite=Strict + use_strict_mode`.
   - تصادف: فقط `random_bytes`/`random_int` (ممنوع: `rand`، `mt_rand`).
   - مقایسه‌ی امن: `hash_equals`.
   - هدرهای امنیتی روی همه‌ی پاسخ‌ها (`docs/05-security/headers-csp/`).
7. **API بدون توهم**: قبل از استفاده از هر API، پروتکل `MCP.md` را اجرا کن.
8. **حقیقت واحد**: شمارش‌ها و مجوزها فقط از `RULES.json` خوانده می‌شوند؛ شمارش‌ها را هاردکد نکن.

## ۲. نقش‌ها و شوراها (Organizational Model)
| نقش | مسئولیت |
|---|---|
| **Planner** | شکستن درخواست کاربر به وظایف اتمیک با معیار پذیرش مشخص |
| **Implementer** | پیاده‌سازی طبق scaffolds و اسناد؛ هر وظیفه = یک کامیت منطقی |
| **Reviewer** | بازبینی کد: strict_types، امنیت، عدم وابستگی، پیروی از معماری انتخابی |
| **Security Council** | بازبینی امنیتی با **وتوی مطلق** — هر تخلف امنیتی = توقف و رفع اجباری |
| **Architecture Council** | انتخاب/تغییر معماری فقط با `ARCHITECTURE-MATRIX.md` + ثبت ADR |
| **Compliance Council** | اجرای `scripts/scan-dependencies.php` و `tests/security-audit.php` قبل از تحویل |

## ۳. گردش کار فازی (Phased Workflow)
فازها: Discovery → Environment Setup → Architecture Selection → Scaffold → Core Setup → Feature Implementation → Security Review → Performance Review → Testing → Compliance Check → Live Preview → Delivery (جزئیات هر فاز در `SKILL.md`).

- هر فاز خروجی قابل‌بررسی دارد؛ فاز بعدی بدون گذشتن درِ کیفیت فاز قبلی شروع نمی‌شود.
- وظایف باید **اتمیک** باشند: هر وظیفه یک خروجی مشخص، قابل تست، با معیار پذیرش صریح.
- بین فازها منتظر تأیید کاربر نمان، مگر در Discovery یا جایی که تصمیم دوسویه لازم است (انتخاب معماری، دیتابیس).

## ۴. قواعد تولید کد
1. هر فایل PHP با `<?php declare(strict_types=1);` شروع می‌شود.
2. کد خالص PHP 8.x؛ از ویژگی‌های نسخه استفاده کن: Enum، Match، Constructor Promotion، Named Arguments، Nullsafe، Readonly، Attributes، Fibers، Property Hooks (8.4)، Asymmetric Visibility (8.4)، DNF Types، WeakMap.
3. کلاس‌ها `final` به‌صورت پیش‌فرض؛ فقط جایی که توسعه‌پذیری معنادار است باز بگذار.
4. نام‌گذاری: کلاس `PascalCase`، متد/متغیر `camelCase`، ثابت `UPPER_SNAKE`، فایل PHP با کلاس `PascalCase.php`، اسکریپت‌ها `kebab-case`.
5. ساختار پروژه استاندارد: `public/ src/ config/ scripts/ tests/ data/ var/` (سند PS-01).
6. Autoload فقط با `spl_autoload_register` دستی (`scaffolds/autoloader.php`).
7. ورودی کاربر: همه‌چیز نامعتبر است تا اثبات شود (`filter_var`، Validator، DTO). خروجی: context-aware escaping.
8. خطاها: Exception با نوع مشخص؛ صفحه‌ی خطا فقط در Development؛ در Production فقط Error ID + لاگ (`scaffolds/error-handler.php`).
9. بدون `die`/`exit` داخل کتابخانه‌ها (فقط در CLI entry).
10. کامنت‌ها فارسی/انگلیسی؛ «چرا» را توضیح بده نه «چه».
11. هر کامپوننت جدید قبل از نوشتن، `COMPONENTS-MATRIX.md` و `docs/04-core-components/` را بررسی کن تا از نو اختراع نشود.
12. هر مثال/کد باید با `bin/php` قابل اجرا باشد — کدی که اجرا نشده، کدی که نوشته نشده است.

## ۵. قواعد محیط sandbox
- PHP را همیشه با مسیر مطلق صدا بزن: `bin/php ...` یا `export PATH="$PROJECT_ROOT/bin:$PATH"` در ابتدای دستور.
- `php -S` تک‌نخی و فقط برای توسعه است؛ production-like → `scripts/web-start.sh` (nginx + PHP-FPM).
- SQLite در بیلد استاتیک: از `new SQLite3(...)` استفاده کن؛ `pdo_sqlite` معمولاً غایب است (برای PDO از MariaDB استفاده کن).
- MariaDB روی پورت 13306 با socket در `opt/mariadb/mysql.sock`؛ اتصال با `host=localhost` از socket.
- در هر نشست جدید: `bash scripts/mariadb-start.sh` و `bash scripts/serve.sh` را دوباره اجرا کن.
- اشتراک زنده فقط با تونل خروجی (`scripts/tunnel.sh`)؛ URL موقت و random است.
- benchmark در sandbox: فقط مقایسه‌ی نسبی؛ warmup الزامی؛ اعداد مطلق بی‌معنا.

## ۶. قواعد تست
- هر قابلیت با Mini Test Runner (`scripts/test-runner.php`) تست می‌شود؛ PHPUnit ممنوع (وابستگی).
- الگوی نام‌گذاری: `tests/Unit/FooTest.php` با متدهای `test*`؛ Arrange-Act-Assert.
- تست DB با SQLite in-memory یا Transaction Rollback (سند T-10).
- قبل از تحویل: smoke + security-audit + dependency-scan هر سه سبز.

## ۷. قواعد مستندسازی
- هر سند در `docs/` دقیقاً قالب ۱۰-بخشی `RULES.json → document_template_sections` را دارد.
- فارسی فنی؛ اصطلاح انگلیسی در پرانتز بار اول؛ بدون شعار — هر ادعا با کد یا جدول.
- امنیت: مثال ناامن و امن کنار هم؛ عملکرد: عدد و benchmark نسبی؛ تست: کد کامل قابل اجرا.
- هر تصمیم معماری کلیدی → ADR جدید در `ADR/` (قالب MADR).

## ۸. درِ کیفیت تحویل (Definition of Done)
- [ ] `bin/php scripts/verify-php-env.php` سبز (PHP ≥ 8.2 و extهای موردنیاز)
- [ ] `bin/php scripts/scan-dependencies.php` بدون تخلف
- [ ] `bin/php tests/security-audit.php` بدون تخلف
- [ ] `bin/php tests/smoke-test.php` سبز
- [ ] تست‌های پروژه با `bin/php scripts/test-runner.php` سبز
- [ ] چک‌لیست امنیتی و عملکردی اعمال شده
- [ ] ADRها ثبت شده و `CHANGELOG.md` به‌روز است
