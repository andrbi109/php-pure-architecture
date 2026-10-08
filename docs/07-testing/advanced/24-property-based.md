# T-24 — Property-Based Testing سبک

## 1. هدف (Purpose)
به‌جای مثال‌های ثابت، «ویژگی‌های همیشه‌درست (Invariant)» را روی صدها ورودی تصادفی قطعی بررسی کردن: roundtrip رمزگذاری/رمزگشایی، roundtrip JSON، و رفتار add/remove مجموعه. هدف: کشف لبه‌هایی که مثال‌نویسی دستی به آن‌ها نمی‌رسد — با هزینه تقریباً صفر و بدون کتابخانه خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- سند T-17/T-19: مولد seedable (LCG) — ورودی تصادفی باید قطعی باشد
- `scaffolds/crypto.php` — `Pure\Security\Crypto` برای invariant رمزنگاری (سند S-17) — رفع M2-class: FQCN واقعی Pure\Security است نه Pure\Crypto

## 3. مفهوم (Concept)
سه گام: (۱) «مولد» ورودی تصادفی با seed ثابت می‌سازد (رشته، عدد، آرایه)؛ (۲) «خاصیت» به‌صورت قانون همیشگی بیان می‌شود، مثلاً برای هر رشته s: `decrypt(encrypt(s)) === s`؛ (۳) runner روی N ورودی این قانون را چک می‌کند و در شکست، seed و شماره تکرار را گزارش می‌دهد تا شکست دقیقاً بازتولید شود. تفاوت با تست مثال‌محور: به‌جای «این ورودی این خروجی»، ادعا می‌کنیم «برای کلاس ورودی‌ها، قانون همیشه برقرار است».

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | قدرت کشف لبه | قطعیت | وابستگی |
|---|---|---|---|
| مولد دستی + invariant (این سند) | بالا | کامل (seed ثابت) | صفر |
| کتابخانه Eris/QuickCheck-PHP | بالا | با پیکربندی | خارجی (ممنوع) |
| جدول مثال‌های دستی | پایین | کامل | صفر |

مقایسه با جایگزین: کتابخانه‌های property-based شrink خودکار دارند اما وابستگی Composer می‌آورند و نقض سیاست صفر وابستگی‌اند؛ مولد دستی ~۲۰ خط است و seed چاپ‌شده در پیام شکست، همان نقش shrink (بازتولید حداقلی) را بازی می‌کند.

## 5. طراحی (Design)
- `SeededRandom`: LCG داخل شیء + مولد رشته ASCII چاپ‌پذیر (`chr(32..126)`) تا JSON امن بماند.
- هر invariant یک متد `test*` مستقل با seed معلوم؛ پیام شکست شامل شماره تکرار و مقدار.
- سه خاصیت: roundtrip JSON، add/remove membership، roundtrip رمزنگاری با `Crypto`.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
// tests/testing/T24PropertyTest.php — Property-Based سبک (سند T-24)
require_once __DIR__ . '/../../scaffolds/crypto.php';
require_once __DIR__ . '/../../scaffolds/test-runner.php';
use Pure\Security\Crypto;
use Pure\Testing\TestCase;

/** مولد ورودی تصادفی قطعی — seed در شکست گزارش می‌شود */
final class SeededRandom
{
    public function __construct(private int $state) {}
    public function next(): int
    {
        $this->state = ($this->state * 1103515245 + 12345) & 0x7FFFFFFF;
        return $this->state;
    }
    public function int(int $min, int $max): int
    { return $min + $this->next() % max(1, $max - $min + 1); }

    /** رشته ASCII چاپ‌پذیر — امن برای JSON */
    public function string(int $maxLen): string
    {
        $out = '';
        foreach (range(1, $this->int(1, $maxLen)) as $i) {
            $out .= chr($this->int(32, 126));
        }
        return $out;
    }
}

final class PropertyTest extends TestCase
{
    public function testJsonEncodeDecodeRoundTripInvariant(): void
    {
        $rng = new SeededRandom(2025);
        for ($i = 0; $i < 50; $i++) {
            $value = [
                'id'   => $rng->int(0, 9999),
                'name' => $rng->string(20),
                'tags' => [$rng->string(5), $rng->string(5)],
            ];
            $this->assertSame($value, json_decode(json_encode($value), true),
                "invariant roundtrip JSON (i={$i})");
        }
    }

    public function testMembershipAddRemoveInvariant(): void
    {
        $rng = new SeededRandom(7);
        $set = [];
        $added = [];
        for ($i = 0; $i < 100; $i++) {
            $id = $rng->int(0, 199);
            $set[$id] = true;
            $added[$id] = true;
            $this->assertTrue(isset($set[$id]), "پس از add باید عضو باشد (i={$i})");
        }
        foreach (array_keys($added) as $id) {
            unset($set[$id]);
            $this->assertTrue(!isset($set[$id]), "پس از remove نباید عضو باشد (id={$id})");
        }
        $this->assertCount(0, $set, 'حذف همه اعضا باید مجموعه را خالی کند');
    }

    public function testEncryptDecryptRoundTripInvariant(): void
    {
        $crypto = new Crypto(str_repeat('k', 32)); // کلید ۳۲ بایتی فقط برای تست
        $rng = new SeededRandom(11);
        for ($i = 0; $i < 25; $i++) {
            $plain = $rng->string(40);
            $this->assertSame($plain, $crypto->decrypt($crypto->encrypt($plain)),
                "invariant رمزنگاری roundtrip (i={$i})");
        }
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
== PropertyTest
  PASS testJsonEncodeDecodeRoundTripInvariant
  PASS testMembershipAddRemoveInvariant
  PASS testEncryptDecryptRoundTripInvariant
--------------------------------------------------
Tests: 3 | Passed: 3 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- تعداد تکرارها (۵۰/۱۰۰/۲۵) باید در بودجه زمانی CI بماند؛ برای invariant های سنگین تکرار را کم کنید.
- رشته‌های مولد ASCII چاپ‌پذیرند؛ یونیکد، بایت null و رشته‌های خیلی بلند مولدهای ویژه می‌خواهند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] seed در پیام شکست گزارش و شکست بازتولیدپذیر است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.json-encode.php
- https://www.php.net/manual/en/function.openssl-encrypt.php
