# T-15 — Dummy

## 1. هدف (Purpose)
ساخت «شیء placeholder» برای پر کردن پارامترهای سازنده یا متدهایی که در مسیر تحت تست هرگز استفاده نمی‌شوند. Dummy هیچ رفتاری ندارد؛ فقط اجازه می‌دهد شیء واقعی (مثل سرویس هش رمز) بدون درگیر شدن با Logger واقعی یا دیتابیس ساخته و اجرا شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- درک تفاوت چهار نقش Test Double: Dummy (بی‌اثر)، Stub (خروجی ثابت)، Spy (ثبت تعامل)، Fake (رفتار سبک)
- آشنایی با return type جدید `never` در PHP 8.1

## 3. مفهوم (Concept)
فرض کنید `PasswordHasher` یک Logger را در سازنده می‌خواهد ولی فقط در مسیر خطا لاگ می‌کند. برای تست مسیر خوش‌فرض، پاس دادن Logger واقعی (نوشتن فایل) هم غیرضروری و هم شکننده است. دو گونه Dummy داریم: «منفعل» که متدهایش خالی‌اند و «سخت‌گیر» که با `never` و پرتاب `LogicException` هر فراخوانی ناخواسته را به شکست تست تبدیل می‌کند — گونه دوم ابزار تشخیص خطای طراحی است: اگر Dummy فراخوانی شد، یعنی مسیر اشتباهی را تست می‌کنید.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | خطر پنهان‌کاری | پیام شکست | کاربرد |
|---|---|---|---|
| Dummy منفعل (متد خالی) | فراخوانی ناخواسته بی‌سروصدا عبور می‌کند | ندارد | مسیرهای قطعاً غیرمرتبط |
| Dummy سخت‌گیر (`never`) | هیچ؛ منفجر می‌شود | `LogicException` واضح | تشخیص وابستگی ناخواسته |
| Logger واقعی با مسیر tmp | لاگ‌ها در تست می‌ماند | — | تست خودِ Logger |

مقایسه با جایگزین: تزریق `null` یا عبوری کار نمی‌کند چون type hint به interface اجازه null نمی‌دهد؛ Stub با خروجی ثابت هم گمراه‌کننده است چون به فراخوانی واکنش نشان می‌دهد. Dummy دقیقاً «هیچ» است و همین، معنا و ارزش آن است.

## 5. طراحی (Design)
- قرارداد `LoggerContract::log(level, message, ctx)`.
- `InertDummyLogger`: بدنه خالی برای مسیرهای قطعاً غیرمرتبط.
- `StrictDummyLogger`: بدنه با `never` و پرتاب استثنا؛ اگر سرویس مسیر اشتباه را اجرا کند، تست قرمز می‌شود.

## 6. پیاده‌سازی (Implementation)
```php
<?php

declare(strict_types=1);

// tests/testing/T15DummyLoggerTest.php — Dummy placeholder (سند T-15)
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;

interface LoggerContract
{
    public function log(string $level, string $message, array $ctx = []): void;
}

/** Dummy سخت‌گیر: اگر فراخوانی شود، تست منفجر می‌شود */
final class StrictDummyLogger implements LoggerContract
{
    public function log(string $level, string $message, array $ctx = []): never
    {
        throw new \LogicException('dummy logger هرگز نباید فراخوانی شود');
    }
}

/** Dummy منفعل: هیچ کاری نمی‌کند (برای مسیرهای قطعاً غیرمرتبط) */
final class InertDummyLogger implements LoggerContract
{
    public function log(string $level, string $message, array $ctx = []): void {} // عمداً خالی
}

/** سرویس تحت تست: Logger فقط در مسیر خطا استفاده می‌شود */
final class PasswordHasher
{
    public function __construct(private readonly LoggerContract $logger) {}

    public function hash(string $password): string
    {
        $hash = password_hash($password, PASSWORD_BCRYPT);
        if ($hash === false) {
            $this->logger->log('critical', 'bcrypt failed'); // مسیر غیرعادی
        }
        return (string) $hash;
    }
}

final class DummyTest extends TestCase
{
    public function testHasherWorksWithStrictDummy(): void
    {
        $hasher = new PasswordHasher(new StrictDummyLogger()); // logger در این مسیر استفاده نمی‌شود
        $hash = $hasher->hash('S3cret!Pass');
        $this->assertTrue(password_verify('S3cret!Pass', $hash));
        $this->assertStringContains('$2y$', $hash);
    }

    public function testInertDummyNeverInterferes(): void
    {
        $hasher = new PasswordHasher(new InertDummyLogger());
        $this->assertTrue(password_verify('pass', $hasher->hash('pass')));
    }

    public function testStrictDummyExplodesIfCalled(): void
    {
        $logger = new StrictDummyLogger();
        $this->assertThrows(\LogicException::class, fn () => $logger->log('info', 'must fail'));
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
== DummyTest
  PASS testHasherWorksWithStrictDummy
  PASS testInertDummyNeverInterferes
  PASS testStrictDummyExplodesIfCalled
--------------------------------------------------
Tests: 3 | Passed: 3 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Dummy فقط برای «مسیر تحت تست» معتبر است؛ اگر به‌مرور فراخوانی شد، تست را با Stub/Fake بازطراحی کنید نه با خالی کردن بدنه.
- `never` نیاز به PHP 8.1 دارد؛ برای نسخه‌های قدیمی‌تر از `void` + پرتاب دستی استثنا استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] Dummy سخت‌گیر در صورت فراخوانی ناخواسته تست را منفجر می‌کند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/language.types.declarations.php
- https://www.php.net/manual/en/function.password-hash.php
