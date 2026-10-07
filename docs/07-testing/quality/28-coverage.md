# T-28 — Coverage دستی

## 1. هدف (Purpose)
سنجش دستی پوشش کد (Code Coverage) با Xdebug — فقط در محیط Development — برای یافتن نواحی تست‌نشده و هدف‌گذاری آگاهانه؛ به‌همراه هشدار دائمی: پوشش، «هدف» نیست بلکه «نقشه‌ی فاصله‌ها»ست. در مخزن بدون Composer، کتابخانه‌ی php-code-coverage در دسترس نیست؛ پس مستقیماً از `xdebug_get_code_coverage` استفاده می‌کنیم.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `bin/php` (ADR-0002)؛ Xdebug فقط روی ماشین توسعه با `xdebug.mode=coverage` (ADR-0002، سند 32-xdebug-dev).
- Mini Test Runner و `Pure\Testing\TestCase` (T-01).
- اجرای تست با پوشش: `bin/php -d xdebug.mode=coverage scripts/test-runner.php tests/Unit --filter=CoverageTest`.
- روی سرور عملیاتی، Xdebug نباید نصب/فعال باشد؛ تست‌ها بدون Xdebug هم باید سبز شوند (Skip آگاهانه).

## 3. مفهوم (Concept)
پوشش خط یعنی کدام خطوط حین تست اجرا شدند. Xdebug با `xdebug_start_code_coverage()` ضبط می‌کند: مقدار `1` یعنی اجرا شده، `-1` خط غیراجرایی (کامنت/امضا)، `-2` کد مرده (unreachable). تفسیر درست: «این خطوط تست نشدند» — نه «این خطوط درست تست شدند». هدف‌گذاری معقول: لایه‌ی Domain/Logic نزدیک ۹۰٪، Infra/File بدون وسواس؛ و همیشه با ردیابی خطوط حیاتی (پول، مجوز) شروع کنید، نه با عدد کلی. پوشش ۱۰۰٪ هیچ باگی در منطق ادعاها را نشان نمی‌دهد؛ تضمین کیفیت ادعاها با T-25 (Mutation) و مرور انسانی است.

## 4. تحلیل گزینه‌ها (Trade-offs)
| نوع پوشش | معنا | ابزار در مخزن | ارزش عملی |
|---|---|---|---|
| Line | خط اجرا شد یا نه | Xdebug (فقط dev) | نقشه‌ی نواحی تست‌نشده |
| Branch | هر شاخه‌ی if/match | محاسبه‌ی دستی روی داده‌ی Xdebug | کشف شرط‌های تک‌سویه |
| Path | ترکیب شاخه‌ها | عملاً ناممکن | تئوریک؛ دنبال نکنید |
| گزینه‌ی جایگزین: PCOV یا php-code-coverage | — | افزونه/کتابخانه‌ی خارجی — ممنوع (ADR-0001) | حتی اگر در دسترس بود، عدد را هدف نکنید |
مقایسه با جایگزین‌ها: Xdebug کند است (~۱۰×) ولی همین محدودیت، مزیت دارد: پوشش فقط در Development اجرا می‌شود و CI سریع می‌ماند. PCOV سریع‌تر است اما افزونه‌ی خارجی است و سیاست zero-dependency را نقض می‌کند.

