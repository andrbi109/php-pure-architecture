# T-34 — Regression Test

## 1. هدف (Purpose)
قاعده‌ی «هر باگ رفع‌شده = یک تست دائمی»: باگ بدون تستِ نگهبان دوباره برمی‌گردد. این سند قالب استاندارد Regression Test را تثبیت می‌کند — نام‌گذاری با شناسه‌ی Issue (`test_issue_42_*`)، توضیح حداقلیِ باگ در phpdoc، و ورودی حداقلی (Minimal Repro) — و آن را با دو نمونه‌ی واقعی اجراشدنی می‌کند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `bin/php` با `scripts/test-runner.php` (T-01، ADR-0009).
- ردیاب Issue (حتی ساده): شناسه‌ی عددی + پیوند برای phpdoc هر تست.
- آشنایی با `mb_strlen` در برابر `strlen` (بایت در برابر کاراکتر) و رفتار float در PHP.

## 3. مفهوم (Concept)
چرخه‌ی حرفه‌ای رفع باگ: (۱) باگ گزارش می‌شود؛ (۲) پیش از دست‌زدن به کد، تستی می‌نویسیم که با کد فعلی FAIL شود — یعنی باگ را اجراشدنی بازتولید کرده‌ایم؛ (۳) کد را تا سبز شدن تست اصلاح می‌کنیم؛ (۴) تست تا ابد می‌ماند و در Code Review هر حذف/تغییر آن با پرسش روبه‌رو می‌شود: «چرا نگهبان کنار رفت؟».
انضباط نام‌گذاری، کلید کشف‌پذیری است: `test_issue_<id>_<رفتار>`؛ phpdoc تست باید شامل پیوند Issue، گزارش کاربر و ورودی حداقلی باشد. تست رگرسیون خوب: کوچک، قطعی (بدون زمان/شبکه)، مستقل از سایر تست‌ها، و با ادعایی که دقیقاً رفتار معیوبِ قبلی را می‌بندد — نه ادعای کلی‌تر.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه ثبت باگ | هزینه کوتاه‌مدت | هزینه بلندمدت | ریسک |
|---|---|---|---|
| تست دائمی با شناسه (این سند) | چند دقیقه | تقریباً صفر | تست‌های زیادی در طول سال |
| Fix بدون تست | صفر | باگ بازگشتی + اعتماد ازدست‌رفته | بالا |
| کامنت «// رفع شد» در کد | یک‌خطی | بلااستفاده در CI | غلط‌بودن با تغییر کد |
| تست موقت و حذف‌شدنی | کم | حفره‌ی پوشش | متوسط |
مقایسه با جایگزین: کامنت و گزارش مکتوب، «اجرا» نیستند؛ سوئیت سبزِ CI تنها مکانیزمی است که هر روز با کد فعلی سنجیده می‌شود. هزینه‌ی «شلوغی سوئیت» با نام‌گذاری یکسان (`test_issue_*`) و گروه‌بندی (T-29) مهار می‌شود.

