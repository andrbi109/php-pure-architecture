# T-25 — Mutation Testing مفهومی

## 1. هدف (Purpose)
Mutation Testing کیفیت «تست‌ها» را می‌سنجد، نه کیفیت کد: با معیوب‌سازی عمدی و کوچکِ کد هدف بررسی می‌کنیم آیا سوئیت شکستش می‌دهد یا نه. این سند یک Mutator دستی ساده با `str_replace` روی چند عملگر می‌سازد، جهش‌ها را بر ضد تست‌ها اجرا و Mutation Score را محاسبه می‌کند — بدون هیچ ابزار خارجی (ADR-0001).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجراکننده‌ی `bin/php` (ADR-0002).
- Mini Test Runner: `bin/php scripts/test-runner.php` با `Pure\Testing\TestCase` (T-01، ADR-0009).
- یک کد هدف کوچک و خالص (بدون I/O) تا جهش‌گذاری سریع و قطعی باشد.

## 3. مفهوم (Concept)
جهش یک تغییر نحوی یک‌خطی است: جای‌به‌جایی عملگر، تغییر مقدار بازگشتی یا علامت شرط. اگر پس از جهش حتی یک تست شکست بخورد، جهش «کشته‌شده» (Killed) است؛ اگر همه سبز بمانند، جهش «مانده» (Survived) است یعنی رفتار معیوب هیچ ادعایی را نقض نمی‌کند.
`Mutation Score = (Killed ÷ کل جهش‌ها) × ۱۰۰`
نکته: جهش «هم‌ارز» (Equivalent Mutant) خروجی یکسانی با کد اصلی می‌دهد و هیچ تستی نمی‌کشدش؛ ماندنش لزوماً ضعف سوئیت نیست.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | هزینه | دقت | سازگاری با مخزن | ریسک اصلی |
|---|---|---|---|---|
| Mutator دستی با `str_replace` (این سند) | خیلی کم | متوسط (سطحی) | کامل | جهش سطحی/هم‌ارز |
| Mutator مبتنی بر AST | متوسط | بالا | نیازمند پارسر خارجی — ممنوع | وابستگی |
| ابزار خارجی مثل Infection | زیاد | بالا | نیازمند Composer | نقض zero-dependency |
| بدون سنجش کیفیت تست | صفر | صفر | کامل | اعتماد کاذب به سوئیت سبز |
مقایسه با جایگزین‌ها: Coverage (T-28) فقط «اجرا شدنِ» خط را می‌شمارد و نمی‌گوید ادعاها درست چک می‌شوند؛ مرور انسانی غیرتکرارشدنی است؛ Mutation اثر‌بخشی ادعاها را می‌آزماید ولی گران است، پس فقط روی کدهای حیاتی (پول، مجوز، رمزنگاری) اجرا شود.

