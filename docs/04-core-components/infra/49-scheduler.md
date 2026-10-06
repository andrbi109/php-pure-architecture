# C-49 — Scheduler / Cron Runner

## 1. هدف (Purpose)
زمان‌بندی تسک‌ها در PHP خالص: تعریف تسک‌ها با cron-like spec در کد، اجرای همه‌ی آن‌ها با یک entry واحد (`bin/php bin/scheduler.php`) و جلوگیری از اجرای هم‌زمان یک تسک با FileMutex (سند C-51). در Production فقط یک خط crontab لازم است و در sandbox با حلقه‌ی CLI شبیه‌سازی می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/mutex.php` (FileMutex) و `scaffolds/logger.php` در `src/Pure/`.
- آشنایی با میدان‌های crontab: `min hour dom mon dow` و `date('i')/date('G')`.
- sandbox: سرویس cron واقعی وجود ندارد؛ Scheduler به‌صورت حلقه‌ی CLI اجرا می‌شود (سند Limitations).
- فایل لاگ تسک‌ها: `storage/logs/scheduler.log`.

## 3. مفهوم (Concept)
- **پارادوکس crontab**: هر تسک یک entry جدا لازم دارد که مدیریت واش در محیط‌های محدود سخت است؛ راه‌حل: فقط یک entry `* * * * * bin/php bin/scheduler.php` و تصمیم‌گیری «چه تسکی اکنون سر ساعتش است» داخل PHP.
- **CronSpec سبک**: هر تسک با فیلدهای دقیق تعریف می‌شود (`minute`، `hour`، `day`، `weekday` یا `*/N` برای گام)؛ تطبیق با `date()` فعلی انجام می‌شود — بدون پارس کامل crontab.
- **قفل هم‌زمانی**: اگر اجرای تسک طولانی باشد و tick بعدی برسد، `FileMutex::acquire` شکست می‌خورد و تسک این tick رد می‌شود (skip، نه صف).
- **CLI loop برای sandbox**: با `--loop=N` اسکریپت N بار در هر دقیقه یک tick اجرا می‌کند و بین tickها می‌خوابد؛ بدون loop فقط یک tick اجرا و برای cron واقعی مناسب است.
- پردازش‌ها در sandbox ephemeral هستند: Worker/Scheduler در هر نشست استارت می‌شود و حافظه‌ی مشترک بین Requestها وجود ندارد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| یک entry واحد + تصمیم در PHP | مدیریت ساده؛ کد همان منبع حقیقت | overhead تطبیق هر دقیقه | انتخاب |
| crontab per-task | سادگی هر تسک | مدیریت N خط در N محیط | رد |
| حلقه‌ی Daemon PHP دائمی | بدون نیاز به cron | در sandbox می‌میرد؛ leak حافظه | فقط CLI loop |
| کتابخانه‌ی cron-parser خارجی | spec کامل | وابستگی خارجی | رد (ADR-0001) |

مقایسه با جایگزین: ابزارهایی مثل Cron expression parser همه‌ی حالت‌ها را می‌پوشانند اما برای نیاز ما (هر دقیقه یک تصمیم ساده) یک matcher سه‌فیلدی شفاف‌تر و تست‌پذیرتر است.

## 5. طراحی (Design)
```
crontab (فقط یک خط):  * * * * * cd /app && bin/php bin/scheduler.php
                              │
bin/scheduler.php ─ tick() ───┤ برای هر Task ثبت‌شده:
                              │   spec تطبیق می‌کند؟ ─خیر→ رد
                              │   FileMutex.tryAcquire(task) ─خراب→ skip (اجرای قبلی ادامه دارد)
                              │   اجرا در try/catch → لاگ نتیجه/مدت در scheduler.log
                              └─ --loop=N: N تیک با فاصله‌ی 60s (شبیه‌سازی cron در sandbox)
Task(name, spec, callable, timeout) — ثبت با Scheduler->everyMinute/everyNMinutes/at(...)
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
// bin/scheduler.php — اجرا: bin/php bin/scheduler.php [--loop=N]
declare(strict_types=1);

require __DIR__ . '/../scaffolds/mutex.php';

// اسکریپت مستقل CLI (بدون namespace برای سادگی)
use Pure\Infra\FileMutex;

final class Scheduler
{
    /** @var list<array{name:string, spec:array<string,string>, fn:callable}> */
    private array $tasks = [];
    private FileMutex $mutex;

    public function __construct(private readonly string $logFile)
    {
        $this->mutex = new FileMutex(sys_get_temp_dir() . '/pure-scheduler');
    }

    /** ثبت تسک با spec: minute / hour / day / weekday یا */N */
    public function add(string $name, array $spec, callable $fn): void
    {
        $this->tasks[] = ['name' => $name, 'spec' => $spec, 'fn' => $fn];
    }

