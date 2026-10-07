# T-04 — Error Reporting در تست

## 1. هدف (Purpose)
تبدیل همه‌ی Warning/Notice های PHP به Exception حین تست تا خطاهای خاموش پنهان نمانند، و ارائه‌ی Stack Trace تمیز و کم‌نویز برای تشخیص سریع علت شکست.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01 (Runner) و T-02 (assertion ها)
- scaffold `scaffolds/test-runner.php`
- فایل bootstrap تست: `tests/bootstrap.php`

## 3. مفهوم (Concept)
- PHP پیش‌فرض Warning را چاپ می‌کند و ادامه می‌دهد؛ در تست این یعنی «تست سبز با کد معیوب».
- با `set_error_handler` هر `E_WARNING/E_NOTICE/E_DEPRECATED` به `ErrorException` تبدیل می‌شود و تست همان لحظه FAIL می‌شود.
- اگر سطح خطا با `@` یا `error_reporting()` خاموش شده باشد، handler با `return false` کنار می‌کشد تا رفتار عادی حفظ شود.
- خطاهای Fatal (مثل Parse Error) به handler نمی‌رسند؛ با `register_shutdown_function` و `error_get_last` گزارش می‌شوند.
- Stack Trace تمیز یعنی حذف فریم‌های داخلی Runner تا اولین خط کد «شما» دیده شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی | سخت‌گیری | خطر | مناسب تست؟ |
|---|---|---|---|
| همه → Exception (E_ALL) | کامل | تست‌های قدیمی زیاد FAIL می‌شوند | بله — پیش‌فرض ما |
| فقط Log، بدون شکست | ضعیف | خطا پنهان می‌ماند | خیر |
| تبدیل به Exception به‌جز E_DEPRECATED | متوسط | ناسازگاری آینده پنهان می‌ماند | انتخاب میانی |

**مقایسه با جایگزین:** PHPUnit همین کار را با تبدیل هشدار به استثنا انجام می‌دهد؛ نسخه‌ی ما ~۳۰ خط است، بدون وابستگی، و policy دقیق E_ALL را صریحاً در کد می‌بینیم.

## 5. طراحی (Design)
- `error_reporting(E_ALL)` + handler که `ErrorException` با `$severity` پرتاب می‌کند.
- Gate اول handler: `!(error_reporting() & $no)` → `return false` (احترام به `@`).
- Shutdown hook برای FATAL ها روی `STDERR`.
- تابع کمکی `print_clean_trace()` برای نمایش فریم‌های مرتبط فقط.

## 6. پیاده‌سازی (Implementation)

```php
<?php
// tests/bootstrap.php — در ابتدای scripts/test-runner.php قبل از کشف تست‌ها require شود
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

set_error_handler(static function (int $no, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $no)) { return false; } // احترام به @ و سطوح خاموش‌شده
    throw new ErrorException($message, 0, $no, $file, $line);
});

register_shutdown_function(static function (): void {
    $last = error_get_last();
    $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
    if ($last !== null && in_array($last['type'], $fatal, true)) {
        fwrite(STDERR, "FATAL: {$last['message']} در {$last['file']}:{$last['line']}\n");
    }
});

function print_clean_trace(Throwable $e): void
{
    echo get_class($e), ': ', $e->getMessage(), "\n";
    foreach ($e->getTrace() as $index => $frame) {
        $call = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '?');
        if (str_starts_with((string) ($frame['class'] ?? ''), 'Pure\Testing\\')) { continue; } // نویز Runner
        printf("#%d %s:%s  %s\n", $index, $frame['file'] ?? 'internal', (string) ($frame['line'] ?? 0), $call);
    }
}
```

در `scripts/test-runner.php` پیش از اجرا اضافه شود: `require __DIR__ . '/../tests/bootstrap.php';`

## 7. مثال استفاده (Usage)

```php
<?php
declare(strict_types=1);

use Pure\Testing\TestCase;

final class ErrorReportingTest extends TestCase
{
    public function testUndefinedArrayKeyBecomesException(): void
    {
        $this->assertThrows(static function (): void {
            $map = [];
            $map['ghost']; // Warning «Undefined array key» → ErrorException → FAIL
        }, ErrorException::class);
    }

    public function testUserWarningBecomesException(): void
    {
        $this->assertThrows(static fn (): bool => trigger_error('منطق منسوخ شد', E_USER_WARNING), ErrorException::class);
    }
}
```

اجرا:

```bash
bin/php scripts/test-runner.php tests/ --filter=ErrorReportingTest
```

خروجی انتظاری:

```
PASS  ErrorReportingTest::testUndefinedArrayKeyBecomesException
PASS  ErrorReportingTest::testUserWarningBecomesException

2 passed, 0 failed, 0 skipped
```

اگر یک تست واقعی Warning تولید کند، خروجی FAIL شامل `ErrorException: Undefined array key "ghost" در tests/...:12` خواهد بود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `@` خطا را سرکوب می‌کند؛ در کد production آن را حذف کنید تا تست واقعیت را ببیند.
- برخی اکستنشن‌ها خطا را مستقیم به STDERR می‌نویسند و از handler عبور نمی‌کنند.
- تبدیل E_DEPRECATED به استثنا ممکن است تست توابع هسته‌ی PHP را در نسخه‌های جدید بشکند؛ policy را آگاهانه انتخاب کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — پیام خطا مسیر مطلق سرور را در CI لو نمی‌دهد (خروجی STDERR فقط محلی)
- [ ] پوشش E_ALL + گزارش FATAL در shutdown

## 10. منابع و ارجاعات (References)
- set_error_handler — https://www.php.net/manual/en/function.set-error-handler.php
- ErrorException — https://www.php.net/manual/en/class.errorexception.php
- register_shutdown_function — https://www.php.net/manual/en/function.register-shutdown-function.php
