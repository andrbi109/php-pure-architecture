# C-28 — Config Manager

## 1. هدف (Purpose)
این سند منطق کامپوننت Config را مستند می‌کند: بارگذاری فایل‌های PHP، پارسر دستی `.env`، مقادیر پیش‌فرض، override محیطی، و اعتبارسنجی در Boot با fail-fast. پیاده‌سازی مرجع `Pure\Core\Config` در `scaffolds/config.php` است و ترتیب بارگذاری مطابق سند PS-03 است. هدف: پیکربندی خطادار در Boot بمیرد، نه در عمق runtime؛ و Secret هیچ‌گاه وارد آرایه‌ی Config نشود (سند S-43).

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 با `bin/php`؛ autoloader سند PS-02.
- کپی `scaffolds/config.php` در `src/Pure/Core/Config.php`.
- مطالعه‌ی `docs/03-project-structure/config-management.md` (PS-03) و سند S-43 (مدیریت Secret) و `templates/env-config.json`.

## 3. مفهوم (Concept)
Config دو مخزن جدا دارد: (۱) آرایه‌ی `items` با dot-notation (`db.host`) که فقط داده‌ی غیرحساس را نگه می‌دارد و با `load()` از فایل‌های PHP پر می‌شود — فایل بعدی فقط کلیدهای موجود را merge عمیق و override می‌کند؛ (۲) متغیرهای process با `putenv` که پارسر `.env` آن‌ها را تزریق می‌کند و خواندنشان فقط با `Config::env()` انجام می‌شود. دلیل تفکیک: آرایه‌ی Config در error page و لاگ dump می‌شود؛ Secret در process ولی خارج از آرایه، سطح انتشار کمتری دارد (S-43).

پارسر `.env` دستی فقط سه چیز می‌فهمد: `KEY=value`، کامنت با `#`، و نقل‌قول‌های یک/دوگانه. اگر کلید از قبل با `getenv` موجود باشد، بازنویسی نمی‌شود — یعنی متغیر واقعی process (shell/CI) همیشه از فایل `.env` قوی‌تر است.

اعتبارسنجی fail-fast یعنی فهرست کلیدهای الزامی در Boot با `validate()` چک می‌شود و نبودشان یک `RuntimeException` با لیست کامل کلیدهای گم‌شده می‌دهد؛ همچنین `require()` برای خواندن الزامی تک‌کلید استفاده می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| منبع پیکربندی | اولویت | مناسب برای | ریسک |
|---|---|---|---|
| متغیر process (getenv) | بالاترین | APP_ENV در shell/CI | باید در هر محیط set شود |
| config/{env}.php | بالا | تفاوت dev/prod (debug, host) | فایل فراموش‌شده → مقدار پایه |
| config/config.php (پایه) | متوسط | مقادیر امن پیش‌فرض | هرگز Secret در آن (S-43) |
| فایل .env (putenv) | برای Secretها | رمز DB، کلید API | chmod/commit اشتباه |
| مقدار inline در `get(key, $default)` | پایین‌ترین | fallbackهای بی‌ضرر | پنهان شدن پیکربندی واقعی |

مقایسه با جایگزین کل: کتابخانه‌های dotenv/cfg با YAML/TOML امکانات بیشتری دارند (interpolation، multi-line)؛ پارسر ما ~۱۵ خط، صفر وابستگی و attack surface کم دارد. Secret در YAML ورودی‌های پارسر بیشتر و ریسک اجرای قالب (template injection در برخی پارسرها) بالا می‌رود — رد.

## 5. طراحی (Design)
```
Boot (config/boot.php) — نقطه‌ی یگانه‌ی بارگذاری (PS-03)
├─ 0) $env = Config::env('APP_ENV', 'dev')       ← process بالاتر از همه
├─ 1) Config->load('config/config.php')          ← پایه (آرایه‌ی PHP خالص)
├─ 2) Config->load("config/{$env}.php")          ← override محیط (merge عمیق)
├─ 3) Config->loadEnv('<root>/.env')             ← Secretها → putenv؛ بدون بازنویسی موجود
├─ 4) Config->validate(['app.name','db.dsn',...])← fail-fast: لیست کاملِ گم‌شده‌ها
└─ 5) مصرف:  غیرحساس = $config->get('db.host')
             حساس       = Config::env('DB_PASSWORD')   ← هرگز در آرایه (S-43)
```
تصمیم‌ها: (۱) فایل‌های config فقط آرایه برمی‌گردانند — هیچ منطق/کد اجرایی. (۲) merge عمیق با `array_key_exists` نه `+`، تا کلیدهای تو در تو حفظ شوند. (۳) نبودِ فایل `.env` یا `config/{env}.php` خطا نیست (`is_file` چک می‌شود) — نبودِ کلیدِ الزامی خطاست. (۴) چاپ/لاگ مقادیر حساس فقط با ماسک (`substr(...,0,3).'***'`).

