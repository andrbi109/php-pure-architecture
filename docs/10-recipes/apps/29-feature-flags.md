# R-29 — Feature Flags

## 1. هدف (Purpose)
تعریف و ارزیابی پرچم‌های قابلیت (Feature Flags) با انتشار کلی/درصدی/کاربران‌خاص، Override امن در محیط توسعه و لاگ تصمیم‌ها. هدف، روشن‌وخاموش‌کردن قابلیت‌ها بدون Deploy و با رفتار پایدار برای هر کاربر.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `declare(strict_types=1)` در همه‌ی فایل‌ها.
- scaffoldهای `feature-flags.php` (`Pure\Infra\FeatureFlags`)، `config.php` و `logger.php`.
- شناسه‌ی کاربر جاری از نشست (`session.php`) یا شناسه‌ی ناشناس؛ اجرای همه‌چیز با `bin/php`.

## 3. مفهوم (Concept)
هر پرچم یک کلید با تعریف `{enabled, percentage, users}` است. ارزیابی سه لایه دارد: Override (تست/dev)، تعریف صریح کاربران، و انتشار درصدی پایدار — درصد بر اساس `crc32(user_id) % 100` محاسبه می‌شود تا یک کاربر همیشه همان سبد را بگیرد (بدون «چشمک‌زدن» بین دو نسخه). پرچم ناشناخته پیش‌فرض `false` است (fail-closed). Override فقط وقتی `APP_ENV=dev` است از پارامتر Query پذیرفته می‌شود و هر تصمیم با Logger ثبت می‌شود تا سوال «چرا این کاربر قابلیت را دید؟» پاسخ‌پذیر باشد.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | هزینه | کاربرد |
| --- | --- | --- | --- |
| فایل config پرچم‌ها (انتخاب) | بدون DB، مرور در Git | تغییر = Deploy فایل | sandbox و اپ کوچک |
| جدول DB پرچم‌ها | تغییر بدون Deploy | کش‌پاک‌سازی و هم‌روندی | اپ بزرگ‌تر |
| CRC32 برای سبد درصدی | پایدار و سریع | توزیع تقریبی (نه دقیق) | انتشار تدریجی |
| random در هر ارزیابی | توزیع یکنواخت | رفتار ناپایدار per request | هرگز |

## 5. طراحی (Design)
فایل‌ها: `config/flags.php` (تعریف‌ها)، `src/Flags/FlagService.php` (پوشش سرویس + لاگ) و `src/Flags/DevOverrides.php` (Override فقط dev). جریان: Request → `DevOverrides` (در dev فقط) → `FlagService::enabled($name, $ctx)` → لاگ تصمیم → نتیجه به Controller. لاگ شامل نام پرچم، هش کوتاه شناسه‌ی کاربر (نه خودِ ID برای حفظ حریم خصوصی) و نتیجه است.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — تعریف پرچم‌ها
```php
<?php declare(strict_types=1);
// config/flags.php
return [
    'new-dashboard' => ['enabled' => true, 'percentage' => 25],   // ۲۵٪ تدریجی
    'beta-search'   => ['enabled' => true, 'users' => [42, 99]],  // کاربران صریح
    'dark-mode'     => ['enabled' => false],                      // خاموش
];
```

### گام ۲ — سرویس با لاگ تصمیم
```php
<?php declare(strict_types=1);
namespace App\Flags;
use Pure\Infra\FeatureFlags;
use Pure\Logging\Logger;
final class FlagService
{
    public function __construct(
        private readonly FeatureFlags $flags,
        private readonly Logger $log,
        private readonly bool $verbose = true,
    ) {}
    public function enabled(string $name, array $context = []): bool
    {
        $result = $this->flags->enabled($name, $context);
        if ($this->verbose) {
            // هش کوتاه شناسه‌ی کاربر — بدون ذخیره‌ی خودِ ID (حریم خصوصی)
            $uid = hash('sha256', (string) ($context['user_id'] ?? 'anon'));
            $this->log->info('flag decision', ['flag' => $name, 'user' => substr($uid, 0, 8), 'on' => $result]);
        }
        return $result;
    }
}
```

