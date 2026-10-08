# R-25 — Background Job Processor

## 1. هدف (Purpose)
راه‌اندازی پردازشگر کارهای پس‌زمینه روی `Pure\Infra\FileQueue`: صف فایل‌محور، Worker با سقف زمانی، Retry با سقف تلاش، مدیریت Failed Jobs و فرمان Monitor. هدف، صفی قابل‌اطمینان در یک sandbox بدون daemon ماندگار است.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `declare(strict_types=1)`؛ اجرا فقط با `bin/php`؛ پوشه‌ی قابل‌نوشتن `storage/queue` با زیرپوشه‌های pending/processing/failed.
- scaffoldهای `queue.php` (`Pure\Infra\FileQueue`)، `logger.php` و `mutex.php` (`Pure\Infra\FileMutex`).
- توجه: پردازش‌ها در sandbox ephemeral هستند — Worker در هر نشست استارت می‌خورد.

## 3. مفهوم (Concept)
هر کار یک فایل JSON در `pending/` است؛ نام فایل با میکرو‌زمان شروع می‌شود پس مرتب‌سازی نام‌ها FIFO تقریبی می‌دهد. `reserve()` با `rename` اتمیک کار را به `processing/` می‌برد تا دو Worker هم‌زمان یک کار را نبرند. Worker حلقه‌ای محدود است: تا `maxJobs` یا سقف زمان اجرا کار برمی‌دارد و برای Handler ثبت‌شده می‌فرستد. شکست با `fail($job, $maxRetries)` کار را به `pending` برمی‌گرداند (تا سقف تلاش) یا به `failed/` منتقل می‌کند؛ بازرسی و بازگشت دستی از پوشه‌ی failed انجام می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | هزینه | کاربرد |
| --- | --- | --- | --- |
| FileQueue (انتخاب) | بدون daemon، اتمیک با rename، قابل بازرسی با ls | poll و latency، بدتر از RAM | sandbox و اپ کوچک |
| جدول DB صف | تراکنش و query | قفل‌ها و پیچیدگی | کارهای ریز پرتعداد |
| صف خارجی (Redis/…) | توان بالا | وابستگی خارجی ممنوع | خارج از sandbox |
| اجرای هم‌گام | ساده‌ترین | بلوک‌کردن درخواست | کارهای < 50ms |

## 5. طراحی (Design)
فایل‌ها: `src/Jobs/Handlers.php` (نگاشت `type` → callable)، `scripts/worker.php` (حلقه)، `scripts/jobs.php` (CLI: push/monitor/requeue).
پاکت کار: `{type, payload..., _id, _attempts}`. Worker با `FileMutex::withLock('worker:<queue>')` از استارت موازی در همان لحظه جلوگیری می‌کند و هر دور با `Logger` لاگ می‌شود. ترتیب عمر کار: push → reserve → complete | fail→retry→failed.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — Handler Registry
```php
<?php declare(strict_types=1);
namespace App\Jobs;
use Pure\Logging\Logger;
final class Handlers
{
    /** @var array<string, callable(array, Logger): void> */
    private array $map = [];
    public function register(string $type, callable $fn): void { $this->map[$type] = $fn; }
    public function get(string $type): ?callable { return $this->map[$type] ?? null; }
}
// ثبت: $h->register('send-email', fn($job, $log) => $log->info('sent', ['to' => $job['to']]));
```

### گام ۲ — Worker محدود با قفل و لاگ
```php
<?php declare(strict_types=1);
// scripts/worker.php
use Pure\Infra\FileMutex;
use Pure\Infra\FileQueue;
use Pure\Logging\Logger;
require __DIR__ . '/../src/autoload.php';
$queue = new FileQueue(__DIR__ . '/../storage/queue');
$log = new Logger(__DIR__ . '/../storage/logs/worker.log');
$handlers = new App\Jobs\Handlers(); /* ثبت handlerها در bootstrap */
$maxJobs = (int) ($_SERVER['argv'][1] ?? 20); // سقف کارها در هر نشست
$deadline = time() + 25; // سقف زمان (پردازش ephemeral)
$mux = new FileMutex(sys_get_temp_dir());
if (!$mux->acquire('worker:default', 0)) { fwrite(STDERR, "worker دیگری فعال است\n"); exit(0); }
try {
    $done = 0;
    while ($done < $maxJobs && time() < $deadline) {
        $job = $queue->reserve();
        if (!is_array($job)) { usleep(300_000); continue; } // صف خالی
        $fn = $handlers->get((string) ($job['type'] ?? ''));
        try {
            if ($fn === null) { throw new RuntimeException('no handler for ' . ($job['type'] ?? '?')); }
            $fn($job, $log);
            $queue->complete($job);
            $log->info('job ok', ['id' => $job['_id'] ?? '?']);
        } catch (Throwable $e) {
            $retried = $queue->fail($job, 3); // ۳ تلاش؛ سپس به failed
            $log->warning('job failed', ['id' => $job['_id'] ?? '?', 'retried' => $retried, 'err' => $e->getMessage()]);
        }
        $done++;
    }
} finally { $mux->release('worker:default'); }
fwrite(STDOUT, "اتمام نشست worker؛ شمارش: " . json_encode($queue->counts(), JSON_UNESCAPED_UNICODE) . "\n");
```

