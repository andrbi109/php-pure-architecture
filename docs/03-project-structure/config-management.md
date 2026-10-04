# PS-03 — مدیریت Config

## 1. هدف (Purpose)
این سند چرخه‌ی کامل پیکربندی را تعریف می‌کند: ترتیب بارگذاری «پایه → محیط → .env → getenv»، پارسر .env دستی، اعتبارسنجی fail-fast در Boot، و قواعد مدیریت Secret. پیاده‌سازی مرجع `Pure\Core\Config` در `scaffolds/config.php` است؛ این سند نحوه‌ی سیم‌کشی آن در Boot پروژه را با کد کامل نشان می‌دهد. نتیجه: پیکربندی خطادار در Boot می‌میرد، نه در عمق runtime؛ و Secret فقط از لایه‌ی process خوانده می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 به‌صورت `bin/php`؛ ساختار PS-01 و autoloader سند PS-02.
- `scaffolds/config.php` کپی در `src/Pure/Core/Config.php` (نگاشت `Pure\` مطابق PS-02).
- خواندن سند S-43 (مدیریت Secret) و `templates/env-config.json` برای فهرست کلیدهای محیط.

## 3. مفهوم (Concept)
پیکربندی چهار لایه دارد و هر لایه فقط لایه‌ی پایین‌تر را override می‌کند: (۰) متغیر واقعی process (`APP_ENV` از shell/CI) — بالاترین اولویت برای انتخاب محیط؛ (۱) `config/config.php` پایه با مقادیر امن؛ (۲) `config/{env}.php` — override محیطی (dev/prod)؛ (۳) فایل `.env` برای Secretها که با `putenv` به process تزریق می‌شود ولی کلید موجود getenv را بازنویسی نمی‌کند؛ و (۴) در زمان خواندن، مقدار حساس با `Config::env()` مستقیماً از process گرفته می‌شود.

اعتبارسنجی fail-fast یعنی در Boot، فهرست کلیدهای الزامی با `validate()` چک می‌شود و نبودشان استثنا می‌دهد تا درخواست اول با خطای مبهم نرسد. تفکیک کلیدی دیگر: داده‌ی غیرحساس (نام اپ، پرچم debug، host دیتابیس) در آرایه‌ی Config می‌ماند و Secret (رمز دیتابیس، کلید API) فقط در process و فقط با `env()` خوانده می‌شود تا در dump/error log آرایه فاش نشود (سند S-43).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه‌ی ذخیره‌ی Secret | مزیت | ریسک | تصمیم |
|---|---|---|---|
| فایل .env خارج از webroot + chmod 600 | ساده، بدون ابزار، ماندگار | فراموش‌شدن chmod/commit | انتخاب پیش‌فرض sandbox |
| متغیر process مستقیم (shell/CI) | هیچ فایلی روی دیسک | نیاز به setup هر نشست | انتخاب در CI/تولید |
| Secret داخل config.php | سریع‌ترین | با dump آرایه/commit لو می‌رود | ممنوع (S-43) |
| Vault/KMS خارجی | چرخش و audit | وابستگی خارجی | خارج از محدوده‌ی این مخزن |

مقایسه با جایگزین کل: کتابخانه‌های dotfile parser ویژگی‌های بیشتری دارند (interpolation، multiline)؛ پارسر ما ~۲۰ خط برای «KEY=value + نقل‌قول + کامنت» کافی است و attack surface صفر دارد — البته محدودیت‌هایش صریح مستند می‌شود (§8).

## 5. طراحی (Design)
```
Boot (config/boot.php)
├─ 0) $env = Config::env('APP_ENV', 'dev')        ← لایه‌ی process
├─ 1) Config->load('config/config.php')           ← پایه (آرایه‌ی PHP)
├─ 2) Config->load("config/{$env}.php")           ← override محیط (اگر هست)
├─ 3) Config->loadEnv('<root>/.env')              ← Secretها → putenv (بدون بازنویسی موجود)
├─ 4) Config->validate([...کلیدهای الزامی])       ← fail-fast: نبود = RuntimeException در Boot
└─ 5) مصرف:  غیرحساس = $config->get('db.host')  |  حساس = Config::env('DB_PASSWORD')
```

تصمیم‌ها: (۱) Config فقط آرایه‌ی خالص برمی‌گرداند؛ هیچ منطقی در فایل config نیست. (۲) `.env` فقط به process می‌رود، نه به آرایه‌ی Config — تا لاگ خطا/Profiler آرایه را dump کند Secret دیده نشود. (۳) `require('db.dsn')` به‌جای `get` برای کلیدهایی که بدونشان اپ بی‌معناست. (۴) مقدار حساس هرگز در log/print کامل نمی‌آید؛ در تشخیصی فقط ماسک می‌شود.

## 6. پیاده‌سازی (Implementation)

### 6.1) فایل پایه — `config/config.php`
```php
<?php declare(strict_types=1);
/** پایه‌ی پیکربندی — فقط آرایه؛ هرگز Secret در این فایل (سند S-43) */
return [
    'app'      => ['name' => 'پروژه‌ی خالص', 'debug' => true, 'locale' => 'fa_IR'],
    'db'       => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'app', 'user' => 'app', 'charset' => 'utf8mb4'],
    'security' => ['session_cookie' => 'ps_session', 'csrf_secret' => 'change-me-in-prod'],
];
```

### 6.2) Boot کامل — `config/boot.php`
```php
<?php declare(strict_types=1);
/** نقطه‌ی یگانه‌ی بارگذاری پیکربندی (سند PS-03) — ترتیب: process → پایه → محیط → .env → env() */
require dirname(__DIR__) . '/src/autoload.php';        // autoloader دستی (سند PS-02)
use Pure\Core\Config;                                   // از scaffolds/config.php

