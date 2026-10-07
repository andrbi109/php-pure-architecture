# D-19 — Error Tracking

## 1. هدف (Purpose)
ثبت متمرکز خطاهای اپلیکیشن با شناسه یکتا (Error ID) در فایل و پایگاه‌داده، و ارسال اختیاری به سرویس بیرونی با HTTP Client خالص — کاربر فقط کد پیگیری ببیند و توسعه‌دهنده رد کامل داشته باشد.
## 2. پیش‌نیازها (Prerequisites)
- `scaffolds/error-handler.php`، `scaffolds/http-client.php`، `scaffolds/logger.php`
- جدول `error_log` با Migration (سند D-13)؛ PHP 8.x (named arguments، catch بدون متغیر)
## 3. مفهوم (Concept)
هر خطا یک Error ID کوتاه می‌گیرد (`bin2hex(random_bytes(8))` — قابل‌گفتن روی تلفن). سه مقصد ثبت:
1. **فایل JSONL** (`storage/logs/error.jsonl`) — همیشه، سریع، بدون وابستگی به DB
2. **جدول error_log در DB** — پرس‌وجو، گروه‌بندی و شمارش در Metrics (سند D-21)
3. **سرویس بیرونی (اختیاری)** — فقط سطح critical و فقط با Feature Flag؛ ارسال با HTTP Client خالص (stream context، Timeout 2s)
Error ID در پاسخ کاربر به‌صورت «کد پیگیری» می‌آید؛ stack و جزئیات حساس هرگز به کاربر نمی‌رسد. `fingerprint` = هش class+file+line برای گروه‌بندی خطاهای تکراری.
## 4. تحلیل گزینه‌ها (Trade-offs)

| روش | ردگیری | وابستگی | تأخیر اضافه |
|---|---|---|---|
| Error ID + فایل JSONL | متوسط | هیچ | نزدیک صفر |
| + جدول error_log در DB | بالا (پرس‌وجو/آمار) | DB موجود | ~1-2ms |
| + سرویس خارجی (Sentry-style) | بسیار بالا | شبکه + کلید API | متغیر |
| فقط error_log() داخلی PHP | ضعیف | هیچ | نزدیک صفر |

مقایسه با جایگزین: Sentry/Bugsnag دسته‌بندی و هشدار آماده می‌دهند ولی داده خطا از دامنه خارج می‌شود و Key/SDK می‌خواهد؛ این سند همان الگو (fingerprint + count + alert) را خودپیاده می‌سازد و ارسال بیرونی را اختیاری و پیش‌فرض خاموش نگه می‌دارد.

## 5. طراحی (Design)
- کلاس `Pure\Infra\ErrorTracker`: متد `capture(Throwable $e, array $ctx, string $level): string`
- ترتیب مقاصد: فایل (همیشه) → DB (اگر اتصال هست) → Webhook (فقط critical + flag)
- fail-safe: خطای خود Tracker فقط به error_log داخلی PHP می‌رود و هرگز Request را نمی‌شکند
- اتصال به `set_exception_handler` سراسری برای یک مسیر واحد
## 6. پیاده‌سازی (Implementation)

`src/Pure/Infra/ErrorTracker.php`:

```php
<?php
declare(strict_types=1);
namespace Pure\Infra;

final class ErrorTracker
{
    public function __construct(
        private string $logFile,
        private ?\PDO $pdo = null,
        private ?\Closure $webhook = null, // اختیاری: HTTP Client خالص
    ) {}

    public function capture(\Throwable $e, array $ctx = [], string $level = 'error'): string
    {
        $id = bin2hex(random_bytes(8));
        $fp = sha1($e::class . '|' . $e->getFile() . '|' . $e->getLine());
        $rec = ['id' => $id, 'ts' => date('c'), 'level' => $level, 'fingerprint' => $fp,
            'class' => $e::class, 'message' => $e->getMessage(),
            'file' => basename($e->getFile()), 'line' => $e->getLine(),
            'url' => $_SERVER['REQUEST_URI'] ?? null,
            'method' => $_SERVER['REQUEST_METHOD'] ?? null, 'ctx' => $ctx];
        @file_put_contents($this->logFile,
            json_encode($rec, JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
        if ($this->pdo !== null) {
            try {
                $st = $this->pdo->prepare(
                    'INSERT INTO error_log (id, fingerprint, level, class, message, url, created_at)
                     VALUES (:id, :fp, :lv, :cl, :ms, :url, :ts)');
                $st->execute([':id' => $id, ':fp' => $fp, ':lv' => $level,
                    ':cl' => $e::class, ':ms' => mb_substr($e->getMessage(), 0, 500),
                    ':url' => $rec['url'], ':ts' => $rec['ts']]);
            } catch (\Throwable $te) { error_log('tracker: ' . $te->getMessage()); }
        }
        if ($level === 'critical' && $this->webhook !== null) {
            try { ($this->webhook)($rec); } catch (\Throwable) { } // شکست ارسال بی‌اثر
        }
        return $id;
    }
}
```

