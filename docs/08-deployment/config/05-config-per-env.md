# D-05 — Config per Environment

## 1. هدف (Purpose)
مدیریت پیکربندی هر محیط (dev / staging / prod) با فایل‌های جدا، ترتیب بارگذاری مشخص، و امکان override با متغیرهای محیطی — بدون Composer و بدون YAML/تولیدکننده‌ی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولد `scaffolds/config.php` (کلاس `Pure\Core\Config` با dot-notation و merge).
- تشخیص محیط با سند D-07 (متغیر محیطی `APP_ENV`) — رفع M2-class: کلاس موهومی `EnvDetector` در scaffolds وجود ندارد؛ خواندن `.env` با API واقعی `Config::loadEnv`.
- `.env` با permissions امن طبق سند D-06.

## 3. مفهوم (Concept)
پیکربندی به دو دسته تقسیم می‌شود: **مقادیر پایه** که همه‌ی محیط‌ها دارند (`config/default.php`) و **فایل محیط** که فقط تفاوت‌ها را دارد (`config/dev.php`، `config/prod.php`). ترتیب بارگذاری از کم‌خاصیت به پرخاصیت است:

```
default.php  →  {env}.php  →  .env (secrets)  →  getenv() (override نهایی)
```

هر فایل بعدی فقط کلیدهای موجود را override می‌کند. متغیر محیطی با نام `APP_<KEY>` (نقطه→زیرخط، حروف بزرگ) بالاترین اولویت دارد تا در container/PaaS بدون ویرایش فایل بتوان تنظیم کرد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| یک فایل + شرط env | فایل کمتر | پرشده از if، خوانایی کم | رد |
| فایل جدا per env | صریح، diffable، merge ساده | تعداد فایل بیشتر | ✅ انتخاب |
| YAML/INI + پارسر | پرتقاضا | پارسر خارجی یا دست‌سازِ شکننده | رد |
| فقط getenv | سادگی container | بدون پیش‌فرض، خطای runtime زیاد | رد |

مقایسه با جایگزین: dotfiles سبک مثل `.env` + فایل PHP خوب است چون فایل PHP با `return [...]` بدون پارسر سریع‌ترین حالت و opcache‌پذیر است؛ YAML به پارسر نیاز دارد که نقض Zero-Dependency است.

## 5. طراحی (Design)
- `config/default.php`: مقادیر غیر حساس + پیش‌فرض‌های امن.
- `config/{env}.php`: تفاوت محیط؛ در prod مقدار `debug=false` و `log_level=warning`.
- اسرار از فایل پیکربندی خارج می‌شوند و فقط از `.env`/`getenv` تزریق می‌گردند (D-06).
- اعتبارسنجی در Boot: کلیدهای الزامی با `Config::require()` چک می‌شوند (سند C-28) — fail-fast.

## 6. پیاده‌سازی (Implementation)

```php
<?php // config/default.php — مقادیر پایه همه‌ی محیط‌ها
declare(strict_types=1);
return [
    'app' => ['name' => 'PureApp', 'locale' => 'fa', 'url' => 'https://example.com'],
    'db' => ['dsn' => '/var/www/app/shared/var/app.sqlite', 'readonly' => false],
    'log' => ['level' => 'info', 'path' => '/var/www/app/shared/var/logs/app.log'],
    'debug' => false,          // پیش‌فرض امن: prod-like
];
```

```php
<?php // config/dev.php — فقط تفاوت‌های dev
declare(strict_types=1);
return [
    'debug' => true,
    'db' => ['dsn' => __DIR__ . '/../var/app-dev.sqlite'],
    'log' => ['level' => 'debug'],
];
```

```php
<?php // config/prod.php
declare(strict_types=1);
return [
    'debug' => false,
    'log' => ['level' => 'warning'],
];
```

```php
<?php // src/App/Support/EnvConfigLoader.php — loader کامل با override
declare(strict_types=1);

namespace App\Support;

use Pure\Core\Config;

final class EnvConfigLoader
{
    public static function load(Config $cfg, string $root): Config
    {
        $env = getenv('APP_ENV') ?: 'production';           // تشخیص محیط (D-07) — رفع M2-class: EnvDetector موهومی بود
        $cfg->load("$root/config/default.php");
        $cfg->load("$root/config/{$env}.php");              // فایل محیط override می‌کند
        $envFile = "$root/config/.env";
        $cfg->loadEnv($envFile);                            // secrets از .env — API واقعی Config (رفع M2-class)
        // override نهایی: APP_DB__DSN=... → db.dsn
        foreach ($_SERVER as $key => $val) {
            if (str_starts_with((string) $key, 'APP_') && $key !== 'APP_ENV') {
                $cfg->set(str_replace('__', '.', strtolower(substr((string) $key, 4))), $val);
            }
        }
        foreach (['app.name', 'db.dsn', 'log.path'] as $req) { $cfg->require($req); }
        return $cfg;
    }
}
```

فراخوانی در Front Controller:
```php
$cfg = EnvConfigLoader::load(new Config(), dirname(__DIR__, 2));
```

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "src/autoload.php";
use App\Support\EnvConfigLoader; use Pure\Core\Config;
$c = EnvConfigLoader::load(new Config(), getcwd());
echo $c->get("debug") ? "dev-mode\n" : "prod-mode\n";
echo $c->get("db.dsn"), "\n";'
```
خروجی انتظاری در dev: `dev-mode` + مسیر sqlite محلی؛ اجرای دوم با override:
```bash
APP_DEBUG=true APP_DB__DSN=/tmp/other.sqlite bin/php -r '... '
# انتظاری: prod-mode (اگر APP_ENV=prod) ولی dsn=/tmp/other.sqlite — override محیطی کار کرد
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- فایل‌های config را opcache می‌کند؛ در prod با `validate_timestamps=0` تغییر فایل نیاز به reload دارد (D-03).
- dot-notation فقط تا دو سطح عمق در نام متغیر محیطی (`__`) پشتیبانی می‌شود؛ کلیدهای عمیق‌تر را دستی set کنید.
- هرگز مقادیر حساس را در `default.php` ننویسید؛ آن‌ها فقط از .env می‌آیند (D-06).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط Config scaffold، بدون پارسر YAML)
- [ ] سازگار با PHP 8.x (readonly/strict types)
- [ ] اجراشدنی با bin/php (مثال Usage با bin/php اجرا می‌شود)
- [ ] امن (پیش‌فرض prod-like، fail-fast با require، secrets خارج فایل کد)
- [ ] ترتیب بارگذاری مستند: default → env → .env → getenv
- [ ] override با APP_* در محیط container کار می‌کند

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.getenv.php
- php.net: https://www.php.net/manual/en/language.constants.php
- سند C-28 (Config Manager)، سند D-06 (Secrets)، سند D-07 (Env Detection).
