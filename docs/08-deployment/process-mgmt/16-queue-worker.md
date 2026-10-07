# D-16 — Queue Worker

## 1. هدف (Purpose)
اجرای پایدار Worker صف پیام‌ها به‌صورت پردازش طولانی‌عمر با Restart خودکار پس از خرابی، لاگ ساخت‌یافته، و Graceful Shutdown با `SIGTERM` و `pcntl_signal` — بدون وابستگی به ابزار صف بیرونی.
## 2. پیش‌نیازها (Prerequisites)
- `scaffolds/queue.php` با کلاس `Pure\Infra\FileQueue` (صف مبتنی بر فایل — ADR-0012)
- PHP 8.x CLI با افزونه `pcntl`؛ مسیر جایگزین بدون pcntl: حلقه نگه‌بان bash
- systemd یا supervisor به‌صورت مفهومی؛ سند 48-queue.md
## 3. مفهوم (Concept)
Worker یک حلقه کاربر-فضا (user-space loop) است: هر تیک یک Job از `FileQueue` برمی‌دارد، اجرا می‌کند و در خطا retry/fail می‌کند. مدیریت فرآیند بیرونی تضمین می‌کند Worker همیشه بالا بماند: systemd با `Restart=always`، supervisor با `autorestart=true`، و بدون هر دو، حلقه نگه‌بان bash با `set -euo pipefail` همین رفتار را می‌سازد. Graceful Shutdown: سیگنال `SIGTERM` فلگ خاموشی را با `pcntl_signal` ثبت می‌کند و Worker پس از پایان Job فعلی خارج می‌شود؛ هیچ Job وسط‌کاره نیمه‌رها نمی‌شود و رویداد در لاگ ثبت می‌گردد.
## 4. تحلیل گزینه‌ها (Trade-offs)

| روش اجرا | Restart خودکار | Graceful Shutdown | پیچیدگی |
|---|---|---|---|
| systemd service | `Restart=always` | `KillSignal=SIGTERM` + `TimeoutStopSec` | کم |
| supervisor | `autorestart=true` | `stopsignal=TERM` | کم |
| حلقه نگه‌بان bash | while true | `kill -TERM` به فرزند | متوسط |
| Cron هر دقیقه (بدون Worker) | همیشه تازه | صریح نیست | کم اما throughput پایین |

مقایسه با جایگزین: RabbitMQ/Redis تضمین‌های قوی‌تر و صف توزیع‌شده می‌دهند اما سرویس اضافه و کلاینت می‌خواهند؛ `FileQueue` با قفل فایل برای مقیاس تک‌سرور سه تضمین (دوام روی دیسک، claim ایمن، retry) را بدون وابستگی می‌دهد.

## 5. طراحی (Design)
1. بررسی فلگ خاموشی → خروج با کد 0
2. Claim یک Job از `FileQueue` (قفل فایل؛ دوبار تحویل ممنوع)
3. اجرای Handler بر اساس نگاشت صریح نوع Job (بدون dispatch داینامیک ناامن)
4. موفق: ack / شکست: retry تا سقف و سپس fail + لاگ؛ خواب کوتاه سبک و ادامه
## 6. پیاده‌سازی (Implementation)

`bin/worker.php` (کد کامل):