### گام ۳ — Override فقط در dev
```php
<?php declare(strict_types=1);
// src/Flags/DevOverrides.php
namespace App\Flags;
use Pure\Http\Request;
use Pure\Infra\FeatureFlags;
final class DevOverrides
{
    public function __construct(
        private readonly FeatureFlags $flags,
        private readonly string $env,
    ) {}
    public function apply(Request $req): void
    {
        if ($this->env !== 'dev') { return; } // در prod هیچ Override مسیری وجود ندارد
        foreach (($_GET ?? []) as $key => $value) {
            if (str_starts_with((string) $key, '_flag_')) {
                $name = substr((string) $key, 6);
                if (isset($this->flags->all()[$name])) { // فقط پرچم‌های شناخته‌شده
                    $this->flags->overrideForTests($name, (bool) $value);
                }
            }
        }
    }
}
// مثال dev: /dashboard?_flag_new-dashboard=1
```

### گام ۴ — بوت‌استرپ و اتصال به Pipeline
```php
<?php declare(strict_types=1);
// bootstrap/flags.php
declare(strict_types=1);
use App\Flags\DevOverrides;
use App\Flags\FlagService;
use Pure\Infra\FeatureFlags;
use Pure\Logging\Logger;
$flags = new FeatureFlags(require __DIR__ . '/../config/flags.php');
$flagService = new FlagService($flags, new Logger(__DIR__ . '/../storage/logs/flags.log'));
// در bootstrap HTTP: $pipeline->use(fn($req,$next) => ((new DevOverrides($flags,$config['env']))->apply($req), $next($req)));
```

### گام ۵ — استفاده در Controller
```php
<?php declare(strict_types=1);
// داخل یک Controller نمونه
if ($flagService->enabled('new-dashboard', ['user_id' => $_SESSION['user_id'] ?? null])) {
    return $view->render('dashboard/v2', [], 'layout');
}
return $view->render('dashboard/v1', [], 'layout');
```

### گام ۶ — تست پایداری سبد
```php
<?php declare(strict_types=1);
// tests/FlagStabilityTest.php
declare(strict_types=1);
use Pure\Infra\FeatureFlags;
$flags = new FeatureFlags(['roll' => ['enabled' => true, 'percentage' => 50]]);
$first = $flags->enabled('roll', ['user_id' => '1234']);
$test->case('نتیجه برای یک کاربر پایدار است', function () use ($test, $flags, $first) {
    for ($i = 0; $i < 20; $i++) {
        $test->assertSame($first, $flags->enabled('roll', ['user_id' => '1234']));
    }
});
```

## 7. مثال استفاده (Usage)
```
bin/php scripts/test-runner.php tests/FlagStabilityTest.php
# PASS  نتیجه برای یک کاربر پایدار است
bin/php scripts/serve.php &
curl "http://127.0.0.1:8000/dashboard"            # → نسخه‌ی v1 یا v2 بر اساس سبد کاربر
curl "http://127.0.0.1:8000/dashboard?_flag_new-dashboard=1"  # → فقط در dev: v2 قطعی
tail -n 3 storage/logs/flags.log
# {"level":"info","message":"flag decision","ctx":{"flag":"new-dashboard","user":"9f86d08a","on":true}}
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پردازش‌ها ephemeral هستند؛ Override فقط درون همان درخواست معتبر است و «سوییچ سراسری runtime» نداریم — همه‌چیز با `bin/php` استارت می‌شود.
- سبد درصدی با CRC32 توزیع تقریبی می‌دهد؛ برای آزمون A/B دقیق، اندازه‌گیری آماری لازم است.
- `pdo_sqlite` غایب است؛ اگر پرچم‌ها در DB باشند از MariaDB پورت 13306 یا افزونه‌ی بومی SQLite3.
- پرچم را تا مدت نامعلوم رها نکنید؛ «قبرستان پرچم» را با جست‌وجوی `flags->enabled(` تمیز کنید و Override هرگز در prod از Query نپذیرید (شرط `env !== 'dev'` اجباری است).

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (fail-closed، Override فقط dev، لاگ بی‌PII با هش شناسه)
- [ ] پایداری سبد کاربر با تست خودکار پوشش داده شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.crc32.php — سبد درصدی پایدار
- https://www.php.net/manual/en/function.str-starts-with.php
- https://www.php.net/manual/en/function.hash.php — هش شناسه‌ی کاربر