وب‌هوک اختیاری (HTTP Client خالص + Feature Flag) و اتصال سراسری:

```php
<?php
declare(strict_types=1);
$flags = require __DIR__ . '/../config/feature-flags.php'; // scaffolds/feature-flags.php
$webhook = (($flags['external_error_sink'] ?? false) === true)
    ? static function (array $rec): void {
        $url = (string) (getenv('ERROR_SINK_URL') ?: '');
        if ($url === '') { return; }
        $body = json_encode(['error_id' => $rec['id'], 'msg' => $rec['message'],
            'fp' => $rec['fingerprint']], JSON_UNESCAPED_UNICODE);
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => "Content-Type: application/json\r\n",
            'content' => $body, 'timeout' => 2.0, 'ignore_errors' => true,
        ]]);
        @file_get_contents($url, false, $ctx); // fire-and-forget
    } : null;
$tracker = new \Pure\Infra\ErrorTracker(__DIR__ . '/../storage/logs/error.jsonl', $pdo, $webhook);
set_exception_handler(function (Throwable $e) use ($tracker): void {
    $id = $tracker->capture($e, level: 'critical'); // named argument — PHP 8
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'خطای داخلی', 'trace_id' => $id], JSON_UNESCAPED_UNICODE);
});
```

Migration جدول — `migrations/20240601_0200_create_error_log.php`:

```php
<?php
declare(strict_types=1);
return new class {
    public function up(\PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS error_log (
            id TEXT PRIMARY KEY, fingerprint TEXT NOT NULL, level TEXT NOT NULL,
            class TEXT NOT NULL, message TEXT NOT NULL, url TEXT,
            created_at TEXT NOT NULL)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_error_fp
                    ON error_log (fingerprint, created_at)");
    }
    public function down(\PDO $pdo): void { $pdo->exec('DROP TABLE IF EXISTS error_log'); }
};
```
## 7. مثال استفاده (Usage)

```bash
bin/php tests/smoke-test.php   # سناریویی که خطا تولید می‌کند
tail -n1 storage/logs/error.jsonl
# خروجی انتظاری:
# {"id":"9f2c41aa7b03d1e8","ts":"2024-06-01T09:15:00+00:00","level":"critical",
#  "fingerprint":"8d1f...","class":"RuntimeException","message":"خطای عمدی",...}
```

پاسخ کاربر: `{"error":"خطای داخلی","trace_id":"9f2c41aa7b03d1e8"}` — پشتیبانی با `trace_id` رکورد کامل را در JSONL و DB پیدا می‌کند.
## 8. محدودیت‌ها و هشدارها (Limitations)
- Webhook باید fail-safe باشد؛ زیرساخت خطا هرگز خودش خطا تولید نکند
- حجم جدول `error_log` با Retention پاک‌سازی می‌شود (سند D-20)؛ index روی fingerprint ضروری است
- داده حساس (رمز، توکن، کوکی) در `ctx` ممنوع؛ پیش از capture پاک‌سازی شود (سند 44-logger.md)
- ارسال بیرونی فقط critical و فقط با `external_error_sink` فعال می‌شود
## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون افشای stack به کاربر؛ Error ID کوتاه؛ fail-safe)
- [ ] هر خطای مدیریت‌نشده یک Error ID یکتا در فایل و DB می‌گیرد
## 10. منابع و ارجاعات (References)
- php.net/manual/en/function.set-exception-handler.php
- php.net/manual/en/context.http.php
- مخزن: scaffolds/error-handler.php، scaffolds/http-client.php، سند D-21
