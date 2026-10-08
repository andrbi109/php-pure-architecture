---
name: php-pure-architecture
version: 1.3.0
author: Andrbi109 (https://github.com/Andrbi109)
description: Implement production-oriented PHP 8.x projects with zero dependencies
  in a sandbox (no root), with full development environment setup and an
  enforced security baseline
triggers:
  - "build a PHP project"
  - "PHP without composer"
  - "pure PHP application"
  - "PHP 8 architecture"
  - "zero dependency PHP"
  - "setup PHP development environment"
  - "PHP sandbox without root"
---

# Pure PHP 8.x Architecture Skill

> نگه‌دارنده و نویسنده: **Andrbi109** — پروفایل گیت‌هاب: [github.com/Andrbi109](https://github.com/Andrbi109)

## Purpose (هدف)
این مهارت به ایجنت‌های کدنویس توانایی می‌دهد تا پروژه‌های واقعی **PHP 8.x خالص** (بدون Composer، بدون فریم‌ورک، بدون کتابخانه‌ی شخص ثالث) را در یک sandbox لینوکسی بدون root، از صفر تا تحویل، پیاده‌سازی کنند. مخزنِ این مهارت هم‌زمان «مستندات معماری» و «کد آماده (scaffold)» است؛ نصب مخزن = نصب مهارت.

- خط پایه‌ی نسخه: **PHP 8.2+** (ویژگی‌های 8.0 تا 8.4 مستند شده‌اند).
- مدل افشای تدریجی (Progressive Disclosure): ابتدا همین فایل → سپس `RULES.json` → سپس سندِ «فقط همان موضوع» در `docs/` → سپس کد آماده از `scaffolds/`.
- امنیت به‌عنوان پیش‌فرض: Prepared Statement، `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`، CSRF امضاشده با HMAC، `password_hash(PASSWORD_ARGON2ID)`، کوکی `HttpOnly + Secure + SameSite=Strict`، هدرهای امنیتی، ممنوعیت توابع خطرناک.

## When to Use (چه زمانی فعال شود)
- کاربر پروژه‌ی PHP بدون Composer/فریم‌ورک می‌خواهد، یا محیطی است که نصب Composer/root ناممکن است.
- کاربر «راه‌اندازی محیط توسعه PHP در sandbox»، «اجرای PHP بدون root»، یا «اشتراک زنده‌ی پروژه در مرورگر» را می‌خواهد.
- پروژه به معماری مشخصی نیاز دارد (Layered، MVC، ADR، Clean/Hexagonal، CQRS، DDD، Modular Monolith و ...) و انتخاب باید مستند و چندمعیاره باشد.
- کاربر تست، دیپلوی، یا بازبینی امنیتی/عملکردی برای یک پروژه‌ی PHP خالص می‌خواهد.

## Step 0 — Environment Pre-Flight Check (اجباری — قبل از هر کار)
محیط را بررسی کن؛ اگر آماده نبود، نصب کن. همه‌چیز در فضای کاربر و زیر `$PROJECT_ROOT`:

1. بررسی PHP و اکستنشن‌ها:
   ```bash
   test -x bin/php && bin/php scripts/verify-php-env.php || echo "ENV_NOT_READY"
   ```
2. اگر `bin/php` نبود، نصب باینری استاتیک:
   ```bash
   bash scripts/setup-php-env.sh
   ```
3. اگر پروژه به MariaDB/MySQL نیاز دارد:
   ```bash
   bash scripts/setup-mariadb.sh   # نصب (فقط بار اول)
   bash scripts/mariadb-start.sh   # استارت در هر نشست
   ```
4. پیکربندی محیط را بخوان/تنظیم کن: `templates/env-config.json`
5. تأیید نهایی: `bin/php -v` (حداقل 8.2)، `bin/php -m` (اکستنشن‌های موردنیاز).

یادآوری‌های سخت:
- **پردازش‌ها ماندگار نیستند**؛ در ابتدای هر نشست سرویس‌ها (MariaDB، PHP-FPM، nginx، تونل) را دوباره استارت کن. فایل‌ها و datadir ماندگارند.
- **Composer، Packagist، npm و هر کتابخانه‌ی شخص ثالث در هیچ مرحله‌ای ممنوع است** — حتی در راه‌اندازی محیط.
- در sandbox همیشه `bin/php` را با مسیر مطلق صدا بزن، نه `php`.
- بدون root/sudo کار کن؛ همه‌چیز در فضای کاربر.

## Workflow for Implementing a User's Project (گردش کار فازی)

### Phase 1 — Discovery (کشف نیازمندی‌ها)
از کاربر بپرس: نوع پروژه، اندازه‌ی تیم، نیازهای خاص، نسخه‌ی PHP، نوع دیتابیس (`sqlite` | `mariadb` | `none`)، نیاز به اشتراک زنده. اگر کاربر پاسخ نداد، پیش‌فرض‌های امن را انتخاب و صریحاً اعلام کن.

### Phase 2 — Environment Setup
گام ۰ (Pre-Flight) را اجرا کن. پیکربندی نهایی را در `templates/env-config.json` پروژه ثبت کن (نسخه PHP، SAPI، دیتابیس، اکستنشن‌های الزامی). اگر PHP نبود → `scripts/setup-php-env.sh`؛ اگر MariaDB لازم بود → `scripts/setup-mariadb.sh` + `scripts/mariadb-start.sh`.

### Phase 3 — Architecture Selection
با مراجعه به `ARCHITECTURE-MATRIX.md` و سند کوتاه `references/architecture-selection.md` معماری مناسب را انتخاب کن (۱۶ سبک معماری + ۱ سند کاتالوگ در `docs/01-architecture/styles/`). دلیل انتخاب را با Decision Table به کاربر توضیح بده و در `ADR/` ثبت کن.

### Phase 4 — Scaffold (داربست)
با `scripts/bootstrap-project.php` یا کپی از `examples/skeleton-project` ساختار پروژه را بساز. کد آماده را از `scaffolds/` بردار (autoloader, router, request, response, pipeline, container, event-dispatcher, validator, csrf, crypto, cache, ...). هرگز Composer/فریم‌ورک اضافه نکن.

### Phase 5 — Core Setup
Front Controller (`public/index.php`)، Autoloader دستی (`spl_autoload_register`)، Router، Config، Error Handler را بر اساس `docs/04-core-components/` پیاده کن (اسناد C-01 تا C-66). برای SQLite در بیلد استاتیک از `new SQLite3(...)` استفاده کن (`pdo_sqlite` معمولاً غایب است).

### Phase 6 — Feature Implementation
برای هر قابلیت، Recipe مربوطه در `docs/10-recipes/` را دنبال کن (۴۹ Recipe با گام‌های شماره‌دار). امنیت خط پایه را در هر گام اعمال کن.

### Phase 7 — Security Review (شورای امنیتی — وتوی مطلق)
`SECURITY-CHECKLIST.md` و اسناد `docs/05-security/` (S-01 تا S-52) را روی پروژه اعمال کن: توابع ممنوع، strict_types، ورودی/خروجی، احراز هویت/مجوز، هدرها، Secretها. شورای امنیتی حق وتوی مطلق دارد؛ بدون رفع تخلف، تحویل ممنوع است.

### Phase 8 — Performance Review
`PERFORMANCE-CHECKLIST.md` و اسناد `docs/06-performance/` (P-01 تا P-39): OPcache، autoloader سبک، کش، کوئری، `php -S` فقط توسعه. اعداد مطلق در sandbox بی‌معناست؛ فقط مقایسه‌ی نسبی.

### Phase 9 — Testing
تست‌ها را طبق `docs/07-testing/` (T-01 تا T-35) با Mini Test Runner بنویس و اجرا کن:
```bash
bin/php scripts/test-runner.php        # یا در پروژه: bin/php scripts/test-runner.php tests/
```

### Phase 10 — Compliance Check
```bash
bin/php scripts/scan-dependencies.php   # نبود composer.json/vendor/namespace خارجی
bin/php tests/security-audit.php        # توابع ممنوع، strict_types، declare تکراری، الگوهای ناامن
bin/php tests/docs-api-check.php        # مهار توهم API: blocklist + whitelist بازتابی روی API واقعی scaffolds (N7)
bin/php tests/consistency-test.php      # شمارش‌های RULES ↔ واقعیت + لینک‌های INDEX + هم‌خوانی اسکلت ↔ scaffolds
bash tests/integration-test.sh          # درگاه ۷: مسیر write با DB واقعی (اگر MariaDB نصب است؛ وگرنه SKIP صادقانه)
```
هر تخلف = ردِ تحویل.

### Phase 11 — Live Preview
- برای بازبینی خودِ ایجنت: `bash scripts/screenshot.sh <url> <out.png>` (agent-browser).
- برای اشتراک زنده با کاربر: `bash scripts/tunnel.sh [port]` (URL عمومی HTTPS با cloudflared).
- برای سرور چندنخی/production-like: `scripts/web-start.sh` (nginx + PHP-FPM — گام ۶ سند محیط).
یادآوری: URL تونل موقت و random است؛ پردازش تونل در هر نشست دوباره استارت می‌شود.

### Phase 12 — Delivery (تحویل)
ساختار پروژه، دستور اجرا (`bin/php -S 127.0.0.1:8000 -t public`)، دستور تست، و چک‌لیست نهایی را به کاربر تحویل بده. نتایج Compliance و Security را گزارش کن.

## Rules (قواعد سخت)
- Composer، Packagist، کتابخانه‌ی شخص ثالث، فریم‌ورک، و ابزار بیلد خارجی را در هیچ مرحله‌ای اضافه نکن — نه در کد، نه در محیط، نه در تست.
- `declare(strict_types=1);` در تمام فایل‌های PHP الزامی است.
- کد را برای PHP 8.x بنویس و از ویژگی‌های نسخه استفاده کن (Enum، Match، Readonly، Constructor Promotion، Attributes، Fibers، Property Hooks).
- توابع ممنوع در کد تولیدی: `eval`, `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen` (مگر ابزار صریحاً مدیریت‌شده با دلیل امنیتی مستند در ADR).
- در sandbox: `bin/php` نه `php`؛ همیشه مسیر مطلق نسبت به `$PROJECT_ROOT`.
- پردازش‌ها ماندگار نیستند؛ در ابتدای هر نشست سرویس‌ها را دوباره استارت کن.
- بدون root/sudo کار کن؛ همه‌چیز در فضای کاربر و زیر `$PROJECT_ROOT` نصب می‌شود.
- هر تصمیم معماری کلیدی را به‌صورت ADR (قالب MADR) در `ADR/` مستند کن.
- قبل از استفاده از هر API، پروتکل `MCP.md` را اجرا کن (جلوگیری از توهم API).

## Progressive Disclosure Map (نقشه‌ی افشای تدریجی)
| سطح | فایل | چه زمانی |
|---|---|---|
| 1 | `SKILL.md` (همین فایل) | همیشه، ابتدا |
| 2 | `RULES.json` + `AGENTS.md` | قبل از تولید کد |
| 3 | `ARCHITECTURE-MATRIX.md` + `references/*` | انتخاب معماری/مرور سریع |
| 4 | `docs/01..10/` (سندِ فقط همان موضوع) | هنگام پیاده‌سازی |
| 5 | `scaffolds/*.php` | هنگام کدنویسی — کد آماده |
| 6 | `ADR/` | هنگام تصمیم‌های معماری |

## References
- Architecture Guide: `/docs/01-architecture/`
- Language Features: `/docs/02-language-features/`
- Project Structure: `/docs/03-project-structure/`
- Core Components: `/docs/04-core-components/`
- Security: `/docs/05-security/`
- Performance: `/docs/06-performance/`
- Testing: `/docs/07-testing/`
- Deployment: `/docs/08-deployment/`
- Patterns: `/docs/09-patterns/`
- Recipes: `/docs/10-recipes/`
- Environment Setup: `/docs/00-overview/environment-setup.md`
- Research Summary: `/docs/00-overview/research-summary.md`
- Scaffolds: `/scaffolds/`
- Skeleton: `/examples/skeleton-project/`
- ADRs: `/ADR/`
- Rules: `/RULES.json`
- Agent Rules: `/AGENTS.md`
- MCP Protocol: `/MCP.md`
- Quick References: `/references/`
- Scripts: `/scripts/`
- Templates: `/templates/`
- Index of all docs: `/INDEX.md`
- Reviews / نقد و راستی‌آزمایی: `/reviews/`
