# T-27 — Fuzz Testing سبک

## 1. هدف (Purpose)
تزریق ورودی‌های تصادفی و خصمانه به ماژول‌های تجزیه‌کننده/اعتبارسنج (Parser/Validator) برای یافتن کرش، استثنای مدیریت‌نشده و هنگ — قبل از کاربر واقعی. این سند یک Fuzzer سبک روی `Pure\Validation\Validator` می‌سازد که با بودجه‌ی زمانی مشخص اجرا می‌شود و هیچ وابستگی خارجی ندارد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `bin/php` با `scripts/test-runner.php` (T-01، ADR-0009).
- Scaffold اعتبارسنج: `scaffolds/validator.php` (`Pure\Validation\Validator`، سند C-29).
- آشنایی با `hrtime(true)` برای سنجش زمان دقیق و `mt_srand` برای تکرارپذیری.

## 3. مفهوم (Concept)
Fuzzing ادعای «درستی» ندارد؛ ادعا فقط «عدم کرش» است: هیچ `Throwable` نباید از ماژول هدف نشت کند؛ حلقه با `hrtime(true)` تا سقف ثانیه می‌چرخد تا تست در CI قابل پیش‌بینی بماند؛ و PRNG با seed ثابت (`mt_srand`) تغذیه می‌شود تا کرشِ یافت‌شده قابل بازتولید و تبدیل به Regression Test (T-34) باشد.
ورودی‌ها از الفبای خصمانه می‌آیند: null byte، `' " < > \ ; %`، علامت RTL (`U+202E`)، رشته‌های خیلی بلند و ترکیب‌های تصادفی.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | هزینه | برد ورودی | سازگاری با مخزن |
|---|---|---|---|
| Fuzzer دستی seeded (این سند) | کم | تصادفی کور | کامل، بدون وابستگی |
| Fuzzer گرامر‌محور | متوسط | ساختارمند و عمیق‌تر | باید خودمان بنویسیم |
| ابزار خارجی (AFL/libFuzzer) | زیاد | عمیق | نیازمند C/Rust — ممنوع (ADR-0001) |
مقایسه با جایگزین: Unit Test ورودی‌های «انتخاب‌شده‌ی انسانی» را می‌آزماید و فقط جایی را می‌بیند که فکر کرده‌ایم؛ Fuzzer با تولید انبوه ورودی غیرمنتظره نقطه‌کور تخیل را جبران می‌کند ولی ادعای درستی نمی‌دهد — مکمل تست واحد است نه جایگزین آن.