## 5. طراحی (Design)
دو باگ واقعی‌نما به‌عنوان قالب:
| Issue | باگ | باگ‌ساز | نگهبان |
|---|---|---|---|
| #42 | جمع مالیات گرد‌شده در هر آیتم، کسور را می‌بلعید | `round()` در هر آیتم | `test_issue_42_tax_rounding_*` |
| #17 | برچسب فارسی ۱۲ حرفی، خطای max طول می‌گرفت | `strlen` (بایت) | `test_issue_17_utf8_length_*` |
اصول ساخت: باگ در phpdoc با «کد قدیمی» ثبت می‌شود؛ ادعا روی مقدار مرزی (۳۳۳ ریال با مالیات ۱۰٪ ⇒ ۳۶۶.۳) است؛ مقایسه‌ی float با تلورانس `1e-9` انجام می‌شود (هرگز `assertSame` روی اعشار). یک تست نگهبانِ ساختار هم تضمین می‌کند قاعده‌ی نام‌گذاری در کلاس رعایت می‌شود.

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/RegressionTest.php`

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;

/** رفع Issue #42: گرد کردن فقط در لایه‌ی نمایش، نه در انباشت مجموع */
final class CartTotal
{
    /** کد قدیمی (باگ‌دار): round($item * (1 + $tax)) + ... در هر آیتم */
    public static function total(array $cents, float $taxRate): float
    {
        return array_sum($cents) * (1 + $taxRate); // کسور حفظ می‌شوند
    }
}

/** رفع Issue #17: طول متن با mb_strlen (کاراکتر) نه strlen (بایت) */
final class TextTools
{
    public static function tooLong(string $value, int $max): bool
    {
        return mb_strlen($value) > $max; // کد قدیمی: strlen($value)
    }
}

final class RegressionTest extends TestCase
{
    /**
     * Issue #42 — گزارش: «جمع فاکتور کمی کمتر است».
     * ورودی حداقلی: دو آیتم ۳۳۳ ریال، مالیات ۱۰٪ ⇒ 732.6
     * کد قدیمی: round(333*1.1) + round(333*1.1) = 732 (۰.۶ ریال مفقود).
     */
    public function test_issue_42_tax_rounding_keeps_cents(): void
    {
        $total = CartTotal::total([333, 333], 0.10);
        $this->assertTrue(abs($total - 732.6) < 1e-9, "مجموع باید ۷۳۲.۶ باشد؛ بود: {$total}");
        $single = CartTotal::total([333], 0.10);
        $this->assertTrue(abs($single - 366.3) < 1e-9, "مجموع باید ۳۶۶.۳ باشد؛ بود: {$single}");
    }

    /**
     * Issue #17 — گزارش: «برچسب فارسی ۱۲ حرفی رد می‌شود».
     * strlen('الفبای فارسی') = ۲۳ بایت؛ mb_strlen = ۱۲ کاراکتر.
     */
    public function test_issue_17_utf8_length_counts_chars_not_bytes(): void
    {
        $this->assertFalse(TextTools::tooLong('الفبای فارسی', 12), '۱۲ کاراکتر باید بپذیرد');
        $this->assertTrue(TextTools::tooLong('الفبای فارسی طولانی', 12), '۱۹ کاراکتر باید رد شود');
    }

    /** نگهبان ساختار: هر تست regression باید test_issue_<id>_* نام بگیرد */
    public function test_regression_tests_are_named_with_issue_id(): void
    {
        $names = array_values(array_filter(
            get_class_methods($this),
            static fn (string $m): bool => str_starts_with($m, 'test_issue_')
        ));
        $this->assertTrue(count($names) >= 2,
            'قاعده‌ی نام‌گذاری test_issue_<id>_* نقض شده است');
        foreach ($names as $n) {
            $this->assertMatchesRegex('/^test_issue_\d+_/', $n);
        }
    }
}
```

## 7. مثال استفاده (Usage)
اجرا:
```
bin/php scripts/test-runner.php tests/Unit --filter=RegressionTest
```
خروجی انتظاری:
```
== RegressionTest
  PASS test_issue_42_tax_rounding_keeps_cents
  PASS test_issue_17_utf8_length_counts_chars_not_bytes
  PASS test_regression_tests_are_named_with_issue_id
Tests: 3 | Passed: 3 | Failed: 0
```
سناریوی بازگشت باگ: اگر کسی در Refactor دوباره `round` را داخل `CartTotal::total` بگذارد، `test_issue_42_tax_rounding_keeps_cents` با پیام «مجموع باید ۷۳۲.۶ باشد؛ بود: ۷۳۲» FAIL می‌شود و phpdoc همان تست، مسیر Issue را نشان می‌دهد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Issue ID از ردیاب بیرونی می‌آید؛ اگر ردیاب تغییر کرد، phpdocها باید پیوند جدید بگیرند.
- مقایسه‌ی float با `assertSame` ممنوع است (نمایش دودویی اعشار)؛ همیشه تلورانس نسبی/مطلق کوچک.
- تست رگرسیون باگِ «رفع‌شده» را می‌بندد، نه کلاس باگ‌ها را؛ پوشش عمومی کاری تست‌های واحد عادی است.
- حذف هر تست `test_issue_*` باید در پیام Commit با شناسه‌ی Issue توجیه شود (مثلاً ادغام با نگهبان عمومی‌تر).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون I/O، قطعی و تکرارپذیر)
- [ ] اختصاصی: هر باگ رفع‌شده پیش از Merge یک test_issue_* دارد و هرگز حذف بی‌مجاز نمی‌شود

## 10. منابع و ارجاعات (References)
- php.net — mb_strlen: https://www.php.net/manual/function.mb-strlen.php
- php.net — array_sum: https://www.php.net/manual/function.array-sum.php
- php.net — Floats (دقت): https://www.php.net/manual/language.types.float.php
