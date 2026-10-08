# R-26 — Scheduled Tasks

## 1. هدف (Purpose)
برپایی زمان‌بند وظایف دوره‌ای با «یک ورودی Cron واحد»: ثبت وظایف با فاصله‌ی تکرار، تعیین وظایف واجب‌الاجرا از فایل وضعیت، قفل انحصاری ضد تداخل، لاگ هر اجرا و فرمان گزارش. هدف، زمان‌بندی قابل‌حمل به هر سروری که فقط یک خط cron دارد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `declare(strict_types=1)`؛ اجرا فقط با `bin/php`.
- scaffoldهای `mutex.php` (`Pure\Infra\FileMutex`) و `logger.php`؛ پوشه‌ی قابل‌نوشتن `storage/scheduler`.
- توجه: در sandbox پردازش‌ها ephemeral هستند؛ cron واقعی نداریم — اسکریپت با `bin/php` دستی یا دوره‌ای اجرا می‌شود.

## 3. مفهوم (Concept)
Cron فقط یک ورودی دارد: `* * * * * bin/php scripts/scheduler.php` که هر دقیقه زمان‌بند را صدا می‌زند؛ منطق «کدام وظیفه الان باید اجرا شود» در PHP می‌ماند. زمان‌بند برای هر وظیفه `last_run` را در `state.json` نگه می‌دارد و وقتی `now - last_run >= فاصله` باشد اجرا می‌کند. کل دور داخل `FileMutex::withLock` است تا دو فرآیند هم‌زمان وظیفه را دوبار نزنند. شکست یک وظیفه `last_run` را به‌روز نمی‌کند تا در دور بعد دوباره تلاش شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | هزینه | کاربرد |
| --- | --- | --- | --- |
| یک ورودی cron + زمان‌بند PHP (انتخاب) | مدیریت مرکزی، تست‌پذیر | دقت ±۶۰ ثانیه | استاندارد این Recipe |
| یک ورودی cron برای هر وظیفه | دقت بالاتر | توزیع منطق در crontab | وظایف حساس دقیق |
| حلقه‌ی daemon | دقت ثانیه‌ای | ضد الگوی sandbox/ephemeral | ممنوع |
| اجرای وظیفه با exec | — | ممنوع (exec/shell_exec/…) | هرگز |

## 5. طراحی (Design)
فایل‌ها: `src/Scheduler/Scheduler.php`، `config/tasks.php` (تعریف وظایف)، `scripts/scheduler.php` (ورودی cron) و `scripts/scheduler-run.php` (گزارش CLI). پاکت وظیفه: `{name, everySeconds, fn}`؛ وضعیت: `storage/scheduler/state.json` نقشه‌ی `name → last_run`. جریان: acquire mutex → خواندن state → اجرای وظایف due → ثبت state و لاگ → release.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — تعریف وظایف
```php
<?php declare(strict_types=1);
// config/tasks.php
use Pure\Logging\Logger;
return [
    ['name' => 'cleanup-tmp', 'everySeconds' => 3600, 'fn' => static function (Logger $log): void {
        $removed = 0;
        foreach (glob(__DIR__ . '/../storage/tmp/*') ?: [] as $f) {
            if (is_file($f) && filemtime($f) < time() - 86400) { @unlink($f); $removed++; }
        }
        $log->info('cleanup-tmp', ['removed' => $removed]);
    }],
    ['name' => 'queue-heartbeat', 'everySeconds' => 300, 'fn' => static function (Logger $log): void {
        $log->info('queue-heartbeat', ['pending' => count(glob(__DIR__ . '/../storage/queue/pending/*.json') ?: [])]);
    }],
];
```

