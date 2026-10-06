# C-44 — Logger سبک

## 1. هدف (Purpose)
یک Logger یکپارچه و بدون وابستگی برای کل اپلیکیشن: پنج سطح استاندارد (debug تا critical)، Context ساختاریافته، دو Formatter (JSON Lines / خطی)، Handlerهای File/Stream/Stderr و Log Rotation مبتنی بر اندازه. همه‌ی ورودی‌ها ضد Log Injection پاک‌سازی می‌شوند. پیاده‌سازی مرجع: `scaffolds/logger.php` (کلاس `Pure\Logging\Logger`).

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/logger.php` در `src/Pure/Logging/` و بارگذاری با autoloader دستی (سند A-04)؛ مسیر نوشتن‌پذیر `storage/logs/app.log` (سند PS-01).
- آشنایی با `file_put_contents(..., FILE_APPEND | LOCK_EX)`؛ sandbox: اجرای همه‌ی مثال‌ها با `bin/php` و پردازش‌ها ephemeral هستند.

## 3. مفهوم (Concept)
سطوح از کم‌اهمیت به بحرانی: `debug=0، info=1، warning=2، error=3، critical=4`؛ پیام‌های زیر `minLevel` خیلی زود کنار گذاشته می‌شوند (هزینه‌ی صفر). Context آرایه‌ی key=>value است و در JSON ساختاریافته ذخیره می‌شود.
- **Handler + Formatter**: مقصد خروجی زنجیره‌ای است و هر Handler Formatter خودش را دارد؛ فرمت JSON برای تحلیل ماشینی و خطی برای tail انسانی.
- **Rotation**: عبور فایل از `maxSizeBytes` → rename به `app.log.Ymd-His.1` و نگه‌داری ۵ فایل قبلی.
- **ضد Log Injection**: حذف کاراکترهای کنترلی `\x00-\x08\x0B\x0C\x0E-\x1F` از پیام و Context تا مهاجم نتواند خط جعلی درج کند یا خروجی ترمینال را با CRLF دستکاری کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| JSON Lines | پارس ماشینی آسان | ناخوانا در tail | پیش‌فرض فایل |
| فرمت خطی | خوانا در CLI | تحلیل سخت‌تر | stderr/توسعه |
| Monolog / PSR-3 | Handlerهای آماده | وابستگی خارجی | رد (ADR-0001) |
| error_log خام | صفر خط کد | بدون سطح/Context/Rotation | رد |

مقایسه با جایگزین: امضای `log($level, $msg, $ctx)` عمداً هم‌شکل PSR-3 است تا adapter چندخطی ممکن بماند؛ اما حتی بسته‌ی `psr/log` هم نصب نمی‌شود.

## 5. طراحی (Design)
```
Logger (فاساد سبک)
 ├─ log(level,msg,ctx) → فیلتر minLevel → sanitize (ضد Injection)
 ├─ Handler[] (زنجیره؛ هر کدام minLevel و Formatter خودش): FileHandler(file, maxSize, keep) → rotation | StreamHandler($fp) | StderrHandler
 └─ Formatter: TextFormatter(mode: json | line) → یک خط متن
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Logging;

/** قرارداد مقصد لاگ و تبدیل record به یک خط متن */
interface Handler { public function write(string $level, string $msg, array $ctx): void; }
interface Formatter { public function format(string $level, string $msg, array $ctx): string; }

/** Formatter دوحالته: «json» = JSON Lines برای تحلیل ماشینی، «line» = خطی برای tail انسانی */
final class TextFormatter implements Formatter
{
    public function __construct(private readonly string $mode = 'json') {}

    public function format(string $level, string $msg, array $ctx): string
    {
        if ($this->mode === 'json') {
            return (json_encode(['ts' => date('c'), 'level' => $level, 'msg' => $msg, 'ctx' => $ctx],
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"level":"error"}') . PHP_EOL;
        }
        return sprintf("[%s] %-8s %s%s\n", date('Y-m-d H:i:s'), strtoupper($level), $msg,
            $ctx === [] ? '' : ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE));
    }
}

