# P-35 — Async و Queue

## 1. هدف (Purpose)
جداسازی کارهای سنگین/کند (ارسال ایمیل، تولید گزارش، پردازش تصویر) از چرخه‌ی درخواست HTTP: درخواست فقط **Producer** است که Job را در صف می‌گذارد؛ **Consumer** (Worker CLI) خارج از درخواست اجرا می‌کند. نتیجه: p95 latency پاسخ مستقل از حجم کار پس‌زمینه. پیاده‌سازی مرجع صف: `scaffolds/queue.php` (`Pure\Infra\FileQueue` — ADR-0012) و Scheduler: C-49.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ — اجرا با `bin/php`
- scaffold `queue.php` (FileQueue: `push/reserve/complete/fail/counts`) و C-49 (Scheduler) و C-48 (Queue کامل)

## 3. مفهوم (Concept)
- **مدل دو نقش**: Producer در درخواست وب فقط serialize می‌کند و `push` می‌زند (چند میلی‌ثانیه)؛ Consumer در پروسه‌ی CLI جدا با عمر طولانی، Job را `reserve` (اتمیک با rename) و اجرا و `complete`/`fail` می‌کند.
- **چرا صف فایل‌محوری**: بدون سرویس خارجی (Redis/RabbitMQ)، با قابلیت اطمینان کافی برای sandbox و scaledown؛ پردازش‌ها ephemeral اند ولی فایل‌های `$PROJECT_ROOT` ماندگارند — Jobها پس از ریست پروسه هم باقی می‌مانند.
- **Scheduler**: کارهای دوره‌ای (پاک‌سازی، گزارش شبانه) با C-49 هدایت می‌شوند؛ برخی فقط Job تولید می‌کنند و خودِ Worker اجرا می‌کند — تفکیک زمان‌بندی از اجرا.
- **حدود Worker**: حلقه با سقف Job (مثلاً 50) و سقف زمان (مثلاً 5 دقیقه) تا نشت حافظه (P-30) و اشغال CPU بی‌پایان نشود؛ خروج با signal-friendly بدون exec.

## 4. تحلیل گزینه‌ها (Trade-offs)

| الگو | p95 درخواست | پیچیدگی | اطمینان | مناسب برای |
|---|---|---|---|---|
| اجرای هم‌زمان در درخواست | بد — خطی با حجم کار | کم | متوسط | کارهای <10ms |
| async روی همان Worker FPM (fastcgi_finish_request) | متوسط | کم | با سقوط پروسه می‌میرد | کارهای چندصدms |
| صف فایل + Worker CLI (این سند) | خوب — ثابت | متوسط | rename اتمیک + retry | sandbox و scaledown |
| صف سرویس‌محور (Redis/Rabbit) | خوب | بالا | بالا | مقیاس بالا (خارج از ADR-0001) |

مقایسه با جایگزین: `fastcgi_finish_request` پاسخ را زودتر می‌بندد ولی کار همچنان روی worker FPM انجام می‌شود و در سقوط، گم می‌شود؛ صف فایل کار را از چرخه‌ی وب کامل بیرون می‌کشد و retry/Dead Letter دارد.

## 5. طراحی (Design)
- `MailProducer::queueWelcome()`: payload را می‌سازد و با FileQueue->push ثبت می‌کند — هیچ I/O شبکه‌ای در درخواست.
- `QueueWorker::run(maxJobs, maxSeconds)`: حلقه‌ی reserve→handle→complete/fail با سقف‌ها؛ خطا در `fail` با retry و مکث کوتاه.
- مسیر صف: `data/queue` زیر ریشه‌ی پروژه (ماندگار بین نشست‌ها).

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\App;

require_once __DIR__ . '/../../scaffolds/queue.php';

use Pure\Infra\FileQueue;

/** Producer — فقط در درخواست وب اجرا می‌شود؛ سبک و بدون I/O سنگین */
final class MailProducer
{
    public function __construct(private readonly FileQueue $queue) {}

    /** ثبت Job خوش‌آمدگویی — ایمیل واقعی توسط Worker فرستاده می‌شود */
    public function queueWelcome(string $email): string
    {
        return $this->queue->push([
            'type' => 'send_welcome_mail',
            'email' => $email,                       // فقط داده، نه رفتار
            'queued_at' => hrtime(true),             // برای سنجش تأخیر صف
        ]);
    }
}

