# D-07 — Environment Detection

## 1. هدف (Purpose)
تشخیص قطعی و امنِ محیط اجرایی (dev / staging / prod) از متغیر محیطی، با **پیش‌فرض امن Production** — تا نبودِ تنظیم هرگز باعث روشن‌شدن debug یا logهای پرجزئیات در سرور واقعی نشود.

## 2. پیش‌نیازها (Prerequisites)
- توانایی ست‌کردن متغیر محیطی در FPM (`env[APP_ENV] = prod` در pool) یا CLI (`APP_ENV=dev bin/php ...`).
- اسکفولد `scaffolds/config.php` و `scaffolds/logger.php` برای مصرف نتیجه.
- سند D-05 برای ترتیب بارگذاری config.

## 3. مفهوم (Concept)
دو کلید طراحی: (۱) منبعِ حقیقت واحد — فقط `APP_ENV`؛ تشخیص hostname یا IP شکننده و غیرقابل‌تکرار است. (۲) Fail-safe به Production — اگر متغیر غایب باشد یا مقدار ناشناخته داشته باشد، محیط **Production** فرض می‌شود. این یعنی رفتار پیش‌فرض = سخت‌گیرانه: debug خاموش، error_log سمت سرور، هدرهای strict. در dev صراحتاً `APP_ENV=dev` ست می‌شود تا ساده‌تر شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| متغیر محیطی APP_ENV | استاندارد 12-factor، ساده در FPM/CLI/cron | نیاز به ست‌کردن در همه‌جا | ✅ انتخاب |
| hostname match | بدون تنظیم | شکننده (رندر VM/کانتینر)، وهله staging با نام اشتباه | رد |
| وجود فایل marker (e.g. .dev) | قابل‌مشاهده | رقابت فایل بین محیط‌ها، فراموش‌شدنی | رد |
| IP/پورت detect | خودکار | spoofable و مبهم | رد |

مقایسه با جایگزین: fallback به «اولین محیط موجود» یا «dev» در محیط واقعی فاجعه‌بار است (افشای جزئیات خطا). پیش‌فرض prod عیب کوچکی دارد — یادآوری که در dev باید صراحتاً ست شود — ولی یک‌بار هزینه، همیشه امن.

## 5. طراحی (Design)
کلاس `Pure\Core\EnvDetector`:
- `detect(): string` — `APP_ENV` ∈ {dev, staging, prod}؛ غایب/نامعتبر → `prod`.
- `isProd(): bool`, `isDebug(): bool` — debug فقط در dev true (در staging هم false).
- `parseEnvFile(): array` — پارس امن .env برای loader سند D-05/D-06 (بدون eval، بدون export به $_ENV سراسری).
- case-insensitive مقادیر؛ لاگ هشدار یک‌بار برای مقدار ناشناخته (بدون fail، چون fail در prod با مقدار غلط بدتر است).

## 6. پیاده‌سازی (Implementation)

```php
<?php // src/Pure/Core/EnvDetector.php — تشخیص محیط با پیش‌فرض امن
declare(strict_types=1);

namespace Pure\Core;

final class EnvDetector
{
    public const VALID = ['dev', 'staging', 'prod'];
    private static ?string $cached = null;

    public static function detect(): string
    {
        if (self::$cached !== null) { return self::$cached; }
        $raw = getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? ($_SERVER['APP_ENV'] ?? ''));
        $env = strtolower(trim((string) $raw));
        if ($env === '' ) { $env = 'prod'; }
        if (!in_array($env, self::VALID, true)) {
            error_log("env: unknown APP_ENV '{$env}' — falling back to prod");
            $env = 'prod';
        }
        return self::$cached = $env;
    }

    public static function isProd(): bool { return self::detect() === 'prod'; }
    public static function isDebug(): bool { return self::detect() === 'dev'; }

    /** پارس دستی .env — بدون eval، بدون بازنویسی متغیر موجود */
    /** @return array<string,string> */
    public static function parseEnvFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) { return []; }
        $out = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) { continue; }
            $pos = strpos($line, '=');
            if ($pos === false) { continue; }
            $key = trim(substr($line, 0, $pos));
            $val = trim(substr($line, $pos + 1));
            if ($key === '') { continue; }
            $out[$key] = $val;
        }
        return $out;
    }
}
```

نمونه‌ی اتصال در FPM pool (سند D-03) و CLI:
```ini
; pool.d/pure.conf
env[APP_ENV] = prod
```

```php
// Front Controller — رفتار مشروط به محیط
$debug = EnvDetector::isDebug();
ini_set('display_errors', $debug ? '1' : '0');
ini_set('error_log', EnvDetector::isProd()
    ? '/var/www/app/shared/var/logs/error.log'
    : 'php://stderr');
```

## 7. مثال استفاده (Usage)
```bash
bin/php -r 'require "src/autoload.php"; use Pure\Core\EnvDetector;
echo "APP_ENV unset → ", EnvDetector::detect(), PHP_EOL;'
# انتظاری: APP_ENV unset → prod     (پیش‌فرض امن)

APP_ENV=dev bin/php -r 'require "src/autoload.php"; use Pure\Core\EnvDetector;
echo EnvDetector::detect(), " debug=", var_export(EnvDetector::isDebug(), true), PHP_EOL;'
# انتظاری: dev debug=true

APP_ENV=hacker bin/php -r 'require "src/autoload.php"; use Pure\Core\EnvDetector;
echo EnvDetector::detect(), PHP_EOL;'
# انتظاری: prod  (+ هشدار در error_log)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- نتایج cache می‌شوند؛ تغییر APP_ENV در میانه‌ی request اثر ندارد (عمداً — سازگاری pwe request).
- اگر اپ چند tenant با محیط‌های مختلف روی یک FPM دارد، به‌جای APP_ENV سراسری از config per-vhost استفاده کنید.
- `getenv` در برخی SAPI مقدار صفر-length را متفاوت برمی‌گرداند؛ کد بالا آن را prod می‌گیرد (درست).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط php.net توابع هسته)
- [ ] سازگار با PHP 8.x (strict_types، readonly-style static cache)
- [ ] اجراشدنی با bin/php (هر سه سناریوی Usage با bin/php)
- [ ] امن (پیش‌فرض prod، مقدار ناشناخته → prod، بدون افشای جزئیات)
- [ ] منبع حقیقت واحد: فقط APP_ENV
- [ ] پارس .env بدون eval و بدون override متغیر موجود

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.getenv.php
- php.net: https://www.php.net/manual/en/reserved.variables.server.php
- سند D-05 (Config per Env)، سند D-06 (Secrets)، سند H-47 (Error Handling Security).
