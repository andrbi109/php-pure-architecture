# C-45 — Error Handler

## 1. هدف (Purpose)
خطاگیری سراسری متمرکز: تبدیل Warning/Notice به Exception، گرفتن استثناهای نگرفته، پوشش خطاهای Fatal با shutdown function، صفحه‌ی خطای زیبا در Development و گزارش امن با Error ID در Production. هیچ استثنایی نباید به‌صورت خام به کاربر یا ترمینال نشت کند. پیاده‌سازی مرجع: `scaffolds/error-handler.php` (کلاس `Pure\Core\ErrorHandler`) و الگوی خطاگیری: سند S-47.

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/error-handler.php` در `src/Pure/Core/` و ثبت `ErrorHandler::register()` در اولین خط Front Controller (سند C-01).
- فایل لاگ خطا: `storage/logs/error.log` (نوشتن‌پذیر، سند PS-01).
- آشنایی با `set_error_handler`، `set_exception_handler`، `register_shutdown_function` و `error_get_last`.
- sandbox: اجرای مثال‌ها با `bin/php`؛ خروجی CLI با `exit(1)` تمیز داده می‌شود.

## 3. مفهوم (Concept)
سه نقطه‌ی اتصال به PHP:
- **set_error_handler**: همه‌ی PHP errors (E_WARNING، E_NOTICE و...) را به `ErrorException` تبدیل می‌کند تا مسیر خطاگیری واحد شود؛ خطاهای خاموش‌شده با `@` نادیده گرفته می‌شوند (`error_reporting() & $no`).
- **set_exception_handler**: هر استثنای نگرفته → `report()`: تولید Error ID تصادفی با `random_bytes`، لاگ کامل (کلاس/پیام/فایل/خط/trace) و نمایش پیام عمومی به کاربر.
- **register_shutdown_function**: آخرین `error_get_last()` برای خطاهای fatal (E_ERROR/E_PARSE/...) بررسی و با سطح critical لاگ می‌شود — چنین خطاهایی به handler خطا نمی‌رسند.
در Production فقط `Error ID` به کاربر نشان داده می‌شود؛ جزئیات کامل فقط در فایل لاگ می‌ماند (نه پیام استثنا، نه مسیر فایل، نه trace). در Development پیام کامل نمایش داده می‌شود.
**پیش‌فرض امن (رفع N8)**: فلگ debug را از محیط بخوانید نه از مقدار ثابت — `ErrorHandler::register(debug: (bool) getenv('APP_DEBUG'), ...)`؛ سرور توسعه آن را روشن می‌کند (serve.sh) و در production unset می‌ماند. و مرجع property استاتیک حتماً با `$` باشد (`self::$lastErrorId`) — بدون `$`، PHP آن را ثابت نامعلوم می‌گیرد و خودِ مسیر پیام عمومیِ 500 فتال می‌شود (درس N8+ از اجرای زنده در v1.2.0).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| خطا → Exception (متمرکز) | مسیر واحد، تست‌پذیر | نیازمند discipline در catch | انتخاب |
| نمایش رشته‌ی خام خطا | دیباگ سریع | نشت مسیر/پیام حساس به کاربر | فقط Development |
| استثنا برای هر error حتی E_DEPRECATED | سخت‌گیرانه | نویز در کتابخانه‌های قدیمی | فیلتر با error_reporting |
| Whoops / کتابخانه‌ی خارجی | صفحه‌ی زیبا آماده | وابستگی خارجی | رد (ADR-0001) |

مقایسه با جایگزین: به‌جای try/catch در هر لایه، فقط یک نقطه‌ی نصب در Front Controller داریم؛ لایه‌ها فقط استثنای معنایی می‌پرند و قالب‌بندی پاسخ خطا در یک جا انجام می‌شود.

## 5. طراحی (Design)
```
Front Controller → ErrorHandler::register(debug, logFile)
 ├─ set_error_handler    → throw new ErrorException(...)  (خطا = استثنا)
 ├─ set_exception_handler→ report(e) ─┬─ logLine(error, [id] msg @ file:line)
 │                                     └─ خروجی: CLI→stderr+exit(1) | HTTP→500
 │                                        debug؟ پیام کامل : «کد پیگیری: <ErrorID>»
 └─ shutdown             → error_get_last؟ fatal → logLine(critical, ...)
Error ID = bin2hex(random_bytes(4)) — غیرمتوالی، غیرقابل حدس، برای تطبیق گزارش کاربر با لاگ
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Core;

use ErrorException;
use Throwable;