## 5. طراحی (Design)
- کد هدف رشته‌ای است که با `include` یک Closure می‌سازد؛ جهش با `str_replace` روی همان رشته اعمال می‌شود.
- هر جهش در فایل موقتِ `sys_get_temp_dir()` با نام `sha1(کد)` نوشته و بارگذاری می‌شود (بدون تصادم دو فرایند).
- خروجی جهش روی ورودی‌های مرجع ثابت با خروجی کد اصلی مقایسه می‌شود؛ تفاوت یعنی Killed و Score باید ۱۰۰ بماند.
- یک قاعده‌ی هم‌ارز (`($a > $b)` → `($b < $a)`) جداگانه سنجیده می‌شود تا محدودیت دانشی مستند بماند.

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/MutationTest.php`

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;

final class SimpleMutator
{
    /** [جستجو، جایگزین، شرح] */
    private const RULES = [
        ['>', '<', 'مقایسه‌ای'],
        ['+', '-', 'حسابی'],
        ['*', '%', 'حسابی دوم'],
    ];

    /** @return array<string, string> شناسه => کد جهش‌یافته */
    public function mutate(string $code): array
    {
        $out = [];
        foreach (self::RULES as $i => [$from, $to, $label]) {
            if (str_contains($code, $from)) {
                $out['M' . ($i + 1) . ':' . $label] = str_replace($from, $to, $code);
            }
        }
        return $out;
    }
}

final class MutationTest extends TestCase
{
    private const TARGET = <<<'CODE'
<?php
return static fn (int $a, int $b, int $c): int => ($a > $b) ? $a + $b : $b * $c;
CODE;

    /** خروجی کد (اصلی یا جهش‌یافته) روی ورودی‌های مرجع */
    private function outputs(string $code): array
    {
        $file = sys_get_temp_dir() . '/mutant-' . sha1($code) . '.php';
        file_put_contents($file, $code);
        /** @var callable(int,int,int):int $fn */
        $fn = include $file;
        return [$fn(5, 2, 3), $fn(2, 5, 3), $fn(5, 5, 3)];
    }

    public function test_mutator_produces_three_mutants(): void
    {
        $mutants = (new SimpleMutator())->mutate(self::TARGET);
        $this->assertCount(3, $mutants);
        $this->assertStringContains('-', $mutants['M2:حسابی']);
    }

    public function test_all_mutants_are_killed_by_tests(): void
    {
        $expected = $this->outputs(self::TARGET); // [7, 15, 15]
        $this->assertSame([7, 15, 15], $expected);
        $killed = 0;
        $total = 0;
        foreach ((new SimpleMutator())->mutate(self::TARGET) as $code) {
            $total++;
            $killed += $this->outputs($code) !== $expected ? 1 : 0;
        }
        $this->assertSame(100, (int) round($killed / max(1, $total) * 100), 'جهش زنده مانده است');
    }

    /** جهش هم‌ارز: هیچ تستی نمی‌کشد — مستندسازی محدودیت، نه ضعف سوئیت */
    public function test_equivalent_mutant_survives(): void
    {
        $eq = str_replace('($a > $b)', '($b < $a)', self::TARGET);
        $this->assertSame($this->outputs(self::TARGET), $this->outputs($eq));
    }
}
```

## 7. مثال استفاده (Usage)
اجرا:
```
bin/php scripts/test-runner.php tests/Unit --filter=MutationTest
```
خروجی انتظاری:
```
== MutationTest
  PASS test_mutator_produces_three_mutants
  PASS test_all_mutants_are_killed_by_tests
  PASS test_equivalent_mutant_survives
Tests: 3 | Passed: 3 | Failed: 0
```
با exit code صفر. اگر ادعایی از سوئیت مرجع حذف شود، `test_all_mutants_are_killed_by_tests` با پیام «جهش زنده مانده است» FAIL می‌شود — همان لحظه‌ای که یک جهش Survived شده است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `str_replace` سطحی است؛ کامنت/رشته‌ها را هم جهش می‌دهد و AST را نمی‌بیند — ابزار آموزشی است، جایگزین Infection نیست.
- هزینه O(جهش × تست) دارد؛ روی سوئیت بزرگ فقط شبانه یا فقط روی ماژول حیاتی اجرا شود.
- جهش‌های هم‌ارز نرخ را مصنوعی پایین می‌آورند؛ هر زنده‌مانده باید دستی بررسی شود.
- فایل موقت در `sys_get_temp_dir()` ساخته می‌شود؛ در CI بهتر است پوشه‌ی موقت اختصاصی بدهید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (فقط فایل موقت محلی، بدون exec/شبکه)
- [ ] اختصاصی: Score جهش روی ماژول‌های حیاتی ۱۰۰٪ و هر زنده‌مانده بررسی دستی شود

## 10. منابع و ارجاعات (References)
- php.net — Language operators: https://www.php.net/manual/language.operators.php
- php.net — str_replace: https://www.php.net/manual/function.str-replace.php
