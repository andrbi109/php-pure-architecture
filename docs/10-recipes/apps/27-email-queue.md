# R-27 — Email Queue

## 1. هدف (Purpose)
صف‌کردن ایمیل‌ها و ارسال تدریجی با Worker: قالب‌بندی امن، Retry با سقف تلاش، لاگ کامل و فرمان Monitor. هدف، جداسازی ارسال ایمیل از درخواست HTTP تا پاسخ کاربر هرگز منتظر SMTP نماند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `declare(strict_types=1)`؛ اجرا فقط با `bin/php`.
- scaffoldهای `queue.php` (`Pure\Infra\FileQueue`)، `mailer.php` (`Pure\Mail\Mailer`)، `view.php` (`Pure\Web\View`) و `logger.php`.
- پوشه‌های قابل‌نوشتن `storage/queue` و `storage/logs`.
- توجه: پردازش‌ها ephemeral هستند — Worker در هر نشست با `bin/php` استارت می‌خورد.

## 3. مفهوم (Concept)
هر ایمیل یک کار در FileQueue است با پاکت `{type:"email", to, subject, template, data}`. Worker کار را برمی‌دارد، قالب را با `View` رندر می‌کند (escape خودکار با `View::e`) و با `Mailer->send()` می‌فرستد — Mailer هدرها را ضد تزریق CRLF پاک‌سازی می‌کند. شکست با `fail($job, 3)` تا سه‌بار به صف برمی‌گردد و سپس به `failed/` می‌رود. چون `mail()` در sandbox ممکن است مبدأ خروجی نداشته باشد، حالت `dry-run` تعریف می‌کنیم: بدنه به‌جای ارسال، در لاگ ذخیره می‌شود؛ مسیر کد یکسان می‌ماند و تست آسان می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | هزینه | کاربرد |
| --- | --- | --- | --- |
| صف فایل‌محور (انتخاب) | بدون daemon، قابل بازرسی | poll و تأخیر ثانیه‌ای | sandbox و اپ کوچک |
| ارسال هم‌گام در درخواست | سادگی | بلوک‌کردن کاربر، شکست = ری‌کوئست | فقط اعلان‌های حیاتی |
| جدول DB به‌جای فایل | تراکنش و query | قفل DB | حجم بالا |
| سرویس SMTP خارجی | تحویل بهتر | وابستگی خارجی ممنوع | خارج از sandbox |

## 5. طراحی (Design)
فایل‌ها: `src/Mail/EmailQueue.php` (push)، `src/Mail/EmailWorker.php` (پردازش)، `views/emails/*.php` (قالب‌ها)، `scripts/emails.php` (CLI).
جریان: Controller → `EmailQueue::enqueue()` → پاسخ فوری به کاربر → Worker: reserve → render → send|dry-run → complete|fail. حد نصاب هر نشست Worker محدود است (maxJobs/deadline) تا با ماهیت ephemeral sandbox سازگار باشد.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — صف‌کردن ایمیل
```php
<?php declare(strict_types=1);
namespace App\Mail;
use InvalidArgumentException;
use Pure\Infra\FileQueue;
final class EmailQueue
{
    public function __construct(private readonly FileQueue $queue) {}
    public function enqueue(string $to, string $subject, string $template, array $data = []): string
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('invalid recipient');
        }
        return $this->queue->push([
            'type' => 'email',
            'to' => $to,
            'subject' => $subject,        // Mailer خودش ضد تزریق هدر اعتبارسنجی می‌کند
            'template' => $template,      // نام قالب بدون مسیر؛ در گام ۳ پاک‌سازی می‌شود
            'data' => $data,
        ]);
    }
}
```

### گام ۲ — قالب امن
```php
<?php // views/emails/welcome.php — متغیرها: $data
/** @var array{name:string} $data */
use Pure\Web\View;
?>
<h1>خوش آمدید، <?= View::e($data['name']) ?>!</h1>
<p>حساب شما با موفقیت ساخته شد.</p>
```
(همه‌ی مقادیر داینامیک با `View::e` escape می‌شوند؛ قالب هرگز داده‌ی خام چاپ نمی‌کند.)

