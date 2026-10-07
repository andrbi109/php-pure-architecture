# T-19 — Randomness Control

## 1. هدف (Purpose)
کنترل تصادفی بودن در تست با «تزریق مولد تصادفی» و Seed کنترل‌شده: کدی که تولید کد تأیید/توکن می‌سازد باید در تولید با `random_int` امن باشد و در تست با مولد seedable قطعی. نتیجه: شکست تست همیشه قابل بازتولید و ادعای فرمت/محدوده دقیقاً قابل بررسی است.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- سند T-17 (مولد دستی seedable) و ممنوعیت `mt_srand` در تست
- تفکیک نقش‌ها: تصادف رمزنگارانه (`random_int`) فقط در تولید، LCG فقط در تست

## 3. مفهوم (Concept)
کلاس `VerificationCodeGenerator` عدد تصادفی نمی‌فهمد؛ فقط یک interface کوچک `RandomInts::int(min, max)` می‌خواهد. در تولید `SystemRandom` با `random_int` امن است؛ در تست `SeededRandom` با LCG داخل شیء، برای seed ثابت همیشه همان توالی را می‌دهد. تست می‌تواند مقدار دقیق کد برای seed معین را ادعا کند — ادعایی که با تصادف واقعی هرگز ممکن نبود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | امنیت تولید | قطعیت تست | شکست قابل بازتولید |
|---|---|---|---|
| تزریق RandomInts (دو پیاده‌سازی) | حفظ می‌شود | کامل | بله |
| فراخوانی مستقیم `random_int` | حفظ می‌شود | صفر | خیر |
| `mt_srand` + `mt_rand` | نامناسب برای رمز | با مشکل نشتی state | جزئی |

مقایسه با جایگزین: hard-code کردن کد ثابت در تست، فقط «فرمت» را می‌پوشاند و مسیر تولید واقعی را اجرا نمی‌کند؛ تزریق مولد، همان مسیر تولید را با ورودی قطعی اجرا می‌کند — پوشش و قطعیت هم‌زمان.

## 5. طراحی (Design)
- `interface RandomInts { int(int $min, int $max): int }`.
- `SystemRandom`: `random_int` (تولید). `SeededRandom`: LCG داخل شیء با seed اولیه (تست).
- `VerificationCodeGenerator` فقط به interface وابسته است و فرمت کد (طول، بازه رقم) را تضمین می‌کند.

## 6. پیاده‌سازی (Implementation)
```php
<?php

declare(strict_types=1);

// tests/testing/T19RandomnessControlTest.php — تزریق مولد تصادفی (سند T-19)
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;

interface RandomInts
{
    public function int(int $min, int $max): int;
}

/** تولید: تصادف امن رمزنگارانه */
final class SystemRandom implements RandomInts
{
    public function int(int $min, int $max): int { return random_int($min, $max); }
}

/** تست: LCG داخل شیء — برای seed ثابت، توالی ثابت */
final class SeededRandom implements RandomInts
{
    public function __construct(private int $state) {}

    public function int(int $min, int $max): int
    {
        $this->state = ($this->state * 1103515245 + 12345) & 0x7FFFFFFF;
        return $min + $this->state % max(1, $max - $min + 1);
    }
}

/** مورد تحت تست: تولید کد تأیید عددی */
final class VerificationCodeGenerator
{
    public function __construct(private readonly RandomInts $rng) {}

    public function generate(int $length = 6): string
    {
        if ($length < 4 || $length > 12) {
            throw new \InvalidArgumentException('طول کد باید بین ۴ تا ۱۲ باشد');
        }
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= (string) $this->rng->int(0, 9);
        }
        return $code;
    }
}

final class CodeGeneratorTest extends TestCase
{
    public function testSeededGenerationIsDeterministic(): void
    {
        $a = (new VerificationCodeGenerator(new SeededRandom(99)))->generate();
        $b = (new VerificationCodeGenerator(new SeededRandom(99)))->generate();
        $this->assertSame($a, $b, 'seed یکسان باید کد یکسان بدهد');
        $this->assertSame('036989', $a, 'مقدار دقیق برای seed=99 بازتولیدپذیر است');
        $this->assertMatchesRegex('/^\d{6}$/', $a);
    }

    public function testDifferentSeedsGiveDifferentCodes(): void
    {
        $codes = [];
        foreach ([1, 2, 3, 4, 5] as $seed) {
            $codes[] = (new VerificationCodeGenerator(new SeededRandom($seed)))->generate();
        }
        $this->assertTrue(count(array_unique($codes)) > 1, 'seedهای متفاوت باید کد متفاوت بدهند');
    }

    public function testSystemRandomStaysInFormat(): void
    {
        $code = (new VerificationCodeGenerator(new SystemRandom()))->generate(8);
        $this->assertMatchesRegex('/^\d{8}$/', $code);
    }
}
```

## 7. مثال استفاده (Usage)
فایل را در `tests/testing/` ذخیره کنید:

```bash
bin/php scripts/test-runner.php tests/testing
```

خروجی انتظاری:

```
== CodeGeneratorTest
  PASS testSeededGenerationIsDeterministic
  PASS testDifferentSeedsGiveDifferentCodes
  PASS testSystemRandomStaysInFormat
--------------------------------------------------
Tests: 3 | Passed: 3 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- LCG هیچ تضمین امنیتی ندارد و فقط برای تست است؛ هرگز در تولید به‌جای `random_int` استفاده نشود.
- ادعای مقدار دقیق (`036989`) به توالی LCG وابسته است؛ اگر فرمول یا ترتیب فراخوانی تغییر کند، ادعا باید به‌روز شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] تست بدون mt_srand و کاملاً قطعی است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.random-int.php
- https://www.php.net/manual/en/function.random-bytes.php
