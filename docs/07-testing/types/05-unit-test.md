# T-05 — Unit Test

## 1. هدف (Purpose)
الگوی تست واحد برای کلاس‌های خالص: تست `Pure\Validation\Validator` در انزوا، بدون هیچ I/O، با سرعت میلی‌ثانیه‌ای و نام‌گذاری استاندارد Arrange-Act-Assert.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01..T-04 (Runner، assertion ها، lifecycle، error reporting)
- scaffold `scaffolds/validator.php` — API واقعی نمونه‌محور است: `(new Validator())->rules(['email' => 'required|email'])`، `validate($data): bool`، `errors()`، `firstErrors()` — هیچ متد استاتیک قاعده‌ای وجود ندارد
- اجرا با `bin/php scripts/test-runner.php tests/`

## 3. مفهوم (Concept)
- **Unit Test** کوچک‌ترین واحد — معمولاً یک کلاس/متد — را بدون وابستگی بیرونی می‌سنجد.
- قرارداد AAA: `Arrange` (آماده‌سازی ورودی)، `Act` (فراخوانی)، `Assert` (بررسی نتیجه) — به‌صورت کامنت یا بلوک‌های جدا.
- نام متد باید جملۀ رفتاری باشد: `testEmailWithoutAtSignFails` نه `testEmail2`.
- هیچ I/O ممنوع: بدون فایل، شبکه، DB، `sleep` — این مرز تست Integration است (سند T-06).
- اگر وابستگی خارجی هست، ابتدا با Stub/Interface جدا کنید (سند T-12).

## 4. تحلیل گزینه‌ها (Trade-offs)

| نوع تست | دامنه | I/O | سرعت هر تست | تعداد ایده‌آل |
|---|---|---|---|---|
| Unit (این سند) | یک کلاس | صفر | <۵ms | زیاد (۷۰٪+) |
| Integration (T-06) | چند کلاس/DB | بله | ده‌ها ms | متوسط |
| Functional (T-07) | Request→Response | خیر (in-process) | کم | کم |
| E2E (T-09) | کل سیستم | بله | ثانیه | حداقلی |

**مقایسه با جایگزین:** می‌شد Validator را فقط از طریق HTTP تست کرد؛ اما چرخه‌ی کامل برای هر حالت مرزی کند و شکننده است. تست واحد همان منطق را با صدها حالت مرزی در چند میلی‌ثانیه پوشش می‌دهد.

## 5. طراحی (Design)
- هر کلاس production یک کلاس `*Test` هم‌نام: `Validator` → `ValidatorTest`.
- برای هر رفتار یک متد؛ حالت‌های مرزی هر رفتار در همان متد یا متد جدا.
- فقط ورودی/خروجی عمومی را تست کنید، نه property های خصوصی.
- کلاس‌های تست در `tests/` با namespace پیش‌فرض تا کشف Runner ساده بماند.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

use Pure\Testing\TestCase;
use Pure\Validation\Validator;

final class ValidatorTest extends TestCase
{
    public function testValidEmailReturnsTrue(): void
    {
        // Arrange
        $v = (new Validator())->rules(['email' => 'required|email']);
        // Act
        $ok = $v->validate(['email' => 'ali@example.com']);
        // Assert
        $this->assertTrue($ok);
        $this->assertSame([], $v->errors()); // Error Bag خالی
    }

    public function testEmailWithoutAtSignFails(): void
    {
        $v = (new Validator())->rules(['email' => 'required|email']);
        $this->assertFalse($v->validate(['email' => 'ali.example.com']));
        $this->assertArrayHasKey('email', $v->errors());     // خطا per-field ثبت می‌شود
        $this->assertArrayHasKey('email', $v->firstErrors()); // فقط خطای اول هر فیلد
    }

    public function testMinLengthBoundaryValues(): void
    {
        // قاعده‌ی min روی رشته با mb_strlen سنجیده می‌شود — مرز دقیق
        $v = (new Validator())->rules(['name' => 'required|min:4']);
        $this->assertTrue($v->validate(['name' => 'abcd']));  // دقیقاً مرز
        $this->assertFalse($v->validate(['name' => 'abc']));  // زیر مرز
    }

    public function testRequiredRejectsEmptyString(): void
    {
        $v = (new Validator())->rules(['name' => 'required']);
        $this->assertFalse($v->validate(['name' => '']));
        $this->assertTrue($v->validate(['name' => 'متن']));
        // رفتار واقعی scaffold: فقط null/''/[] «غایب» شمرده می‌شوند؛ رشته‌ی whitespace حاضر است
        $this->assertTrue($v->validate(['name' => '   ']));
    }

    public function testRequiredRejectsNull(): void
    {
        $v = (new Validator())->rules(['name' => 'required']);
        $this->assertFalse($v->validate(['name' => null]));
    }
}
```

## 7. مثال استفاده (Usage)

اجرا:

```bash
bin/php scripts/test-runner.php tests/ --filter=ValidatorTest
```

خروجی انتظاری:

```
PASS  ValidatorTest::testValidEmailReturnsTrue
PASS  ValidatorTest::testEmailWithoutAtSignFails
PASS  ValidatorTest::testMinLengthBoundaryValues
PASS  ValidatorTest::testRequiredRejectsEmptyString
PASS  ValidatorTest::testRequiredRejectsNull

5 passed, 0 failed, 0 skipped
```

زمان کل اجرا باید در حد چند میلی‌ثانیه باشد؛ اگر کند است، جای I/O پنهان جست‌وجو کنید.

## 8. محدودیت‌ها و هشدارها (Limitations)
- تست واحد کلاس‌های پرمتد به تعویق‌انداختن refactor کمک نمی‌کند؛ رفتارها را کامل پوشش دهید.
- API واقعی Validator نمونه‌محور است (`rules()`/`validate()`/`errors()`/`firstErrors()`)؛ هر تست Validator تازه‌ی خودش را می‌سازد — متد استاتیک قاعده‌ای در scaffold وجود ندارد.
- تست واحد، یکپارچگی با DB/HTTP را تضمین نمی‌کند؛ T-06/T-08 مکمل‌اند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — بدون داده‌ی واقعی کاربر در تست
- [ ] هر متد تست دقیقاً یک رفتار + حالت‌های مرزی (AAA)

## 10. منابع و ارجاعات (References)
- filter_var — https://www.php.net/manual/en/function.filter-var.php
- mb_strlen — https://www.php.net/manual/en/function.mb-strlen.php
- Arrow Functions — https://www.php.net/manual/en/functions.arrow.php
