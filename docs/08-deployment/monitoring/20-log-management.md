# D-20 — Log Management

## 1. هدف (Purpose)
مدیریت چرخه عمر لاگ‌ها (Rotation، فشرده‌سازی، Retention) با ساختار پوشه استاندارد و سطح Log متفاوت per محیط، تا دیسک پر نشود و لاگ‌های قدیمی بدون دستکاری دستی فشرده و پاک شوند.

## 2. پیش‌نیازها (Prerequisites)
- `scaffolds/logger.php` با سطح‌های Log (debug/info/warning/error)
- پوشه `storage/logs` با مجوز 750 و مالک کاربر سرویس (سند D-23)
- logrotate نصب‌شده (مسیر اختیاری سیستمی؛ مسیر اصلی PHP خالص است)
- Cron ورودی دقیقه‌ای Scheduler (سند D-17)

## 3. مفهوم (Concept)
Rotation یعنی: فایل جاری تغییرنام می‌شود، فایل جدید جای آن باز می‌شود، فایل قدیمی با zlib فشرده و پس از N روز حذف می‌شود. دو مسیر:
- **logrotate سیستمی (مفهومی)**: استاندارد؛ با سیگنال `USR1` به FPM برای reopen (سند D-15)
- **Rotator خالص PHP**: بدون وابستگی، با `flock` و فشرده‌سازی `gzopen/gzwrite`؛ سطح Log per محیط از `APP_ENV` خوانده می‌شود: production=warning، staging=info، development=debug — تا لاگ تولید نه شلوغ و نه بی‌صدا باشد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| روش | مزیت | عیب |
|---|---|---|
| logrotate + copytruncate | بدون هم‌اهنگی سیگنال | چند خطِ نوشته‌شده حین کپی ممکن است گم شود |
| logrotate + SIGUSR1 به FPM | بدون از‌دست‌دادن خط | نیازمند هم‌اهنگی سیگنال و دسترسی root |
| Rotator PHP (rename + LOCK_EX) | بدون وابستگی؛ تست‌پذیر با bin/php | پروسه long-running باید مسیر را دوباره باز کند |
| فایل روزانه (پسوند تاریخ) | ساده‌ترین | مرز شبانه‌روز و تعداد فایل زیاد |

مقایسه با جایگزین: ELK/Vector جمع‌آوری مرکزی می‌دهند ولی هزینه زیرساخت و عامل (agent) می‌خواهند؛ الگوی این سند «JSONL ساخت‌یافته + rotator ساده» است که در آینده با هر ابزار جمع‌آوری مهاجرت‌پذیر می‌ماند.

## 5. طراحی (Design)
ساختار پوشه:

```text
storage/logs/
├── app.log        (JSONL — رویدادهای عمومی اپلیکیشن)
├── error.jsonl    (خروجی ErrorTracker — سند D-19)
├── scheduler.log  (خروجی Cron — سند D-17)
├── worker.log     (خروجی Queue Worker — سند D-16)
├── alerts.log     (هشدارهای Health — سند D-18)
└── archive/       (فایل‌های gz پس از Rotation)
```
قواعد: rotation وقتی حجم > 10MB؛ نگهداری فایل فعال 14 روز؛ آرشیو فشرده 90 روز؛ هر نوشتن با `LOCK_EX`؛ زمان‌بندی اجرای rotator با یک Job در `config/schedule.php` سند D-17.

## 6. پیاده‌سازی (Implementation)
`bin/log-rotate.php`:

```php
<?php
declare(strict_types=1);
// bin/log-rotate.php — Rotation، فشرده‌سازی zlib و Retention لاگ‌ها
$dir      = __DIR__ . '/../storage/logs';
$archive  = $dir . '/archive';
$maxBytes = 10 * 1024 * 1024;
$keepGz   = 90; // روز
if (!is_dir($archive)) { mkdir($archive, 0750, true); }

$rotated = 0;
$files = array_merge(glob("{$dir}/*.log") ?: [], glob("{$dir}/*.jsonl") ?: []);
foreach ($files as $file) {
    if (!is_file($file) || (int) @filesize($file) < $maxBytes) { continue; }
    $target = $archive . '/' . basename($file) . '.' . date('Ymd-His');
    $fh = fopen($file, 'c+');
    if ($fh === false || !flock($fh, LOCK_EX)) { continue; }
    rename($file, $target);                       // فایل جاری → آرشیو
    flock($fh, LOCK_UN); fclose($fh);
    $gz = gzopen("{$target}.gz", 'w9');           // فشرده‌سازی با zlib
    if ($gz !== false) {
        $src = fopen($target, 'rb');
        while ($src !== false && !feof($src)) { gzwrite($gz, (string) fread($src, 65536)); }
        if ($src !== false) { fclose($src); }
        gzclose($gz);
        unlink($target);
    }
    $rotated++;
}
$cutoff = time() - $keepGz * 86400;
foreach (glob("{$archive}/*.gz") ?: [] as $old) {
    if (filemtime($old) < $cutoff) { unlink($old); }
}
echo "[LOG-ROTATE] چرخش: {$rotated} فایل؛ نگهداری آرشیو {$keepGz} روز\n";
exit(0);
```

سطح Log per محیط — `config/logging.php`:

```php
<?php
declare(strict_types=1);
$env = (string) (getenv('APP_ENV') ?: 'production');
return [
    'env' => $env,
    'log_level' => match ($env) { 'development' => 'debug', 'staging' => 'info', default => 'warning' },
    'log_file' => __DIR__ . '/../storage/logs/app.log',
];
```

logrotate سیستمی (مفهومی — گزینه جایگزین):

```text
# /etc/logrotate.d/php-app — مفهومی
/var/www/app/storage/logs/*.log /var/www/app/storage/logs/*.jsonl {
    daily
    maxsize 10M
    rotate 14
    compress
    missingok
    create 0640 www-data www-data
    sharedscripts
    postrotate
        kill -USR1 "$(cat /var/www/app/run/php-fpm.pid 2>/dev/null)" 2>/dev/null || true
    endscript
}
```

## 7. مثال استفاده (Usage)

```bash
bin/php bin/log-rotate.php
# خروجی انتظاری: [LOG-ROTATE] چرخش: 2 فایل؛ نگهداری آرشیو 90 روز
ls storage/logs/archive/
# خروجی انتظاری: app.log.20240601-091500.gz  error.jsonl.20240601-091500.gz
```

زمان‌بندی Rotation با Job در `config/schedule.php` (سند D-17):

```php
['name' => 'log-rotate', 'at_hour' => 2, 'at_minute' => 0,
 'run' => static fn(): int => require __DIR__ . '/../bin/log-rotate.php'],
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Worker long-running (سند D-16) پس از rename به inode قدیمی می‌نویسد؛ حلقه آن باید هر تیک مسیر را بازگشایی کند
- `gzwrite` روی حجم بسیار پرنوشتار هزینه CPU دارد؛ در پیک ترافیک اجرا نشود
- logrotate سیستمی در محیط کانتینری بدون init کاربرد ندارد — Rotator PHP جایگزین است
- لاگ نباید PII داشته باشد؛ پاک‌سازی پیش از نوشتن (سند 44-logger.md)

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (مجوز پوشه 750؛ بدون PII؛ بدون باینری خارجی)
- [ ] Rotator با flock هیچ خط در حال نوشتن را گم نمی‌کند

## 10. منابع و ارجاعات (References)
- php.net/manual/en/function.gzopen.php
- php.net/manual/en/function.flock.php
- مخزن: scaffolds/logger.php، سندهای D-15 و D-17