/** Consumer — Worker CLI؛ خارج از چرخه‌ی درخواست اجرا می‌شود */
final class QueueWorker
{
    public function __construct(private readonly FileQueue $queue) {}

    /** حلقه‌ی اصلی با سقف تعداد و زمان — بازگشت تمیز بدون فراخوانی فرایند */
    public function run(int $maxJobs = 50, int $maxSeconds = 300): void
    {
        $deadline = hrtime(true) + $maxSeconds * 1_000_000_000;
        $done = 0;
        while ($done < $maxJobs && hrtime(true) < $deadline) {
            $job = $this->queue->reserve();          // برداشت اتمیک (rename)
            if ($job === null) {
                sleep(1);                            // صف خالی — مکث سالم
                continue;
            }
            try {
                $this->handle($job);
                $this->queue->complete($job);
            } catch (\Throwable $e) {
                $this->queue->fail($job, maxRetries: 3); // retry با backoff، سپس Dead Letter
            }
            $done++;
        }
        // خروج تمیز — پردازش ephemeral است و در نشست بعد دوباره استارت می‌شود
    }

    /** جدول گره‌زدنی type → رفتار (match — بدون eval و بدون factoryهای پویا) */
    private function handle(array $job): void
    {
        $action = match ($job['type'] ?? '') {
            'send_welcome_mail' => fn() => $this->sendMail((string) $job['email']),
            'cleanup_expired'   => fn() => $this->cleanup(),
            default => throw new \InvalidArgumentException('Job ناشناخته'),
        };
        $action();
    }

    /** عملیات سنگین — در نسخه‌ی واقعی C-46 (Mailer) */
    private function sendMail(string $email): void
    {
        // شبیه‌سازی کار کند: در جای خود، فراخوانی Mailer
        usleep(20000);
    }

    private function cleanup(): void { /* حذف رکوردهای منقضی */ }
}
```

## 7. مثال استفاده (Usage)
```bash
# Producer (در درخواست وب یا اسکریپت):
bin/php -r 'require "scaffolds/queue.php"; require "src/App/MailProducer.php";
$q = new Pure\Infra\FileQueue("data/queue");
(new Pure\App\MailProducer($q))->queueWelcome("user@example.org"); echo "queued\n";'
# Consumer (Worker CLI — جدا از وب):
bin/php -r 'require "scaffolds/queue.php"; require "src/App/QueueWorker.php";
(new Pure\App\QueueWorker(new Pure\Infra\FileQueue("data/queue")))->run(maxJobs: 10);'
```
خروجی انتظاری:
```
queued
(کارها از pending به processing و سپس حذف/failed منتقل می‌شوند — counts: pending=0)
```
جدول رفتار (نسبی — تأخیر پاسخ درخواست):
| سناریو | p95 پاسخ Producer | اجرای کار | تضمین |
|---|---|---|---|
| sync (ایمیل در درخواست) | 1.00x پایه | همان درخواست | — |
| صف فایل (این سند) | ≈ 0.05x پایه | Worker جدا | rename اتمیک + retry |
| صف + Scheduler شبانه | ≈ 0.05x | پنجره‌ی کم‌بار | + مهلت‌ها |

## 8. محدودیت‌ها و هشدارها (Limitations)
- صف فایل در حجم خیلی بالا (ده‌ها هزار Job در دقیقه) گلوگاه inode/filename می‌شود — آنجا سرویس صف لازم است.
- دو Worker هم‌زمان روی یک دایره‌ی صف: `reserve` اتمیک است ولی منطق side-effect باید idempotent باشد (دو بار اجرای ایمیل).
- payload فقط داده‌ی serialize‌شده — هرگز کد یا کلاس نامعلوم در Job (امنیت unserialization).
- Worker باید جدا از وب استارت شود؛ پردازش‌ها در sandbox ephemeral اند — استارت هر نشست یادآوری شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] payloadهای Job فقط داده‌ی ساده و idempotent

## 10. منابع و ارجاعات (References)
- php.net — sleep: https://www.php.net/manual/en/function.sleep.php
- php.net — match expression: https://www.php.net/manual/en/control-structures.match.php
- C-48 (Queue)، C-49 (Scheduler)، ADR-0012 در همین مخزن