```php
<?php
declare(strict_types=1);
// bin/worker.php — حلقه کاربر-فضا با Graceful Shutdown (SIGTERM)
require __DIR__ . '/../src/autoload.php';
use Pure\Infra\FileQueue;

$queue = new FileQueue(__DIR__ . '/../storage/queue');
$stop  = false;
$log   = static fn(string $m): int|false => file_put_contents(
    __DIR__ . '/../storage/logs/worker.log',
    date('c') . ' ' . $m . PHP_EOL, FILE_APPEND | LOCK_EX);

if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop, $log): void {
        $log('SIGTERM دریافت شد؛ خروج پس از Job جاری');
        $stop = true;
    });
}
// نگاشت صریح نوع Job به Handler (closure خالص — بدون exec/eval)
$handlers = [
    'demo.echo' => static function (array $p): bool {
        echo '[JOB] ' . json_encode($p, JSON_UNESCAPED_UNICODE) . "\n";
        return true;
    },
    'demo.fail' => static fn(array $p): bool =>
        throw new RuntimeException('خطای عمدی نمونه'),
];
$maxAttempts = 3;
while (!$stop) {
    $job = $queue->pop(); // ['id','type','payload','attempts'] یا null
    if ($job === null) { usleep(300_000); continue; } // 300ms بیکاری سبک
    $type = (string) ($job['type'] ?? '');
    try {
        ($handlers[$type] ?? throw new RuntimeException("نوع ناشناخته: {$type}"))
            ((array) ($job['payload'] ?? []));
        $queue->ack((string) $job['id']);
        echo "[OK] {$type} #" . $job['id'] . "\n";
    } catch (Throwable $e) {
        $attempts = (int) ($job['attempts'] ?? 0) + 1;
        if ($attempts < $maxAttempts) {
            $queue->retry((string) $job['id'], $attempts);
            echo "[RETRY] {$type} تلاش {$attempts}\n";
        } else {
            $queue->fail((string) $job['id'], $e->getMessage());
            echo "[FAIL] {$type}: {$e->getMessage()}\n";
        }
        $log("{$type} خطا: " . $e->getMessage());
    }
}
echo "[WORKER] خروج تمیز\n";
exit(0);
```

واحد systemd (مفهومی):

```ini
# /etc/systemd/system/app-worker.service — مفهومی
[Unit]
Description=Pure PHP Queue Worker
After=network.target
[Service]
WorkingDirectory=/var/www/app/current
ExecStart=/var/www/app/bin/php /var/www/app/current/bin/worker.php
Restart=always
RestartSec=3
KillSignal=SIGTERM
TimeoutStopSec=30
User=www-data
[Install]
WantedBy=multi-user.target
```

نگه‌بان بدون systemd:

```bash
#!/usr/bin/env bash
set -euo pipefail
PREFIX="/var/www/app"
while true; do
    "$PREFIX/bin/php" "$PREFIX/current/bin/worker.php" \
        >> "$PREFIX/storage/logs/worker.log" 2>&1 || true
    echo "[GUARD] Worker خارج شد؛ Restart تا ۳ ثانیه دیگر" \
        >> "$PREFIX/storage/logs/worker.log"
    sleep 3
done
```
## 7. مثال استفاده (Usage)

```bash
bin/php bin/worker.php &
kill -TERM $!
# خروجی انتظاری:
# [OK] demo.echo #42
# [WORKER] خروج تمیز
tail -n1 storage/logs/worker.log
# 2024-06-01T09:15:00+00:00 SIGTERM دریافت شد؛ خروج پس از Job جاری
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- `pcntl` فقط در SAPI CLI موجود است؛ Worker هرگز از وب اجرا نشود
- Jobها باید idempotent باشند (پس از Retry ممکن است دوباره اجرا شوند)
- `TimeoutStopSec` باید از بیشترین زمان Job بزرگ‌تر باشد وگرنه SIGKILL می‌آید
- throughput روی FileQueue برای حجم بسیار بالا مناسب نیست؛ سند 35-async-queue.md مطالعه شود
## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (نگاشت صریح Handler؛ بدون exec/eval؛ لاگ با LOCK_EX)
- [ ] SIGTERM باعث خروج تمیز و بدون گم‌شدن Job می‌شود
## 10. منابع و ارجاعات (References)
- php.net/manual/en/function.pcntl-signal.php
- php.net/manual/en/function.pcntl-async-signals.php
- مخزن: scaffolds/queue.php، ADR-0012-file-based-queue.md، سند D-17