$env    = Config::env('APP_ENV', 'dev');                // 0) لایه‌ی process — بالاترین اولویت
$config = new Config();
$config->load(__DIR__ . '/config.php');                 // 1) پایه
$config->load(__DIR__ . "/{$env}.php");                 // 2) override محیطی (dev.php/prod.php — اختیاری)
$config->loadEnv(dirname(__DIR__) . '/.env');           // 3) Secretها → putenv؛ کلید موجود بازنویسی نمی‌شود

// 4) اعتبارسنجی fail-fast — نبود کلید کلیدی = مرگ در Boot با پیام دقیق
$config->validate(['app.name', 'app.debug', 'db.host', 'db.name', 'security.session_cookie']);

// 5) مصرف: غیرحساس از آرایه؛ حساس فقط از process با env()
$appName = $config->require('app.name');                // require: نبود = استثنا (تکرار fail-fast)
$debug   = (bool) $config->get('app.debug', false);
$dbPass  = (string) Config::env('DB_PASSWORD', '');

printf("app=%s env=%s debug=%s dbPass=%s\n",
    $appName, $env, $debug ? 'on' : 'off',
    $dbPass === '' ? '(خالی)' : substr($dbPass, 0, 3) . '***');  // ماسک Secret در خروجی (S-43)
```

### 6.3) نمونه‌ی `.env` — ریشه‌ی پروژه، خارج از webroot
```ini
# .env — chmod 600 — هرگز commit نشود (سند S-43)
APP_ENV=dev
DB_PASSWORD="s3cr3t-p@ss"
PAYMENT_API_KEY=sk_test_123
```

### 6.4) پارسر دستی `.env` — رفتار مرجع (خلاصه از `scaffolds/config.php::loadEnv`)
```php
<?php declare(strict_types=1);
// قرارداد پارسر: خطوط KEY=value؛ # کامنت؛ نقل‌قول دوتایی/تکی حذف می‌شود؛
// کلیدی که از قبل در process هست بازنویسی نمی‌شود (اولویت با shell/CI).
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#')) { continue; }
    $pos  = strpos($line, '=');
    if ($pos === false) { continue; }                   // خط ناقص: رد بی‌صدا
    [$key, $value] = [trim(substr($line, 0, $pos)), trim(substr($line, $pos + 1))];
    if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'")
        && str_ends_with($value, $value[0])) { $value = substr($value, 1, -1); }
    if (getenv($key) === false) { putenv("{$key}={$value}"); }
}
```

## 7. مثال استفاده (Usage)
```bash
mkdir -p /tmp/ps03/{config,src/Pure/Core}
cp scaffolds/config.php /tmp/ps03/src/Pure/Core/Config.php
# config.php و boot.php و .env را مطابق §6 در /tmp/ps03 بگذارید (autoload: Pure\ → src/Pure)
bin/php /tmp/ps03/config/boot.php
# خروجی انتظاری:
# app=پروژه‌ی خالص env=dev debug=on dbPass=s3c***

# اولویت لایه‌ی process روی .env:
DB_PASSWORD=zzz APP_ENV=dev bin/php /tmp/ps03/config/boot.php
# app=پروژه‌ی خالص env=dev debug=on dbPass=zzz***   ← getenvِ موجود بازنویسی نشد

# fail-fast — کلید حذف‌شده از config.php:
bin/php /tmp/ps03/config/boot.php
# Uncaught RuntimeException: config validation failed, missing: db.host
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پارسر .env دستی: interpolation (`${VAR}`)، multiline و export را پشتیبانی نمی‌کند؛ کلید تکراری = آخری می‌برد (با `getenv` چک بازنویسی).
- مقدار با `=` داخلش درست parse می‌شود (split از اولین =) ولی فاصله‌ی داخل مقدار بدون نقل‌قول truncate نمی‌شود — ولی نقل‌قول ناهمسان نادیده گرفته می‌شود.
- `putenv` فقط در همان process اثر دارد؛ برای PHP-FPM هر worker پس از restart مقدار را دوباره از .env می‌گیرد.
- Secret در متغیرهای process برای همان process قابل خواندن است (phpinfo/debug leak) — `expose_php` و ابزارهای debug در prod خاموش شوند (S-43).
- تغییر config در runtime (hot reload) پشتیبانی نمی‌شود؛ به‌عمد — fail-fast و یک‌بار بارگذاری در Boot.
- فایل dev.php اگر Secret دارد در gitignore باشد؛ قاعده: فایل‌های config عمومی بدون Secret.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] Secretها فقط از `Config::env()` خوانده و در هر خروجی/لاگ ماسک می‌شوند

## 10. منابع و ارجاعات (References)
- putenv: https://www.php.net/manual/en/function.putenv.php
- getenv: https://www.php.net/manual/en/function.getenv.php
- Runtime Configuration (فایل‌های ini و ترتیب): https://www.php.net/manual/en/configuration.php
- Context options برای فایل‌ها: https://www.php.net/manual/en/context.file.php
- توابع فایل: https://www.php.net/manual/en/ref.filesystem.php