### گام ۳ — Worker ارسال با Retry و Dry-run
```php
<?php declare(strict_types=1);
// scripts/email-worker.php
declare(strict_types=1);
use Pure\Infra\FileMutex;
use Pure\Infra\FileQueue;
use Pure\Logging\Logger;
use Pure\Mail\Mailer;
use Pure\Web\View;
require __DIR__ . '/../src/autoload.php';
$queue = new FileQueue(__DIR__ . '/../storage/queue');
$log = new Logger(__DIR__ . '/../storage/logs/email.log');
$dryRun = (bool) ($_SERVER['argv'][1] ?? false) === true || getenv('MAIL_DRY_RUN') === '1';
$mux = new FileMutex(sys_get_temp_dir());
if (!$mux->acquire('email-worker', 0)) { fwrite(STDERR, "worker دیگری فعال است\n"); exit(0); }
try {
    $deadline = time() + 20;
    while (time() < $deadline) {
        $job = $queue->reserve();
        if (!is_array($job)) { usleep(300_000); continue; }
        try {
            if (($job['type'] ?? '') !== 'email') {
                throw new RuntimeException('not an email job');
            }
            $tpl = basename((string) $job['template']); // ضد Path Traversal
            $html = (new View(__DIR__ . '/../views/emails'))
                ->render($tpl, ['data' => (array) ($job['data'] ?? [])]);
            if ($dryRun) {
                $log->info('dry-run', ['to' => $job['to'], 'html' => $html]);
            } else {
                $ok = (new Mailer())->send((string) $job['to'], (string) $job['subject'], $html,
                    ['from' => 'no-reply@localhost']);
                if (!$ok) { throw new RuntimeException('mail() returned false'); }
            }
            $queue->complete($job);
            $log->info('sent', ['to' => $job['to']]);
        } catch (Throwable $e) {
            $retried = $queue->fail($job, 3);
            $log->warning('email failed', ['to' => (string) ($job['to'] ?? '?'),
                'retried' => $retried, 'err' => $e->getMessage()]);
        }
    }
} finally {
    $mux->release('email-worker');
}
fwrite(STDOUT, json_encode($queue->counts(), JSON_UNESCAPED_UNICODE) . "\n");
```

### گام ۴ — Monitor
```php
<?php declare(strict_types=1);
// scripts/email-monitor.php
declare(strict_types=1);
use Pure\Infra\FileQueue;
require __DIR__ . '/../src/autoload.php';
$counts = (new FileQueue(__DIR__ . '/../storage/queue'))->counts();
fwrite(STDOUT, json_encode($counts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
```

## 7. مثال استفاده (Usage)
```
bin/php scripts/push-example.php   # یا از Controller:
#   (new EmailQueue($queue))->enqueue('user@test', 'خوش آمدید', 'welcome', ['name' => 'سارا']);
MAIL_DRY_RUN=1 bin/php scripts/email-worker.php
# خروجی انتظاری: {"pending":0,"processing":0,"failed":0}
bin/php scripts/email-monitor.php
# {"pending":0,"processing":0,"failed":0}   ← لاگ dry-run حاوی HTML رندرشده است
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پردازش‌ها ephemeral هستند؛ Worker در هر نشست با `bin/php` استارت می‌شود و daemon ماندگار وجود ندارد.
- `mail()` در sandbox معمولاً بدون MTA شکست می‌خورد؛ پیش‌فرض را `dry-run` بگذارید و ارسال واقعی فقط روی سرور با MTA.
- `pdo_sqlite` غایب است؛ اگر صف روی DB باشد، MariaDB پورت 13306 یا افزونه‌ی بومی SQLite3.
- تأخیر زمان‌بندی‌شده‌ی per-job در FileQueue پایه نیست؛ Retry بلافاصله است.
- آدرس‌های گیرنده در لاگ باقی می‌مانند؛ برای PII محدود، در لاگ فقط ۳ نویسه‌ی اول دامنه نگه دارید.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (filter_var، ضد CRLF در Mailer، ضد Path Traversal در قالب، escape با View::e)
- [ ] سناریوی شکست: سه تلاش ناموفق ایمیل به failed می‌رود و در monitor دیده می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.mail.php — ارسال ایمیل
- https://www.php.net/manual/en/function.filter-var.php — اعتبارسنجی ایمیل
- https://www.php.net/manual/en/function.basename.php — پاک‌سازی نام قالب