## 6. پیاده‌سازی (Implementation)
فایل `config/config.php` — فقط آرایه؛ هرگز Secret (سند S-43):
```php
<?php
declare(strict_types=1);
return [
    'app' => ['name' => 'Pure App', 'debug' => false],
    'db'  => ['host' => '127.0.0.1', 'dsn' => 'sqlite:/data/app.sqlite'],
];
```
فایل `config/boot.php` — نقطه‌ی یگانه‌ی بارگذاری (PS-03):
```php
<?php
declare(strict_types=1);

namespace App\Boot;

use Pure\Core\Config;

final class Boot
{
    public static function config(): Config
    {
        $config = new Config();
        $env = Config::env('APP_ENV', 'dev');                     // لایه‌ی process
        $config->load(__DIR__ . '/config.php');                   // پایه
        $config->load(__DIR__ . "/config/{$env}.php");            // override محیط (اگر هست)
        $config->loadEnv(dirname(__DIR__, 2) . '/.env');          // Secretها → putenv
        $config->validate(['app.name', 'db.dsn']);                // fail-fast
        $debug = (bool) $config->get('app.debug', false);         // پیش‌فرض در لحظه‌ی خواندن
        $pass  = (string) Config::env('DB_PASSWORD', '');         // Secret فقط از process
        return $config; // $pass فقط همین‌جا در PdoFactory مصرف می‌شود؛ در آرایه ذخیره نمی‌شود
    }
}
```
نمونه‌ی `.env` (chmod 600، خارج از webroot، بدون commit — سند S-43):
```dotenv
# .env
DB_PASSWORD="s3cret"
```

## 7. مثال استفاده (Usage)
```bash
# فایل: examples/c28-config-demo.php — با APP_ENV=prod اجرا کنید:
APP_ENV=prod bin/php examples/c28-config-demo.php
```
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';
use Pure\Core\Config;
$c = new Config();
$c->load(__DIR__ . '/config.php');            // ['app'=>['name'=>'Pure App','debug'=>false]]
$c->set('app.debug', false);                  // override دستی (تست)
var_dump($c->get('app.name'));                // string(8) "Pure App"
var_dump($c->get('cache.ttl', 60));           // int(60) — کلید غایب → پیش‌فرض
$c->validate(['app.name']);                   // OK
try { $c->require('mail.api_key'); } catch (\RuntimeException $e) { echo $e->getMessage(); }
```
خروجی انتظاری:
```
string(8) "Pure App"
int(60)
config: missing required key 'mail.api_key'
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پارسر `.env` export، interpolation (`${VAR}`) و multi-line را نمی‌فهمد؛ نیازی‌ها باید در فایل PHP محیط حل شوند.
- `putenv` مقدار را در همان process می‌گذارد؛ با `disable_functions = putenv` در php.ini کار نمی‌کند.
- فایل‌های PHP با `require` اجرا می‌شوند — هرگز مسیر فایل config را از ورودی کاربر نگیرید؛ مسیرها ثابت در Boot هستند.
- validate فقط «بودنِ کلید» را چک می‌کند، نه نوع/مقدار؛ قواعد نوع با Validator (سند C-29) در Boot اضافه کنید.
- تغییر config بعد از Boot (hot-reload) پشتیبانی نمی‌شود؛ مقادیر در طول request باید immutable بمانند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x (nullable types، readonly-اگزیترنال)
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون eval/exec؛ Secret فقط از process با env() خوانده می‌شود)
- [ ] اختصاصی: اعتبارسنجی fail-fast در Boot لیست کامل کلیدهای گم‌شده را یک‌جا می‌دهد
- [ ] اختصاصی: هیچ Secret در آرایه‌ی Config یا لاگ کامل نمی‌آید (ماسک، سند S-43)

## 10. منابع و ارجاعات (References)
- پیاده‌سازی مرجع: `scaffolds/config.php` — `Pure\Core\Config`
- سند ساختار: `docs/03-project-structure/config-management.md` (PS-03)
- php.net: https://www.php.net/manual/en/function.getenv.php
- php.net: https://www.php.net/manual/en/function.putenv.php
- اسناد مرتبط: S-43 (Secret)، C-24 (Container)، C-29 (Validator)، C-05 (PdoFactory)
