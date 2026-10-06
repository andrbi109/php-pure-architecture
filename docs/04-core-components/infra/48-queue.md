# C-48 — Queue سبک (File-based)

## 1. هدف (Purpose)
صف کار مبتنی بر فایل بدون هیچ سرویس خارجی: ذخیره‌ی Job به‌صورت JSON در سه پوشه‌ی `pending/processing/failed`، برداشتن اتمیک با `rename`، Worker CLI با Retry و Backoff نمایی، Dead Letter برای کارهای شکست‌خورده. پیاده‌سازی مرجع: `scaffolds/queue.php` (کلاس `Pure\Infra\FileQueue`) و تصمیم معماری: ADR-0012.

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/queue.php` در `src/Pure/Infra/FileQueue.php` و بارگذاری با autoloader (سند A-04).
- دایرکتوری صف نوشتن‌پذیر: `storage/queue/` (سند PS-01).
- آشنایی با اتمیک بودن `rename` در یک فایل‌سیستم و `glob` (سند T-06).
- sandbox: Worker با `bin/php` در هر نشست استارت می‌شود؛ پس از پایان نشست می‌میرد.

## 3. مفهوم (Concept)
- **Job**: یک فایل JSON با شناسه‌ی یکتا `میکروتیم-تصادفی(random_bytes)`؛ نام فایل مرتب = FIFO تقریبی.
- **reserve اتمیک**: جابه‌جایی فایل از `pending/` به `processing/` با `rename` — اگر دو Worker هم‌زمان باشند فقط یکی موفق می‌شود؛ بقیه فایل را نمی‌بینند (بدون قفل اضافی).
- **Retry + Backoff**: در شکست، Worker با `2^attempts` ثانیه مکث می‌کند و `fail()` کار را با `_attempts+1` به `pending/` برمی‌گرداند؛ پس از `maxRetries` کار به `failed/` می‌رود (Dead Letter) برای بازرسی دستی یا بازپخش.
- **Crash-safety**: اگر Worker بین reserve و complete بمیرد، فایل در `processing/` می‌ماند — با پاک‌سازی شروع‌نشده‌های قدیمی (reaper) به صف برمی‌گردد.
- **آرایه‌ی Job فقط scalar قابل JSON**؛ داده‌ی سنگین را در فایل/DB ذخیره و فقط شناسه را به صف بدهید.

## 4. تحلیل گزینه‌ها (Trade-offs)

| معیار | FileQueue | DB Queue (SELECT ... FOR UPDATE) |
|---|---|---|
| وابستگی | هیچ | نیاز به اتصال DB فعال |
| ترتیب دقیق FIFO | تقریبی (نام فایل) | دقیق با ORDER BY |
| اتمیک بودن برداشتن | rename تک‌فایلی | تراکنش + row lock |
| بازرسی/گزارش | ls ساده | SQL قدرتمند |
| حجم زیاد (۱۰۰k+) | کند (glob) | مناسب |
| Crashes | فایل جاافتاده در processing | rollback خودکار |

مقایسه با جایگزین: Redis/RabbitMQ هم‌زمانی و delay بومی دارند اما وابستگی خارجی‌اند (ADR-0001) و در sandbox اصلاً سرویس نداریم؛ برای مقیاس این پروژه فایل کافی و قابل بازرسی است.

## 5. طراحی (Design)
```
Producer (HTTP/CLI)              Worker CLI (bin/php bin/queue-worker.php)
    │ push(json)                       │ loop: reserve()
    ▼                                  ▼
pending/ ──reserve(rename اتمیک)──► processing/
    ▲                                   │
    │ fail(attempts<max)  ◄── شکست ────┤ success → complete(unlink)
    └──────────────────────────────────┤ attempts≥max → failed/ (Dead Letter)
reaper: فایل‌های processing/ با مهر زمانی قدیم‌تر از TTL → برگشت به pending/
```
Worker با Ctrl+C یا رسیدن به `--max-jobs` خاتمه می‌یابد؛ بین هر برداشتن یک `usleep` کوتاه برای کاهش فشار دیسک.

## 6. پیاده‌سازی (Implementation)
```php
<?php
// bin/queue-worker.php — Worker کامل صف فایل (اجرا: bin/php bin/queue-worker.php)
declare(strict_types=1);

require __DIR__ . '/../scaffolds/queue.php';

use Pure\Infra\FileQueue;

