# D-17 — Scheduler / Cron

## 1. هدف (Purpose)
اجرای زمان‌بندی‌شده کارهای پس‌زمینه با «فقط یک» ورودی Cron و جلوگیری قطعی از اجرای هم‌زمان (Overlap) با قفل فایل، به‌طوری که منطق زمان‌بندی در اپلیکیشن نگهداری و Cron فقط تریگر باشد.

## 2. پیش‌نیازها (Prerequisites)
- crond فعال روی سرور (`crontab -e` برای کاربر سرویس)
- `scaffolds/mutex.php` با کلاس `Pure\Infra\FileMutex`
- `scaffolds/logger.php` برای لاگ ساخت‌یافته
- مطالعه سند 49-scheduler.md (`docs/04-core-components/infra/49-scheduler.md`)

## 3. مفهوم (Concept)
مقابل الگوی پراکنده (چند خط Cron برای چند Job)، اینجا «یک ورودی Cron در هر دقیقه» تنها تریگر است و تعیین اینکه کدام Job اکنون سررسید دارد در فایل Schedule اپلیکیشن تعریف می‌شود. مزایا:
- منطق زمان‌بندی نسخه‌پذیر (versioned) و تست‌پذیر است
- قفل Mutex جلوی Overlap را حتی وقتی Cron دوبار اجرا شود یا اجرا کندتر از یک دقیقه باشد می‌گیرد
- اجرای دستی و تست همان مسیر در محیط توسعه با `bin/php` ممکن است
قفل از `scaffolds/mutex.php` می‌آید: acquisition ناموفق یعنی نمونه قبلی فعال است و اجرای جدید بی‌صدا رد می‌شود (خروج با کد 0 تا Cron هشدار تولید نکند).

## 4. تحلیل گزینه‌ها (Trade-offs)

| رویکرد | کنترل Overlap | نسخه‌پذیری | تعداد ورودی Cron |
|---|---|---|---|
| یک Cron + Schedule داخلی + Mutex (این سند) | قفل فایل | بله | ۱ |
| چند خط Cron مستقیم برای هر Job | نامطمئن | خیر | N |
| Daemon زمان‌بند دائمی | با قفل | بله | ۰ (اما نگهداری پردازش — سند D-16) |
| systemd timer برای هر Job | خودکار | در فایل unit | N |

مقایسه با جایگزین: systemd timer هم‌دقت Cron است ولی تعریف Job در فایل unit می‌ماند و تست واحد دشوارتر می‌شود؛ رویکرد این سند همه‌چیز را در PHP نگه می‌دارد و Cron را به حداقل ممکن می‌رساند — یک خط که هرگز تغییر نمی‌کند.

## 5. طراحی (Design)
- فایل `config/schedule.php` آرایه‌ای از Jobهاست: `name`، فیلدهای سررسید (`every_minutes` یا `at_hour`/`at_minute`/`on_weekday`)، `run` (closure خالص)
- `bin/scheduler.php`: قفل FileMutex → خواندن Schedule → اجرای Jobهای سررسید → لاگ نتیجه
- شکست یک Job به Jobهای بعدی آسیب نمی‌زند (try/catch مستقل برای هر Job)
- Timeout قفل 50 ثانیه تا اگر اجرا بیش از یک دقیقه شد، تیک بعدی رد شود نه صف شود

## 6. پیاده‌سازی (Implementation)
`bin/scheduler.php`:

```php
<?php
declare(strict_types=1);
// bin/scheduler.php — تنها ورودی Cron + قفل Mutex (ارجاع scaffolds/mutex.php)
require __DIR__ . '/../src/autoload.php';

use Pure\Infra\FileMutex;

$schedule = require __DIR__ . '/../config/schedule.php';
$mutex    = new FileMutex(__DIR__ . '/../storage/locks/scheduler.lock', 50);

if (!$mutex->acquire()) {
    echo "[SCHED] اجرای قبلی هنوز فعال است؛ رد شد\n";
    exit(0); // کد موفق تا Cron هشدار ندهد
}

function due(array $job, int $now): bool {
    $every = (int) ($job['every_minutes'] ?? 0);
    if ($every > 0) {
        return ($now % ($every * 60)) < 60;
    }
    $h = (int) date('G', $now);
    $m = (int) date('i', $now);
    $w = (int) date('w', $now); // 0=یکشنبه
    if (isset($job['at_hour']) && $h !== (int) $job['at_hour']) return false;
    if (isset($job['at_minute']) && $m !== (int) $job['at_minute']) return false;
    if (isset($job['on_weekday']) && $w !== (int) $job['on_weekday']) return false;
    return true;
}

foreach ($schedule as $job) {
    if (!due($job, time())) { continue; }
    $name  = (string) $job['name'];
    $start = microtime(true);
    try {
        ($job['run'])();
        printf("[SCHED] %s OK (%.0fms)%s", $name, (microtime(true) - $start) * 1000, PHP_EOL);
    } catch (Throwable $e) {
        printf("[SCHED] %s FAIL: %s%s", $name, $e->getMessage(), PHP_EOL);
    }
}
$mutex->release();
exit(0);
```

`config/schedule.php`:

```php
<?php
declare(strict_types=1);
return [
    ['name' => 'demo-ping', 'every_minutes' => 15, 'run' => static function (): void {
        echo '[JOB] demo-ping در ' . date('c') . " اجرا شد\n";
    }],
    ['name' => 'nightly-backup', 'at_hour' => 3, 'at_minute' => 30,
        'run' => static function (): void {
            // اجرای بکاپ شبانه (سند D-14) — بدون فراخوانی باینری از PHP
            require_once __DIR__ . '/../bin/backup.php';
        },
    ],
    ['name' => 'metrics-flush', 'every_minutes' => 5, 'run' => static function (): void {
        // شمارنده‌های سند D-21 را فلاش کند
    }],
];
```

خط Crontab (تنها ورودی لازم):

```bash
# crontab -e (کاربر سرویس)
* * * * * cd /var/www/app/current && /var/www/app/bin/php bin/scheduler.php >> storage/logs/scheduler.log 2>&1
```

## 7. مثال استفاده (Usage)

```bash
bin/php bin/scheduler.php
# خروجی انتظاری:
# [SCHED] demo-ping OK (12ms)
bin/php bin/scheduler.php   # اجرای هم‌زمان دومین نمونه در ترمینال دیگر:
# خروجی انتظاری: [SCHED] اجرای قبلی هنوز فعال است؛ رد شد
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- دقت زمان‌بندی حداکثر یک دقیقه است (محدودیت ذاتی Cron)
- اجرای از‌دست‌رفته در قطعی سرور جبران نمی‌شود (catch-up نداریم)
- Timeout قفل (50s) باید از بیشترین زمان Job کمتر از 60s باشد
- در چندسروری، قفل فایل باید روی دیسک مشترک باشد یا فقط یک سرور این Cron را داشته باشد
- Jobها نباید خودشان فرآیند سنگین بیرونی spawn کنند؛ کارهای سنگین به صف (سند D-16) سپرده شوند

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (قفل Mutex + ایزوله‌سازی خطای هر Job + خروج کد 0 در Overlap)
- [ ] هرگز دو نمونه Scheduler هم‌زمان اجرا نمی‌شوند

## 10. منابع و ارجاعات (References)
- php.net/manual/en/function.time.php
- php.net/manual/en/function.date.php
- مخزن: scaffolds/mutex.php، scaffolds/logger.php، سند 49-scheduler.md
