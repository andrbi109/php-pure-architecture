# T-02 — Assertion Library دستی

## 1. هدف (Purpose)
ساخت کتابخانه‌ی assertion کامل داخل `Pure\Testing\TestCase` با پیام‌های خطای آموزنده (انتظار/واقعی/زمینه) تا بدون PHPUnit، تشخیص علت شکست تست سریع و دقیق باشد.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01 (Runner و ساختار `scripts/test-runner.php`)
- scaffold `scaffolds/test-runner.php` — namespace `Pure\Testing`
- PHP 8.x (انواع `mixed` و Union مانند `Countable|array`)

## 3. مفهوم (Concept)
- هر assert یک قرارداد است: اگر برقرار نباشد استثنای `TestFailure` پرتاب می‌شود و Runner آن را FAIL می‌شمارد.
- **سخت‌گیری:** `assertSame` از `===` (نوع هم مقایسه می‌شود) و `assertEquals` از `==` استفاده می‌کند؛ پیش‌فرض تیم باید `assertSame` باشد.
- پیام خطا سه چیز دارد: نام assert، پیام زمینه، و dump انتظار/واقعی؛ `assertThrows` قرارداد معکوس دارد: «نبود استثنا = شکست».
- متدهای assert در `TestCase` محافظت‌شده‌اند تا فقط داخل کلاس‌های تست قابل استفاده باشند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| رویکرد | دقت مقایسه | پیام خطا | وابستگی |
|---|---|---|---|
| `assertSame` (===) | مقدار + نوع | دقیق و کم‌نویز | صفر |
| `assertEquals` (==) | فقط مقدار | گاهی گمراه‌کننده («0 == 'a'») | صفر |
| PHPUnit::assert* | — | عالی ولی سیاه‌جعبه | Composer — ممنوع |

**مقایسه با جایگزین:** assertion های PHPUnit غنی‌ترند اما نصب آن نقض معماری است؛ در کتابخانه‌ی دستی، پیام‌ها را خودمان کنترل می‌کنیم و فقط ۱۳ assert پرکاربرد را پیاده می‌کنیم — سبک، شفاف و آموزش‌پذیر.

## 5. طراحی (Design)
- هسته‌ی مشترک: `fail(assert, expected, actual, message)` که پیام یکدست فارسی/انگلیسی می‌سازد و `TestFailure` پرتاب می‌کند.
- الگوی بدنه‌ی همه‌ی assert ها: `شرط || $this->fail(...)` — کوتاه و خوانا.
- `export()`: نمایش رشته‌ها داخل کوتیشن تا خطای «فاصله‌ی نامرئی» قابل مشاهده شود.
- `assertThrows` هم نوع استثنا را چک می‌کند هم «پرتاب‌نشدن» را شکست می‌داند.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

namespace Pure\Testing;

use Countable;
use RuntimeException;
use Throwable;

final class TestFailure extends RuntimeException {}
final class SkippedTestError extends RuntimeException {}
abstract class TestCase
{
    protected function setUp(): void {}
    protected function tearDown(): void {}

    public function markTestSkipped(string $message = 'skipped'): void { throw new SkippedTestError($message); }

    protected function assertSame(mixed $e, mixed $a, string $m = ''): void { $e === $a || $this->fail('assertSame', $this->export($e), $this->export($a), $m); }

    protected function assertEquals(mixed $e, mixed $a, string $m = ''): void { $e == $a || $this->fail('assertEquals', $this->export($e), $this->export($a), $m); }

    protected function assertTrue(bool $c, string $m = ''): void { $c === true || $this->fail('assertTrue', 'true', $this->export($c), $m); }

    protected function assertFalse(bool $c, string $m = ''): void { $c === false || $this->fail('assertFalse', 'false', $this->export($c), $m); }

    protected function assertNull(mixed $a, string $m = ''): void { $a === null || $this->fail('assertNull', 'null', get_debug_type($a), $m); }