### گام ۳ — بازگشت تأخیری اختیاری (backoff سبک)
```php
// در catch گام ۲، پیش از fail(): backoff خطی کوتاه (باید < سقف نشست باشد)
$attempt = (int) ($job['_attempts'] ?? 0) + 1;
sleep(min($attempt * 2, 8));
```
(تأخیر درون‌صف‌محور `_not_before` به scaffold پایه اضافه نمی‌شود؛ برای صف سنگین‌تر R-27 را ببینید.)

### گام ۴ — CLI: push، monitor و requeue
```php
<?php declare(strict_types=1);
// scripts/jobs.php
declare(strict_types=1);
use Pure\Infra\FileQueue;
use Pure\Console\CliRunner;
$queue = new FileQueue(__DIR__ . '/../storage/queue');
$cli = new CliRunner();
$cli->add('push', function (array $args, array $opts) use ($queue): int {
    $type = $args[0] ?? '';
    if (!preg_match('/^[a-z][a-z0-9-]{1,31}$/', $type)) { // اعتبارسنجی نوع
        fwrite(STDERR, "نوع نامعتبر\n"); return 1;
    }
    $id = $queue->push(['type' => $type, 'payload' => $opts['payload'] ?? '']);
    fwrite(STDOUT, "queued: $id\n"); return 0;
});
$cli->add('monitor', function () use ($queue): int {
    fwrite(STDOUT, json_encode($queue->counts(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    return 0;
});
$cli->add('requeue', function () use ($queue): int { // بازگشت همه‌ی failed به صف
    $n = 0;
    foreach (glob(__DIR__ . '/../storage/queue/failed/*.json') ?: [] as $f) {
        $job = json_decode((string) file_get_contents($f), true, 512, JSON_THROW_ON_ERROR);
        if (is_array($job)) {
            $job['_attempts'] = 0;
            file_put_contents(__DIR__ . '/../storage/queue/pending/' . basename($f),
                json_encode($job, JSON_THROW_ON_ERROR), LOCK_EX);
            @unlink($f);
            $n++;
        }
    }
    fwrite(STDOUT, "requeued: $n\n"); return 0;
});
exit($cli->run($argv));
```

## 7. مثال استفاده (Usage)
```
bin/php scripts/jobs.php push send-email --payload=a@b.test
bin/php scripts/worker.php 5
# خروجی انتظاری: اتمام نشست worker؛ شمارش: {"pending":0,"processing":0,"failed":0}
bin/php scripts/jobs.php monitor
# {"pending":0,"processing":0,"failed":1}   ← اگر همه‌ی تلاش‌ها شکسته باشند
bin/php scripts/jobs.php requeue            # requeued: 1
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پردازش‌ها ephemeral هستند؛ Worker در هر نشست با `bin/php` استارت می‌شود و daemon ماندگار وجود ندارد — برای اجرای دوره‌ای با R-26 ترکیب شود.
- `pdo_sqlite` غایب است؛ اگر صف را روی DB خواستید، MariaDB پورت 13306 یا افزونه‌ی بومی SQLite3.
- ترتیب اجرا «FIFO تقریبی» است؛ در فشار هم‌زمان چند Worker ترتیب دقیق تضمین نمی‌شود و تأخیر per-job در scaffold پایه نیست (backoff فقط درون نشست).
- کارهای failed با JSON خام قابل بازرسی‌اند؛ فایل خراب به‌طور خودکار به failed می‌رود.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (اعتبارسنجی type، قفل Worker، محدودیت نشست، لاگ بی‌PII)
- [ ] تست سناریوی شکست: سه تلاش ناموفق کار را به failed می‌برد و requeue آن را برمی‌گرداند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.rename.php — rename اتمیک
- https://www.php.net/manual/en/function.flock.php — قفل فایل
- https://www.php.net/manual/en/function.json-decode.php
