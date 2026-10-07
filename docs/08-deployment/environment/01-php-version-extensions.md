# D-01 — PHP Version و Extensions

## 1. هدف (Purpose)
تضمین اینکه باینری PHP استاتیک (static-php-cli) حداقل نسخه 8.2 را دارد و تمام اکستنشن‌های لازم پروژه در هر محیط (dev، staging، prod) موجود و قابل‌راستی‌آزمایی هستند، پیش از هر deploy.

## 2. پیش‌نیازها (Prerequisites)
- باینری استاتیک `bin/php` ساخته‌شده با static-php-cli (سند ADR-0002).
- فایل `templates/env-config.json` برای تعریف لیست اکستنشن‌های الزامی.
- اسکریپت `scripts/verify-php-env.php` در مخزن.
- دسترسی shell با `set -euo pipefail` برای pre-flight.

## 3. مفهوم (Concept)
در معماری PHP خالص، «سازگاری محیط» یک قرارداد صریح است: نسخه PHP ≥ 8.2 برای enum، readonly، propertyها و null-safety زبان. اکستنشن‌ها دو دسته‌اند: **پایه** (پیش‌فرض بیلد استاتیک: `pdo`، `json`، `mbstring`، `openssl`) و **اختیاری** (`sqlite3`، `sodium`، `curl`، `gd`). چون در sandbox پردازش‌ها ephemeral هستند، هر اجرا باید با یک pre-flight چندصد میلی‌ثانیه‌ای صحت محیط را بازتأیید کند؛ این کار از خطاهای مبهم در زمان اجرا (مثلاً «Class SQLite3 not found») جلوگیری می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| بررسی دستی نسخه و ext | ساده | فراموش‌شدنی، غیرقابل‌تکرار | رد |
| Pre-flight اسکریپتی (verify-php-env.php) | تکرارپذیر، خروجی JSON، exit-code | نیاز به نگهداری لیست ext | ✅ انتخاب |
| Composer platform-check | استاندارد اکوسیستم | Composer ممنوع (قاعده Zero-Dependency) | رد |
| Assert داخل Front Controller | زودهنگام در هر request | هزینه per-request | فقط محیط Prod |

مقایسه با جایگزین: Composer «platform check» فایل‌های تولیدی می‌سازد ولی به Composer وابسته است؛ اسکریپت PHP خالص ما همان تضمین را با صفر وابستگی می‌دهد و خروجی ماشین‌خوان برای CI دارد.

## 5. طراحی (Design)
سه لایه بررسی:
1. **CLI Pre-flight** — قبل از deploy: `bin/php scripts/verify-php-env.php` (exit 0 = سبز).
2. **Boot-time Guard** — در Front Controller: بررسی `PHP_VERSION_ID >= 80200` و `extension_loaded()` برای extهای بحرانی؛ شکست = HTTP 503 بدون جزئیات.
3. **Config-driven لیست** — لیست extها از `env-config.json` خوانده می‌شود تا هر محیط لیست مخصوص خودش را داشته باشد.

## 6. پیاده‌سازی (Implementation)

```php
<?php // public/index.php — بوت‌گارد نسخه و اکستنشن (قبل از autoload)
declare(strict_types=1);

const MIN_PHP_ID = 80200;
const CRITICAL_EXT = ['json', 'mbstring', 'openssl', 'sqlite3'];

if (PHP_VERSION_ID < MIN_PHP_ID) {
    http_response_code(503);
    exit('Service unavailable: PHP >= 8.2 required');
}
$missing = array_filter(CRITICAL_EXT, fn(string $e): bool => !extension_loaded($e));
if ($missing !== []) {
    error_log(sprintf('env: missing extensions: %s', implode(',', $missing)));
    http_response_code(503);
    exit('Service unavailable');
}
```

```bash
#!/usr/bin/env bash
# scripts/preflight.sh — Pre-Fight محیط قبل از deploy
set -euo pipefail
log() { echo "[$(date '+%F %T')] [preflight] $*"; }
BIN="${PROJECT_ROOT:-$(pwd)}/bin/php"
if [[ ! -x "$BIN" ]]; then log "ERROR: bin/php not executable"; exit 1; fi
log "PHP binary: $BIN"
"$BIN" scripts/verify-php-env.php || { log "ERROR: environment check FAILED"; exit 1; }
log "Environment OK"
```

## 7. مثال استفاده (Usage)
اجرا: `bash scripts/preflight.sh`
خروجی انتظاری (برش):
```
[2025-01-01 10:00:00] [preflight] PHP binary: ./bin/php
{
    "php_ok": true,
    "version": "8.3.x",
    "missing": [],
    "sqlite": { "pdo_sqlite": false, "sqlite3": true, "advice": "..." }
}
[2025-01-01 10:00:00] [preflight] Environment OK
```
Exit code غیرصفر یعنی نسخه پایین‌تر یا ext مفقود — deploy باید متوقف شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- بیلد استاتیک معمولاً `pdo_sqlite` ندارد؛ درستِ کار با `new SQLite3()` است (سند C-12).
- `bin/php` قابل جابه‌جایی نیست؛ rebuild برای ext جدید لازم است.
- Guard در Front Controller جزئیات missing را به کلاینت نشان نمی‌دهد؛ فقط لاگ سرور.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط PHP خالص)
- [ ] سازگار با PHP 8.x (حداقل 8.2 با `PHP_VERSION_ID`)
- [ ] اجراشدنی با bin/php (`scripts/verify-php-env.php` و preflight)
- [ ] امن (شکست → 503 بدون افشای جزئیات)
- [ ] خروجی JSON ماشین‌خوان برای CI/CD
- [ ] لیست extها از env-config.json قابل override

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.php-version-id.php
- php.net: https://www.php.net/manual/en/function.extension-loaded.php
- static-php-cli (مرجع بیلد): https://dl.static-php.dev
- سند C-12 برای SQLite؛ ADR-0002 برای باینری استاتیک.