final class QueueWorker
{
    /** @param array<string, callable(array): void> $handlers نام‌کار => اجراکننده */
    public function __construct(
        private readonly FileQueue $queue,
        private readonly string $dir,                 // مسیر صف برای بازرسی failed/
        private readonly array $handlers,
        private readonly int $maxRetries = 3,
    ) {}

    /** حلقه‌ی اصلی: هر بار یک کار؛ با کلید Ctrl+C متوقف می‌شود */
    public function run(int $idleSleepUs = 200_000, ?int $maxJobs = null): void
    {
        $done = 0;
        while ($maxJobs === null || $done < $maxJobs) {
            $job = $this->queue->reserve();          // برداشتن اتمیک
            if ($job === null) { usleep($idleSleepUs); continue; }
            try {
                $handler = $this->handlers[(string) $job['task']]
                    ?? throw new RuntimeException('unknown task: ' . $job['task']);
                $handler($job);                       // منطق کار
                $this->queue->complete($job);         // موفق → حذف فایل
            } catch (Throwable $e) {
                $attempts = (int) ($job['_attempts'] ?? 0);
                // Backoff نمایی: 1s، 2s، 4s — پیش از بازگشت به صف
                sleep(min(2 ** $attempts, 30));
                $this->queue->fail($job, $this->maxRetries); // یا failed/ (Dead Letter)
                // لاگ شکست با پاک‌سازی پیام (ضد Log Injection — سند C-44)
                $msg = preg_replace('/[\x00-\x1F]/u', '', $e->getMessage()) ?? '';
                error_log(sprintf('job %s failed (%d): %s', (string) $job['_id'], $attempts + 1, $msg));
            }
            $done++;
        }
    }

    /** بازپخش دستی Dead Letter پس از رفع مشکل (.failed → pending) */
    public function retryFailed(): int
    {
        $n = 0;
        foreach (glob($this->dir . '/failed/*.json') ?: [] as $f) {
            $job = json_decode((string) file_get_contents($f), true);
            if (is_array($job)) { unset($job['_attempts']); $this->queue->push($job); @unlink($f); $n++; }
        }
        return $n;
    }
}

// --- ثبت handlerها و اجرا ---
$queue = new FileQueue($dir = __DIR__ . '/../storage/queue');
$worker = new QueueWorker($queue, $dir, [
    'send-email' => static function (array $job): void {
        // مثال: delegate به Notifier (سند C-47) یا Mailer (سند C-46)
        echo 'sending email to ', (string) $job['to'], PHP_EOL;
    },
], maxRetries: 3);
$worker->run(maxJobs: (int) ($_SERVER['argv'][1] ?? 10));
```

## 7. مثال استفاده (Usage)
```bash
$ bin/php -r 'require "scaffolds/queue.php";
$q = new Pure\Infra\FileQueue("storage/queue");
echo $q->push(["task"=>"send-email","to"=>"u@example.com"]), PHP_EOL;
print_r($q->counts());'
20240501103300123456-9ab01c2d
Array ( [pending] => 1 [processing] => 0 [failed] => 0 )
$ bin/php bin/queue-worker.php 5
sending email to u@example.com
$ bin/php -r 'require "scaffolds/queue.php"; print_r((new Pure\Infra\FileQueue("storage/queue"))->counts());'
Array ( [pending] => 0 [processing] => 0 [failed] => 0 )
```
شکست شبیه‌سازی‌شده با handler‌ای که همیشه throw می‌کند: پس از ۳ تلاش (با مکث ۱/۲/۴ ثانیه) کار در `failed/` می‌ماند و `counts()['failed'] = 1`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- در sandbox پردازش‌ها ephemeral هستند: Worker در هر نشست `bin/php` استارت می‌شود و Daemon دائمی نداریم؛ اجرای دوره‌ای با Scheduler (سند C-49) جایگزین است.
- Delay زمان‌دار بومی ندارد؛ برای آن فیلد `_available_at` به Job و فیلتر در Worker اضافه کنید.
- صف بین فایل‌سیستم‌های متفاوت (NFS) اتمیک نیست؛ `rename` فقط در یک فایل‌سیستم اتمی است.
- هرگز محتوای حساس (رمز/کلید) را داخل Job JSON ننویسید؛ فایل صف به‌راحتی خواندنی است (permision 0770).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] برداشتن کار با rename اتمیک است تا دو Worker هرگز یک Job را هم‌زمان نمی‌برند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.rename.php
- https://www.php.net/manual/en/function.glob.php
- https://www.php.net/manual/en/function.usleep.php
- https://www.php.net/manual/en/function.json-encode.php
- https://www.php.net/manual/en/function.file-get-contents.php