### گام ۲ — کلاس Scheduler
```php
<?php declare(strict_types=1);
namespace App\Scheduler;
use Pure\Logging\Logger;
use RuntimeException;
use Throwable;
final class Scheduler
{
    public function __construct(private readonly string $stateFile, private readonly Logger $log) {}
    /** @param list<array{name:string, everySeconds:int, fn:callable}> $tasks */
    public function run(array $tasks, int $now = time()): array
    {
        $state = $this->loadState();
        $ran = [];
        foreach ($tasks as $task) {
            $name = (string) $task['name'];
            if ($now - (int) ($state[$name] ?? 0) < (int) $task['everySeconds']) { continue; }
            try {
                ($task['fn'])($this->log);
                $state[$name] = $now;
                $ran[] = ['name' => $name, 'ok' => true];
                $this->log->info('task ok', ['name' => $name]);
            } catch (Throwable $e) {
                // last_run به‌روز نمی‌شود تا دور بعد دوباره تلاش شود
                $ran[] = ['name' => $name, 'ok' => false];
                $this->log->error('task failed', ['name' => $name, 'err' => $e->getMessage()]);
            }
        }
        $this->saveState($state);
        return $ran;
    }
    private function loadState(): array
    {
        if (!is_file($this->stateFile)) { return []; }
        $data = json_decode((string) file_get_contents($this->stateFile), true);
        return is_array($data) ? $data : [];
    }
    private function saveState(array $state): void
    {
        $dir = dirname($this->stateFile);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) { throw new RuntimeException('cannot create scheduler dir'); }
        file_put_contents($this->stateFile, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    }
}
```

### گام ۳ — ورودی cron با قفل ضدتداخل
```php
<?php declare(strict_types=1);
// scripts/scheduler.php
declare(strict_types=1);
use App\Scheduler\Scheduler;
use Pure\Infra\FileMutex;
use Pure\Logging\Logger;
require __DIR__ . '/../src/autoload.php';
$tasks = require __DIR__ . '/../config/tasks.php';
$log = new Logger(__DIR__ . '/../storage/logs/scheduler.log');
$mux = new FileMutex(__DIR__ . '/../storage/scheduler');
$result = [];
if ($mux->acquire('scheduler', 0)) { // مهلت صفر: اگر نسخه‌ی دیگری فعال است فوراً خارج شو
    try { $result = (new Scheduler(__DIR__ . '/../storage/scheduler/state.json', $log))->run($tasks); }
    finally { $mux->release('scheduler'); }
}
fwrite(STDOUT, json_encode(['ran' => $result], JSON_UNESCAPED_UNICODE) . "\n");
```

### گام ۴ — ورودی واحد در crontab سرور واقعی
```cron
* * * * * cd /var/www/app && bin/php scripts/scheduler.php >> storage/logs/cron.log 2>&1
```
در sandbox: اجرای دستی همان فایل با `bin/php` یا از R-25 به‌عنوان job دوره‌ای.

### گام ۵ — فرمان گزارش وضعیت
```php
<?php declare(strict_types=1);
// scripts/scheduler-run.php
declare(strict_types=1);
use Pure\Console\CliRunner;
$state = json_decode((string) @file_get_contents(__DIR__ . '/../storage/scheduler/state.json'), true) ?? [];
$cli = new CliRunner();
$cli->add('status', function () use ($state): int {
    foreach ($state as $name => $ts) { fwrite(STDOUT, "$name → آخرین اجرا " . (time() - (int) $ts) . " ثانیه پیش\n"); }
    return 0;
});
exit($cli->run($argv));
```

## 7. مثال استفاده (Usage)
```
bin/php scripts/scheduler.php
# خروجی انتظاری: {"ran":[{"name":"queue-heartbeat","ok":true}]}
bin/php scripts/scheduler.php     # بلافاصله دوباره → {"ran":[]} (هنوز due نشده)
bin/php scripts/scheduler-run.php status
# queue-heartbeat → آخرین اجرا 12 ثانیه پیش
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پردازش‌ها ephemeral هستند؛ در sandbox cron واقعی وجود ندارد و دقت اجرا ±۶۰ ثانیه است (daemon ثانیه‌ای در این محیط ممنوع) — زمان‌بند با `bin/php` دستی یا از طریق Worker دوره‌ای اجرا شود.
- `pdo_sqlite` غایب است؛ وظایف DB با MariaDB پورت 13306 یا افزونه‌ی بومی SQLite3 اجرا شوند.
- state روی فایل واحد است؛ چند سرور state مشترک ندارند و قفل فایل فقط روی مسیر مشترک معتبر است.
- وظیفه‌ی طولانی‌تر از دقیقه دور بعدی cron را با قفل رد می‌کند؛ رفتار امن اما تأخیرساز.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (قفل انحصاری، لاگ بی‌PII، بدون exec خانواده)
- [ ] وظیفه‌ی شکست‌خورده در دور بعد دوباره تلاش می‌شود (last_run به‌روز نشده)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.flock.php — قفل فایل
- https://www.php.net/manual/en/function.time.php — مبنا زمان‌بندی
- https://www.php.net/manual/en/function.file-put-contents.php — نوشتن اتمیک با LOCK_EX