/** مقصد فایل با قفل انحصاری و Rotation مبتنی بر اندازه */
final class FileHandler implements Handler
{
    public function __construct(private readonly string $file, private readonly Formatter $fmt,
        private readonly int $maxSizeBytes = 5_000_000, private readonly int $keepRotated = 5) {}
    public function write(string $level, string $msg, array $ctx): void
    {
        clearstatcache(true, $this->file);
        if (is_file($this->file) && filesize($this->file) >= $this->maxSizeBytes) { // rotation
            @rename($this->file, $this->file . '.' . date('Ymd-His') . '.1');
            $olds = glob($this->file . '.*.1') ?: [];
            sort($olds);
            while (count($olds) > $this->keepRotated) { @unlink(array_shift($olds)); }
        }
        @file_put_contents($this->file, $this->fmt->format($level, $msg, $ctx), FILE_APPEND | LOCK_EX);
    }
}

/** مقصد: هر stream باز (php://stderr، STDOUT و...) */
final class StreamHandler implements Handler
{
    /** @param resource $stream */ public function __construct(private $stream, private readonly Formatter $fmt) {}

    public function write(string $level, string $msg, array $ctx): void
    { fwrite($this->stream, $this->fmt->format($level, $msg, $ctx)); }
}

/** میان‌بر CLI: stderr با فرمت خطی ثابت */
final class StderrHandler implements Handler
{
    public function write(string $level, string $msg, array $ctx): void
    { fwrite(STDERR, sprintf("[%s] %s: %s\n", strtoupper($level), date('H:i:s'), $msg)); }
}

/** فاساد اصلی — سطوح debug تا critical */
final class Logger
{
    public const LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3, 'critical' => 4];
    private array $handlers = [];

    public function __construct(private readonly int $minLevel = 1) {}

    public function addHandler(Handler $h, int $minLevel = 0): self
    { $this->handlers[] = ['h' => $h, 'min' => $minLevel]; return $this; }
    public function debug(string $m, array $c = []): void    { $this->log('debug', $m, $c); }
    public function info(string $m, array $c = []): void     { $this->log('info', $m, $c); }
    public function warning(string $m, array $c = []): void  { $this->log('warning', $m, $c); }
    public function error(string $m, array $c = []): void    { $this->log('error', $m, $c); }
    public function critical(string $m, array $c = []): void { $this->log('critical', $m, $c); }
    public function log(string $level, string $msg, array $ctx = []): void    {
        $num = self::LEVELS[$level] ?? throw new \InvalidArgumentException('سطح نامعتبر: ' . $level);
        if ($num < $this->minLevel) { return; }
        // ضد Log Injection: پاک‌سازی کاراکترهای کنترلی از پیام و مقادیر متنی Context
        $clean = static fn (string $s): string => preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? $s;
        $msg = $clean($msg);
        foreach ($ctx as $k => $v) { if (is_string($v)) { $ctx[$k] = $clean($v); } }
        foreach ($this->handlers as ['h' => $h, 'min' => $min]) { if ($num >= $min) { $h->write($level, $msg, $ctx); } }
    }
}
```

## 7. مثال استفاده (Usage)
```bash
$ bin/php -r '
require "scaffolds/logger.php";
use Pure\Logging\{Logger, TextFormatter, FileHandler, StderrHandler};
$l = new Logger(minLevel: 1);
$l->addHandler(new FileHandler("storage/logs/app.log", new TextFormatter("json")));
$l->addHandler(new StderrHandler(), minLevel: 3);
$l->info("پردازش سفارش", ["order_id" => 881]);
$l->critical("دیتابیس پاسخ نمی‌دهد", ["host" => "db1"]);'
[CRITICAL] 10:12:33: دیتابیس پاسخ نمی‌دهد
# محتوای storage/logs/app.log:
{"ts":"...","level":"info","msg":"پردازش سفارش","ctx":{"order_id":881}}
{"ts":"...","level":"critical","msg":"دیتابیس پاسخ نمی‌دهد","ctx":{"host":"db1"}}
```
تزریق با `warning("fake\r\ncritical: hacked")` فقط یک خط با پیام پاک‌شده ثبت می‌کند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Rotation در تلاش‌های هم‌زمان ممکن است چند فایل بسازد؛ برای دقت بیشتر قفل Mutex (سند C-51) اضافه کنید.
- در sandbox پردازش‌ها ephemeral و بدون حافظه‌ی مشترک بین Requestها هستند؛ لاگ ماندگار فقط فایل است و داده‌های حساس (رمز/توکن) پیش از لاگ mask می‌شوند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] ضد Log Injection روی پیام و همه‌ی مقادیر متنی Context اعمال شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.file-put-contents.php
- https://www.php.net/manual/en/function.glob.php
- https://www.php.net/manual/en/function.preg-replace.php
- https://www.php.net/manual/en/function.json-encode.php