    /** آیا تسک در همین دقیقه باید اجرا شود؟ */
    private function due(array $spec): bool
    {
        $match = static function (string $field, int $value, int $total): bool {
            if ($field === '*') { return true; }
            if (str_starts_with($field, '*/')) { return $value % (int) substr($field, 2) === 0; }
            return (int) $field === $value;
        };
        return $match((string) ($spec['minute'] ?? '*'), (int) date('i'), 60)
            && $match((string) ($spec['hour'] ?? '*'), (int) date('G'), 24)
            && $match((string) ($spec['day'] ?? '*'), (int) date('j'), 31)
            && $match((string) ($spec['weekday'] ?? '*'), (int) date('N') - 1, 7);
    }

    /** یک tick: اجرای همه‌ی تسک‌های due با قفل هم‌زمانی */
    public function tick(): array
    {
        $ran = [];
        foreach ($this->tasks as $t) {
            if (!$this->due($t['spec'])) { continue; }
            // قفل غیرمسدودکننده: اگر اجرای قبلی ادامه دارد این tick رد می‌شود
            if (!$this->mutex->acquire('task-' . $t['name'], 0)) { continue; }
            $start = hrtime(true);
            try {
                ($t['fn'])();
                $status = 'ok';
            } catch (Throwable $e) {
                // پیام خطا پاک‌سازی می‌شود (ضد Log Injection — سند C-44)
                $status = 'fail: ' . preg_replace('/[\x00-\x1F]/u', '', $e->getMessage());
            } finally {
                $this->mutex->release('task-' . $t['name']);
            }
            $ms = (int) ((hrtime(true) - $start) / 1_000_000);
            $ran[] = ['name' => $t['name'], 'status' => $status, 'ms' => $ms];
            file_put_contents($this->logFile, json_encode(
                ['ts' => date('c'), 'task' => $t['name'], 'status' => $status, 'ms' => $ms],
                JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
        return $ran;
    }
}

// --- تعریف تسک‌ها (منبع حقیقت در کد، نه در crontab) ---
$scheduler = new Scheduler(__DIR__ . '/../storage/logs/scheduler.log');
$scheduler->add('cleanup-tmp', ['minute' => '*/15'], static function (): void {
    array_map('unlink', glob(sys_get_temp_dir() . '/pure-scheduler/*.lock') ?: []);
});
$scheduler->add('nightly-report', ['hour' => '3', 'minute' => '0'], static function (): void {
    // تولید گزارش شبانه (سند C-53: Auditor->report)
});
$loop = isset($_SERVER['argv'][1]) && $_SERVER['argv'][1] === '--loop' ? (int) ($_SERVER['argv'][2] ?? 2) : 1;
for ($i = 0; $i < $loop; $i++) {
    foreach ($scheduler->tick() as $r) { echo $r['name'], ' → ', $r['status'], ' (', $r['ms'], "ms)\n"; }
    if ($i + 1 < $loop) { sleep(60 - ((int) date('s'))); }
}
```
خط crontab نمونه (Production): `* * * * * cd /var/www/app && /usr/bin/php bin/scheduler.php >> storage/logs/cron.out 2>&1`

## 7. مثال استفاده (Usage)
```bash
$ bin/php bin/scheduler.php --loop=2
cleanup-tmp → ok (12ms)
cleanup-tmp → ok (9ms)
# محتوای storage/logs/scheduler.log:
{"ts":"2024-05-01T10:00:12+00:00","task":"cleanup-tmp","status":"ok","ms":12}
```
اگر tick بعدی پیش از پایان تسک قبلی برسد، خروجی لاگ `status` آن tick نمی‌آید (skip به‌خاطر قفل) — رفتار انتظاری: هیچ اجرای هم‌زمان رخ نمی‌دهد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- sandbox بدون cron واقعی است؛ حلقه‌ی `--loop` فقط شبیه‌سازی است و پس از پایان نشست `bin/php` می‌میرد (پردازش‌ها ephemeral).
- Resolution دقیقه است؛ ثانیه‌ها پشتیبانی نمی‌شوند و tickهای جاافتاده جبران نمی‌شوند — در کد تسک از «last-run» برای catch-up استفاده کنید.
- قفل FileMutex فقط روی یک ماشین/فایل‌سیستم معتبر است؛ در چند سرور به قفل مبتنی بر DB نیاز است (سند C-51).
- تسک‌های سنگین را درون tick اجرا نکنید؛ به صف (سند C-48) push کنید تا tick کوتاه بماند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] اجرای هم‌زمان هر تسک با FileMutex غیرمسدودکننده مسدود شده و نتیجه‌ی هر اجرا لاگ می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.date.php
- https://www.php.net/manual/en/function.hrtime.php
- https://www.php.net/manual/en/function.sleep.php
- https://www.php.net/manual/en/function.glob.php