final class ErrorHandler
{
    private static bool $registered = false;
    private static bool $debug = false;
    private static string $logFile = '';
    public static ?string $lastErrorId = null; // نمایش به کاربر در Production

    /** نصب یک‌باره‌ی handlerها — در ابتدای Front Controller صدا زده می‌شود */
    public static function register(bool $debug = false, string $logFile = ''): void
    {
        if (self::$registered) { return; }
        self::$registered = true;
        self::$debug = $debug;
        self::$logFile = $logFile;

        // ۱) تبدیل همه‌ی PHP errors به ErrorException
        set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
            if (!(error_reporting() & $no)) { return true; } // خطای خاموش‌شده با @ → نادیده
            throw new ErrorException($str, 0, $no, $file, $line);
        });

        // ۲) استثناهای نگرفته → گزارش امن
        set_exception_handler(static function (Throwable $e): void {
            self::report($e);
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, '[error] ' . $e->getMessage() . PHP_EOL);
                exit(1);
            }
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            // ضد Log/XSS Injection: پیام عمومی ثابت است؛ جزئیات فقط در debug
            echo self::$debug
                ? '[500] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine()
                : '[500] خطای داخلی — کد پیگیری: ' . (self::$lastErrorId ?? 'unknown');
        });

        // ۳) خطاهای fatal که به handler خطا نمی‌رسند
        register_shutdown_function(static function (): void {
            $e = error_get_last();
            if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                self::logLine('critical', sprintf('fatal: %s @ %s:%d', $e['message'], $e['file'], $e['line']));
            }
        });
    }

    /** گزارش استثنا: Error ID تصادفی + لاگ کامل JSON Lines */
    public static function report(Throwable $e): void
    {
        self::$lastErrorId = bin2hex(random_bytes(4)); // غیرقابل حدس
        self::logLine('error', sprintf('[%s] %s: %s @ %s:%d', self::$lastErrorId, $e::class,
            $e->getMessage(), $e->getFile(), $e->getLine()));
    }

    /** نوشتن یک خط JSON در فایل لاگ (پیام از ورودی داخلی است، نه کاربر) */
    private static function logLine(string $level, string $message): void
    {
        if (self::$logFile === '') { return; }
        $line = json_encode(['ts' => date('c'), 'level' => $level, 'msg' => $message],
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
        @file_put_contents(self::$logFile, $line, FILE_APPEND | LOCK_EX);
    }
}
```

## 7. مثال استفاده (Usage)
```bash
$ bin/php -r '
require "scaffolds/error-handler.php";
Pure\Core\ErrorHandler::register(debug: false, logFile: "storage/logs/error.log");
throw new RuntimeException("دیتابیس قطع است");   // استثنای نگرفته
'
[error] دیتابیس قطع است            # stderr در CLI
$ echo $?
1
# محتوای storage/logs/error.log:
{"ts":"2024-05-01T10:20:01+00:00","level":"error","msg":"[7f2b19aa] RuntimeException: دیتابیس قطع است @ /app/run.php:4"}
```
در حالت HTTP، کاربر فقط `[500] خطای داخلی — کد پیگیری: 7f2b19aa` می‌بیند؛ پشتیبانی با همین کد در لاگ به جزئیات کامل می‌رسد. تبدیل خطا به استثنا: `$arr["x"]` روی آرایه‌ی تعریف‌نشده دیگر silently ادامه نمی‌یابد، بلکه ErrorException پرتاب می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- خطاهای parse در همان فایلی که handler در آن نصب شده قابل گرفتن نیستند (پیش از اجرا رخ می‌دهند).
- در sandbox پردازش‌ها ephemeral است؛ `register_shutdown_function` فقط در انتهای همان اجرای `bin/php` کار می‌کند.
- صفحه‌ی خطای HTML زیبا در این scaffold ساده (text/plain) است؛ برای قالب کامل View (سند C-58 view.php نه — سند View جدا) جای تعویض خروجی مشخص است.
- هرگز پیام کاربر را مستقیم در پاسخ خطا echo نکنید؛ فقط Error ID عمومی است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] در Production هیچ جزئیات داخلی (مسیر/trace/پیام) به کاربر نشت نمی‌کند و Error ID با random_bytes تولید می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.set-error-handler.php
- https://www.php.net/manual/en/function.set-exception-handler.php
- https://www.php.net/manual/en/function.register-shutdown-function.php
- https://www.php.net/manual/en/function.error-get-last.php
- https://www.php.net/manual/en/class.errorexception.php
- https://www.php.net/manual/en/function.random-bytes.php