## 5. طراحی (Design)
- تست موجودی Xdebug را می‌سنجد (`extension_loaded('xdebug')` + `function_exists('xdebug_start_code_coverage')`)؛ در نبود آن با پیام Skip سبز می‌ماند.
- کد هدف به‌صورت رشته (تابعی با سه شاخه) در فایل موقت نوشته و اجرا می‌شود؛ خطوط اجرایی آن معلوم است.
- سنجه‌ی نسبی: با ورودی کم، «تعداد خطوط اجراشده» کمتر از اجرای با پوشش کامل شاخه‌ها باید باشد.
- یک تست مستقل از Xdebug هم ثابت می‌کند «خطِ پوشیده ≠ ادعای درست»: تابعی کاملاً اجرا می‌شود ولی منطقش غلط است و ادعا آن را می‌گیرد.

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/CoverageTest.php`

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;

final class CoverageTest extends TestCase
{
    private const TARGET = <<<'CODE'
<?php
return static function (int $n): string {
    if ($n > 0) { return 'مثبت'; }
    if ($n < 0) { return 'منفی'; }
    return 'صفر';
};
CODE;

    /** Xdebug فقط در Development؛ نبود آن خطا نیست */
    private function coverageAvailable(): bool
    {
        return extension_loaded('xdebug') && function_exists('xdebug_start_code_coverage');
    }

    /** @return array<int, int> شماره خطوط اجراشده در فایل هدف */
    private function coveredLines(array $inputs): array
    {
        $file = sys_get_temp_dir() . '/cov-' . sha1(self::TARGET) . '.php';
        file_put_contents($file, self::TARGET);
        xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
        /** @var callable(int):string $fn */
        $fn = include $file;
        foreach ($inputs as $i) { $fn($i); }
        $cov = xdebug_get_code_coverage();
        xdebug_stop_code_coverage();
        $lines = [];
        foreach ($cov[$file] ?? [] as $line => $state) {
            if ($state === 1) { $lines[] = (int) $line; }
        }
        return $lines;
    }

    public function test_more_branch_inputs_cover_more_lines(): void
    {
        if (!$this->coverageAvailable()) {
            fwrite(STDERR, "SKIP: Xdebug با mode=coverage فعال نیست — فقط Development\n");
            $this->assertTrue(true);
            return;
        }
        $partial = count($this->coveredLines([0]));           // فقط شاخه‌ی صفر
        $full    = count($this->coveredLines([1, -1, 0]));    // هر سه شاخه
        $this->assertTrue($full > $partial,
            "پوشش کامل شاخه‌ها باید خط بیشتری اجرا کند: partial={$partial} full={$full}");
    }

    /** درس اصلی: خطِ پوشیده یعنی «اجرا شده»، نه «درست چک شده» */
    public function test_covered_line_can_still_have_wrong_logic(): void
    {
        $buggy = static fn (int $a, int $b): int => $a - $b; // باید جمع باشد؛ خط واحد، همیشه پوشیده
        $this->assertThrows(\Pure\Testing\AssertionFailed::class, static function () use ($buggy): void {
            (new CoverageTest())->assertSamePublic(5, $buggy(2, 3));
        });
    }

    /** پل کمکی برای assertion داخل closure */
    public function assertSamePublic(mixed $expected, mixed $actual): void
    {
        $this->assertSame($expected, $actual, 'ادعای مرجع: ۲+۳=۵');
    }
}
```

## 7. مثال استفاده (Usage)
اجرا با پوشش (فقط Development):
```
bin/php -d xdebug.mode=coverage scripts/test-runner.php tests/Unit --filter=CoverageTest
```
خروجی انتظاری (با Xdebug):
```
== CoverageTest
  PASS test_more_branch_inputs_cover_more_lines
  PASS test_covered_line_can_still_have_wrong_logic
Tests: 2 | Passed: 2 | Failed: 0
```
و بدون Xdebug همان سوئیت سبز می‌ماند با نکته‌ی `SKIP` روی stderr — یعنی درِ CI به Xdebug وابسته نیست.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Xdebug پرفورمنس را ~۱۰× کاهش می‌دهد؛ هرگز روی سرور عملیاتی فعال نشود.
- شماره‌ی خطوط خام معنا ندارد بدون تفسیر؛ `-1`/`-2` را از شمارش حذف کنید (کد بالا فقط `1` را می‌شمارد).
- پوششِ بالای ۹۰٪ با هزینه‌ی تست‌های شکننده‌ی بی‌ارزش به‌دست می‌آید؛ از Goodhart Law بپرهیزید: عدد را به KPI تبدیل نکنید.
- Branch/Path coverage با داده‌ی خام Xdebug باید دستی استخراج شود؛ اینجا فقط Line را خودکارسازی کرده‌ایم.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (فایل موقت محلی، بدون سرویس بیرونی)
- [ ] اختصاصی: Xdebug فقط در Development فعال است و سوئیت بدون آن هم سبز می‌ماند

## 10. منابع و ارجاعات (References)
- php.net — Xdebug coverage (مستند افزونه): https://www.php.net/manual/book.xdebug.php
- php.net — extension_loaded: https://www.php.net/manual/function.extension-loaded.php
- php.net — function_exists: https://www.php.net/manual/function.function-exists.php
