# CHANGELOG

قالب بر اساس [Keep a Changelog](https://keepachangelog.com/) و نسخه‌بندی Semantic.
نگه‌دارنده: [Andrbi109](https://github.com/Andrbi109).

> نکته‌ی تاریخ‌گذاری (هم‌ترازی M6 — نقد v1.2.0): خط زمانی این مخزن بازه‌ی کاری ۳ تا ۸ اکتبر ۲۰۲۶ است؛ تاریخ هر نسخه با تاریخ کامیت همان نسخه در همان بازه هم‌تراز است و در ADR و reviews هم همین متادیتا به‌کار می‌رود.

## [1.3.0] — 2026-10-08
### Fixed (رفع نقد عمیق v1.2.0 — reviews/critique-v1.2.0.md؛ نقشه‌ی رفع: reviews/fixes-applied-v1.3.0.md)
- **وایرینگ socket اسکلت به مقصد می‌رسد (M1 — شدت بالا)**: اتصال DB از `routes.php` به `src/db-connection.php` منتقل شد؛ مسیر socket با کاندیدهای ترتیب‌دار کشف می‌شود (۱) `MARIADB_SOCK` از محیط، (۲) `repo-root/opt/mariadb/mysql.sock` — چیدمان پیش‌فرض مخزن، (۳) یک سطح بالاتر، (۴) چیدمان legacy؛ رفع N1 (`file_exists`) حفظ شده؛ `.env.example` قرارداد پیکربندی را شفاف می‌کند؛ «POST → 201» حالا از یک clone تازه بدون symlink دستی قابل بازتولید است.
- **توهم باقی‌مانده در S-10 رفع شد (M2)**: `Jwt::issue(...)` در `docs/05-security/authentication/10-oauth2.md` به API واقعی scaffold یعنی `(new Jwt($secret))->encode(...)` بازنویسی شد (رفع نیمه‌کاره‌ی جدول ۲ نقشه‌ی v1.2.0).
- **سایه‌ی FQCN در S-03 رفع شد (M3)**: کلاس آموزشی سند به `JwtLesson` تغییر نام داد و عنوان صادقانه‌ی «پیاده‌سازی آموزشی مستقل» جایگزین «خلاصه‌ی scaffolds/jwt.php» شد + یادداشت تفاوت دو API و مثال decode متقابل (فرمت JWT یکی است؛ API دو کلاس متفاوت).
- **id همبستگی خطا واقعاً روی دیسک نوشته می‌شود (M5)**: `ErrorHandler` پیش از نوشتن لاگ، دایرکتوری را می‌سازد (`@mkdir($dir, 0775, true)`) — قبلاً `var/log/` در clone تازه وجود نداشت و `@file_put_contents` بی‌صدا شکست می‌خورد؛ در scaffold و کپی اسکلت (هم‌منبع — md5) اعمال شد.
- **متادیتای زمانی هم‌تراز شد (M6)**: تاریخ نسخه‌ها در CHANGELOG، `Date` در ۱۲ ADR و سربرگ آرتیفکت‌های reviews/ به بازه‌ی کامیت‌های ۳ تا ۸ اکتبر ۲۰۲۶ هم‌تراز شد + نکته‌ی تاریخ‌گذاری در همین فایل.
### Added (جدید در 1.3.0)
- **درگاه ۵ چهارلایه شد (رفع M4 + بستن حفره‌ی M2/M3)**: resolve کردن `use`-importها (فراخوانی short-name مثل `Jwt::issue(...)` بعد از `use Pure\Auth\Jwt;` دیگر از درگاه عبور نمی‌کند) + چک «سایه‌ی FQCN» (`fqcn_shadow_divergent` — سندی که کلاسی با FQCN یک scaffold واقعی ولی API واگرا تعریف کند violation است) + `--self-test` با سه فیکسچر (phantom short-name / سایه‌ی واگرا / استفاده‌ی سالم).
- **سناریوی wiring در درگاه ۷ (فاز ۲)**: `tests/integration-test.php` حالا `buildUserRepository()` واقعی اسکلت را از `db-connection.php` بارگذاری و چرخه‌ی save→find→delete را روی MariaDB با همان کدی که HTTP سرو می‌کند اجرا می‌کند — symlink نامرئی دیگر نمی‌تواند سبزِ کاذب بسازد.
- **sweep «M2-class»**: ۸ سند دیگر با الگوی توهم API اصلاح شد (`FileMutex::withLock` استاتیک→نمونه‌ای، `Pure\Crypto\Crypto`→`Pure\Security\Crypto`، قرارداد «فرضی» T-07 به API واقعی scaffolds، `EnvDetector` موهومی→`Config::loadEnv`، `Pure\Infra\Logger`→`Pure\Logging\Logger`، `Migrator::status()` استاتیک→نمونه‌ای).
- ۶ regression test جدید در smoke-test برای M1/M5/M2/M3/M4/M6 + سناریوی wiring.

## [1.2.0] — 2026-10-08
### Fixed (رفع نقد عمیق v1.1.0 — reviews/critique-v1.1.0.md؛ نقشه‌ی رفع: reviews/fixes-applied-v1.2.0.md)
- **مسیر دیتابیس اسکلت end-to-end کار می‌کند (N1/N2/N3 — شدت بالا)**: `is_file($sock)` → `file_exists($sock)` (Unix socket فایل معمولی نیست)؛ `PDOFactory` به زیرمجموعه‌ی vendored اسکلت اضافه شد؛ `UserRepository::save()` مسیر insert/update را از mapping واحد `dehydrate()` می‌گذرداند (قبلاً INSERT با کلیدهای camelCase «Unknown column 'createdAt'» می‌داد).
- **404/405 و HEAD روی خط پایه‌ی امنیتی (N4)**: پاسخ‌های 404/405 از MiddlewarePipeline عبور می‌کنند؛ Router با HEAD→GET fallback و متد `allowedMethodsFor()` (هدر Allow طبق RFC 9110)؛ `Response::send()` بدنه‌ی HEAD را نمی‌فرستد.
- **حذف `X-Powered-By` (N5)** در SecurityHeadersMiddleware — هم‌راستا با روایت «خط پایه‌ی ۶/۶».
- **چرخه‌ی MariaDB به مقصد می‌رسد (N6)**: readiness با `SELECT 1` واقعی (نه ping توخالی)؛ provisioning idempotent کاربر (`unix_socket`) و دیتابیس در `mariadb-start.sh`.
- **پیش‌فرض امن ErrorHandler در اسکلت (N8 + N8+)**: `debug` از متغیر محیطی `APP_DEBUG` (serve.sh توسعه‌ای روشن می‌کند)؛ و رفع باگ کشف‌شده در اجرای زنده: `self::lastErrorId` → `self::$lastErrorId` (خودِ مسیر production فتال بود).
- **لبه‌ی CSRF با provider null بسته شد (N9)**: provider اسکلت با «generate-on-first-request» هرگز برای session فعال null برنمی‌گرداند.
### Added (جدید در 1.2.0)
- **درگاه هفتم — انتگراسیون DB واقعی**: `tests/integration-test.php` + wrapper `tests/integration-test.sh`؛ چرخه‌ی کامل save→find→hydrate enum→update→findActive→delete روی MariaDB کاربر-فضا؛ SKIP صادقانه وقتی DB نیست؛ COMPLIANCE ردیف «مسیر write با DB واقعی» دارد.
- **درگاه ۵ از blocklist به whitelist بازتابی ارتقا یافت (N7)**: استخراج همه‌ی فراخوانی‌های `Pure\...::method()` و `new Pure\...` از بلوک‌های php سندها و راستی‌آزمایی با Reflection روی کلاس‌های واقعی scaffolds؛ دامنه به ADR/ و examples/ و mdهای ریشه هم گسترش یافت؛ متدِ instance که استاتیک صدا زده شود هم تخلف است.
- **چک هم‌خوانی اسکلت ↔ scaffolds در درگاه ۶ (فاز ۳)**: md5 هر فایل vendored ↔ منبع scaffold + «هر کلاس استفاده‌شده در اسکلت باید در زیرمجموعه‌ی vendored تعریف داشته باشد».
- ۹ regression test جدید در smoke-test برای N1 تا N9 (شامل probe رفتاری socket واقعی با ext/sockets).
### Docs (اصلاح توهم API — اجرای درگاه ۵ بازتابی روی کل مخزن)
- sweep واقعی: ۱۶ فراخوانی استاتیک روی متدهای instance و ۱۶ فراخوانی/امضای موهومی در ۱۱ سند اصلاح شد (Jwt/Logger/Config/FileQueue/Session/Csrf/Ulid/HttpClient/Router در recipes و security docs) — همه‌ی مثال‌ها اکنون فقط APIهای واقعی scaffolds را صدا می‌زنند (۶۷۸ بلوک، ۱۶۲ فراخوانی، صفر تخلف).

## [1.1.0] — 2026-10-08
### Fixed (رفع نقد کامل — reviews/critique-v1.0.0.md، نقشه‌ی رفع: reviews/fixes-applied-v1.1.0.md)
- **توهم API در recipeها رفع شد (F1 بحرانی)**: sweep کامل ۲۳ سند؛ امضاها به APIهای واقعی scaffolds اصلاح شد + درگاه جدید `tests/docs-api-check.php`.
- **TestRunner بازگشتی + SKIP مجزا (F19 بحرانی)**: کشف تست‌های زیرپوشه، وضعیت `SKIP` با SkipTestException، گزارش «Tests/Passed/Failed/Skipped».
- **فتال مخفی اسکلت رفع شد (F21)**: `UserStatus` فایل مستقل گرفت؛ DDL دوزبانه sqlite/mysql؛ `createTable('mysql')` در شاخه‌ی MariaDB.
- **امنیت**: `CsrfMiddleware` آماده + اتصال به اسکلت (F12)؛ HttpClient با redirect دستی و re-check allowlist هر hop + مسدودسازی scheme (F13)؛ Mailer با STARTTLS (F13)؛ recovery codes با ARGON2ID و `verifyRecoveryCode()` + پارامتر period در verify (F14)؛ QueryBuilder با whitelist سخت column + مسیر صریح expression (F15)؛ FileRateLimiter قفل-اول (F16)؛ ۶ هدر از ۶ با CSP/HSTS (F17)؛ حذف sid_length منسوخ 8.4 (F18).
- **کیفیت کد**: autowire نام‌محور با default (F8)؛ flushPrefix واقعی با کلید در payload (F7)؛ ادغام EntityHydrator تک‌تعریف (F4)؛ حذف declare تکراری در ۸ فایل + چک audit (F9)؛ e_url درست (F10)؛ سایه‌متغیر و جای property (F11).
- **تست‌پذیری**: ۸ regression test جدید (F23) + تست معماری namespace (F22)؛ رفع dead check vendor در اسکن وابستگی (F20).
- **اجراپذیری**: bootstrap با mkdir معماری واقعی + یادداشت صادقانه --name (F2)؛ serve.sh با fallback به اسکلت (F24).
- **مستندات**: هم‌خوانی شماره‌گذاری ۱۶+۱ (F6)؛ ترمیم لینک INDEX و مرتب‌سازی COMPONENTS-MATRIX (F25)؛ پاک‌سازی فایل زائد (F26)؛ آرتیفکت نقد و probeها در reviews/ (F27).
### Added (جدید در 1.1.0)
- دو درگاه کیفیت جدید: `tests/docs-api-check.php` (درگاه ۵) و `tests/consistency-test.php` (درگاه ۶).
- `Pure\Http\CsrfMiddleware` و `Pure\Testing\SkipTestException` در scaffolds.
- پوشه‌ی reviews/ برای auditپذیری نقد و شواهد اجرایی.

## [1.0.0] — 2026-10-08
### Added (افزوده‌شده)
- **مهارت کامل `php-pure-architecture`**: SKILL.md با frontmatter و گردش کار ۱۲ فازی؛ manifest.json برای کشف و نصب خودکار؛ AGENTS.md (قواعد سازمانی و شوراها با وتوی امنیتی مطلق)؛ RULES.json (منبع واحد حقیقت)؛ MCP.md (پروتکل ضدتوهم API).
- **راه‌اندازی محیط توسعه در sandbox بدون root**: سند کامل `docs/00-overview/environment-setup.md` (گام‌های ۱ تا ۸: PHP استاتیک از static-php-cli gnu-bulk، MariaDB در فضای کاربر، داربست، nginx+PHP-FPM، benchmark، تونل cloudflared، agent-browser) + ۱۰ اسکریپت bash/php اجرایی.
- **کاتالوگ معماری**: ۱۶ سند معماری (Layered، MVC، ADR، Clean/Hexagonal، Vertical Slice، CQRS، Event Sourcing، DDD، Modular Monolith، Microkernel/Plugin، Pipeline/Middleware، Event-Driven سبک، Microservices سبک، Strangler Fig، Branch by Abstraction، Front Controller) + ARCHITECTURE-MATRIX.md.
- **ویژگی‌های PHP 8.0 تا 8.4**: کاتالوگ ویژگی‌ها، نگاشت به تصمیمات معماری، deep-dive فایل 8.4 (Property Hooks، Asymmetric Visibility).
- **کامپوننت‌های هسته**: ۶۶ سند + ۴۲ scaffold خودکفا (HTTP، داده، منطق، نمایش، زیرساخت).
- **امنیت**: ۵۲ سند با جفت «کد ناامن / کد امن»؛ SECURITY-CHECKLIST.md؛ security-audit مبتنی بر token_get_all.
- **عملکرد**: ۳۹ سند با benchmark نسبی؛ PERFORMANCE-CHECKLIST.md.
- **تست**: ۳۵ سند + Mini Test Runner خودکفا با assertion library دستی.
- **دیپلوی**: ۳۵ سند شامل nginx/Apache/PHP-FPM، Zero-Downtime، Blue-Green، Canary، Docker (فقط هدف دیپلوی).
- **Recipes**: ۴۹ دستورالعمل گام‌به‌گام (REST API، JWT دستی، TOTP، Multi-tenant، URL Shortener، E-commerce حداقلی و ...).
- **ADR**: ۱۲ رکورد تصمیم معماری با قالب MADR.
- **examples**: skeleton-project قابل اجرا با `bin/php -S` + snippets.
- **اعتبارسنجی خودکار**: tests/smoke-test.php، tests/security-audit.php، tests/dependency-scan.php؛ COMPLIANCE.md؛ INDEX.md تولیدشده به‌صورت مکانیکی.

### معیارهای نسخه
- تمام اسناد با قالب ۱۰-بخشی استاندارد؛ تمام کدها `declare(strict_types=1)` و PHP 8.x خالص.
- صفر وابستگی: بدون Composer/Packagist/npm در کل چرخه‌ی حیات.
- همه‌چیز در فضای کاربر (بدون root) و سازگار با ماندگاری محدود sandbox.
