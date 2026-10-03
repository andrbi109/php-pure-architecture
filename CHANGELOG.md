# CHANGELOG

قالب بر اساس [Keep a Changelog](https://keepachangelog.com/) و نسخه‌بندی Semantic.
نگه‌دارنده: [Andrbi109](https://github.com/Andrbi109).

## [1.1.0] — 2026-12-17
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

## [1.0.0] — 2026-12-17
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