## 5. طراحی (Design)
- `ValidatorFuzzer` با پارامترهای `seed`، `budgetSeconds` و `maxInputBytes` (سقف اندازه برای جلوگیری از انفجار حافظه).
- حلقه‌ی `while` بر مبنای `hrtime(true)`؛ در هر تکرار یک payload و نقشه‌ی قاعده‌ی تصادفی ساخته و به Validator داده می‌شود.
- هر `Throwable` نشتی → `RuntimeException` با hex شصت‌وچهار بایتِ payload و seed؛ برای بازتولید فقط `mt_srand(seed)` کافی است.
- خروجی آماری (تعداد تکرار، زمان، بیشینه‌ی طول) خودش موضوع ادعاهای تست است.

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/FuzzTest.php`

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';
require_once __DIR__ . '/../../scaffolds/validator.php';

use Pure\Testing\TestCase;
use Pure\Validation\Validator;

final class ValidatorFuzzer
{
    private const ALPHABET = ["'", '"', '<', '>', '\\', "\0", '%', ';', '..', 'الف', ' ', '9', '-', '@', "\u{202E}"];

    public function __construct(
        private readonly int $seed = 42,
        private readonly float $budgetSeconds = 2.0,
        private readonly int $maxInputBytes = 65536,
    ) {}

    public function run(): array
    {
        mt_srand($this->seed); // تکرارپذیری: seed ثابت => توالی ورودی ثابت
        $start = hrtime(true);
        $it = 0; $maxLen = 0;
        while (($elapsed = (hrtime(true) - $start) / 1e9) < $this->budgetSeconds) {
            $payload = $this->nextPayload();
            $maxLen = max($maxLen, strlen($payload));
            $v = (new Validator())->rules(['f' => 'required|max:' . mt_rand(1, 64) . '|regex:/^[\w \-]+$/u']);
            try {
                $v->validate(['f' => $payload]);
                $v->firstErrors();
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    "fuzz crash؛ تکرار={$it}؛ seed={$this->seed}؛ payload(hex)=" .
                    bin2hex(substr($payload, 0, 64)), 0, $e);
            }
            $it++;
        }
        return ['iterations' => $it, 'elapsed_seconds' => $elapsed, 'max_length' => $maxLen];
    }
    private function nextPayload(): string
    {
        return match (mt_rand(1, 3)) {
            1 => $this->fromAlphabet(mt_rand(1, 64)),  // ترکیب تصادفی خصمانه
            2 => $this->longPayload(),                 // رشته‌ی خیلی بلند
            default => $this->fromAlphabet(1),
        };
    }
    private function longPayload(): string
    {
        $c = $this->fromAlphabet(1);
        return str_repeat($c, min(mt_rand(1, 4096), intdiv($this->maxInputBytes, max(1, strlen($c)))));
    }
    private function fromAlphabet(int $count): string
    {
        $s = '';
        for ($i = 0; $i < $count; $i++) { $s .= self::ALPHABET[mt_rand(0, count(self::ALPHABET) - 1)]; }
        return $s;
    }
}

final class FuzzTest extends TestCase
{
    public function test_fuzz_validator_no_crash_within_budget(): void
    {
        $r = (new ValidatorFuzzer(seed: 42, budgetSeconds: 1.0))->run();
        $this->assertTrue($r['iterations'] > 0, 'حلقه‌ی fuzz نباید بدون تکرار بماند');
        $this->assertTrue($r['elapsed_seconds'] <= 1.6, 'بودجه‌ی زمانی با ۶۰٪ حاشیه رعایت شود');
        $this->assertTrue($r['max_length'] <= 65536, 'سقف اندازه‌ی ورودی نقض نشود');
    }
    public function test_fuzz_is_reproducible_with_same_seed(): void
    {
        $a = (new ValidatorFuzzer(seed: 7, budgetSeconds: 0.2))->run();
        $b = (new ValidatorFuzzer(seed: 7, budgetSeconds: 0.2))->run();
        $this->assertTrue(abs($a['iterations'] - $b['iterations']) <= 2,
            'با seed یکسان، رفتار fuzzer باید تکرارپذیر باشد (±۲ تکرار به‌دلیل زمان‌بندی)');
    }
}
```

## 7. مثال استفاده (Usage)
اجرا:
```
bin/php scripts/test-runner.php tests/Unit --filter=FuzzTest
```
خروجی انتظاری:
```
== FuzzTest
  PASS test_fuzz_validator_no_crash_within_budget
  PASS test_fuzz_is_reproducible_with_same_seed
Tests: 2 | Passed: 2 | Failed: 0
```
سناریوی کشف خطا: اگر قاعده‌ی جدیدی روی `"\0"` استثنا بدهد، `test_fuzz_validator_no_crash_within_budget` با پیام «fuzz crash؛ تکرار=N؛ seed=42؛ payload(hex)=…» FAIL می‌شود و payload دقیق در پیام برای بازتولید است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `mt_rand` رمزنگارانه نیست؛ فقط برای تکرارپذیری fuzz است. تولید مقدار امن در کد واقعی همیشه `random_bytes`/`random_int` است.
- Fuzzer کور است (بدون بازخورد پوشش)؛ عمق مسیرهای پیچیده با Grammar-based یا بررسی دستی جبران می‌شود.
- بودجه‌ی زمانی در sandbox متغیر است؛ تعداد تکرار معیار کیفیت نیست، «عدم کرش» معیار است؛ سقف `maxInputBytes` را حذف نکنید تا تست‌های مصرف حافظه CI را زمین نزنند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون شبکه/فایل حساس، سقف حافظه و زمان)
- [ ] اختصاصی: هر کرشِ یافت‌شده به Regression Test با شناسه (T-34) تبدیل شود

## 10. منابع و ارجاعات (References)
- php.net — hrtime: https://www.php.net/manual/function.hrtime.php
- php.net — mt_srand: https://www.php.net/manual/function.mt-srand.php