    protected function assertNotNull(mixed $a, string $m = ''): void { $a !== null || $this->fail('assertNotNull', 'غیرتهی', 'null', $m); }

    protected function assertCount(int $n, Countable|array $a, string $m = ''): void { count($a) === $n || $this->fail('assertCount', (string) $n, (string) count($a), $m); }

    protected function assertContains(mixed $needle, array $haystack, string $m = ''): void { in_array($needle, $haystack, true) || $this->fail('assertContains', $this->export($needle), 'عضو یافت نشد', $m); }

    protected function assertStringContains(string $needle, string $haystack, string $m = ''): void { str_contains($haystack, $needle) || $this->fail('assertStringContains', $needle, $haystack, $m); }

    protected function assertMatchesRegex(string $pattern, string $subject, string $m = ''): void { preg_match($pattern, $subject) === 1 || $this->fail('assertMatchesRegex', $pattern, $subject, $m); }

    protected function assertInstanceOf(string $class, mixed $actual, string $m = ''): void { $actual instanceof $class || $this->fail('assertInstanceOf', $class, get_debug_type($actual), $m); }

    protected function assertArrayHasKey(int|string $key, array $array, string $m = ''): void { array_key_exists($key, $array) || $this->fail('assertArrayHasKey', (string) $key, 'کلید یافت نشد', $m); }

    protected function assertThrows(callable $callback, string $exceptionClass, string $m = ''): void
    {
        try { $callback(); }
        catch (Throwable $thrown) { $thrown instanceof $exceptionClass || $this->fail('assertThrows', $exceptionClass, get_class($thrown), $m); return; }
        $this->fail('assertThrows', $exceptionClass, 'هیچ استثنایی پرتاب نشد', $m);
    }

    private function fail(string $assert, string $expected, string $actual, string $message): void
    { $suffix = $message === '' ? '' : " ({$message})"; throw new TestFailure("{$assert}{$suffix} — انتظار: {$expected} | واقعی: {$actual}"); }

    private function export(mixed $value): string
    { return is_string($value) ? "'{$value}'" : var_export($value, true); }
}
```

## 7. مثال استفاده (Usage)

```php
<?php
declare(strict_types=1);

use Pure\Testing\TestCase;
final class AssertionDemoTest extends TestCase
{
    public function testPassing(): void { $this->assertSame(4, 2 + 2); }

    public function testFailingWithHelpfulMessage(): void
    {
        $this->assertSame('ali', 'ALI', 'مقایسه‌ی نام کاربری حساس به حروف است');
    }
}
```

اجرا: `bin/php scripts/test-runner.php tests/ --filter=AssertionDemoTest`

خروجی انتظاری:

```
PASS  AssertionDemoTest::testPassing
FAIL  AssertionDemoTest::testFailingWithHelpfulMessage
      Pure\Testing\TestFailure: assertSame (مقایسه‌ی نام کاربری حساس به حروف است) — انتظار: 'ali' | واقعی: 'ALI'

1 passed, 1 failed, 0 skipped
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `assertEquals` با `==` رفتارهای شگفت‌انگیز دارد؛ فقط وقتی عمداً مقایسه‌ی سست می‌خواهید.
- `assertMatchesRegex` نیاز به محصورکننده‌ی معتبر دارد (مثل `/.../ `) وگرنه `preg_match` خطای compile می‌دهد.
- خروجی اشیای بزرگ در پیام خطا می‌تواند طولانی شود؛ برای اشیا `assertInstanceOf` را ترجیح دهید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — پیام خطا محتوای حساس را هش نمی‌کند، پس داده‌ی واقعی در تست نگذارید
- [ ] پوشش ۱۳ assert قراردادی + پیام آموزنده در هر شکست

## 10. منابع و ارجاعات (References)
- Comparison Operators — https://www.php.net/manual/en/language.operators.comparison.php
- var_export — https://www.php.net/manual/en/function.var-export.php
- Exceptions — https://www.php.net/manual/en/language.exceptions.php
