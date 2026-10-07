# T-14 — Mock

## 1. هدف (Purpose)
بررسی «فراخوانی متدها» در وابستگی‌های جانبی (مثل Mailer) بدون فریمورک Mock: دو راه دستی — Mock مبتنی بر Closure با انتظار از قبل تعریف‌شده، و Spy که همه فراخوانی‌ها را ثبت و بعداً ادعا می‌کند. هدف: تست تعامل (Interaction Testing) با کد ساده و شفاف.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- آشنایی با Closureها و Interface (تفاوت با Fake در سند T-13)
- سیاست صفر وابستگی (ADR-0001): ابزار Mock خارجی (Mockery و مانند آن) ممنوع

## 3. مفهوم (Concept)
Mock انتظارات را «قبل از اجرا» تعریف می‌کند و اگر سرویس طبق انتظار رفتار نکند تست شکست می‌خورد. Spy کم‌تعارف‌تر است: فقط ثبت می‌کند (to/subject/body) و ادعاها «بعد از اجرا» نوشته می‌شوند. در PHP بدون فریمورک، Spy عملاً یک کلاس دستی با آرایه `sent` است؛ Mock هم با Closure تزریقی می‌تواند پاسخ هر متد را کنترل کند (مثلاً شکست ارسال).

## 4. تحلیل گزینه‌ها (Trade-offs)

| معیار | Mock (انتظار اول) | Spy (ثبت سپس ادعا) |
|---|---|---|
| ترتیب ادعا | قبل از اجرا تعریف می‌شود | بعد از اجرا بررسی می‌شود |
| خوانایی شکست | پیام انتظار نامشخص‌تر | تاریخچه فراخوانی‌ها شفاف |
| کنترل پاسخ وابستگی | کامل (Closure) | محدود (معمولاً موفق ثابت) |

مقایسه با جایگزین: فریمورک‌های Mock انتظارات ریزدانه می‌سازند اما وابستگی dev و جادوی رفلکشن اضافه می‌کنند؛ با چند ده خط کد دستی همان قدرت برای پروژه بدون وابستگی به‌دست می‌آید و Spy برای اکثر سناریوها کافی است.

## 5. طراحی (Design)
- قرارداد `MailerContract::send(to, subject, body): bool`.
- `MailerSpy` هر فراخوانی را با آرگومان‌ها در `public array $sent` ثبت می‌کند.
- `ClosureMockMailer` علاوه بر ثبت، خروجی متد را با Closure تعیین می‌کند تا مسیر شکست سرویس تست شود.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
// tests/testing/T14MockSpyMailerTest.php — Mock و Spy دستی (سند T-14)
require_once __DIR__ . '/../../scaffolds/test-runner.php';
use Pure\Testing\TestCase;

interface MailerContract
{
    public function send(string $to, string $subject, string $body): bool;
}

/** Spy: همه فراخوانی‌ها ثبت می‌شوند؛ ادعا بعد از عمل انجام می‌شود */
final class MailerSpy implements MailerContract
{
    /** @var list<array{to: string, subject: string, body: string}> */
    public array $sent = [];
    public function send(string $to, string $subject, string $body): bool
    {
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        return true;
    }
    public function count(): int { return count($this->sent); }
    public function lastTo(): ?string
    { return $this->sent === [] ? null : $this->sent[array_key_last($this->sent)]['to']; }
}

/** Mock: انتظار با Closure تزریق می‌شود؛ خروجی متد قابل کنترل است */
final class ClosureMockMailer implements MailerContract
{
    /** @var list<array{method: string, args: array}> */
    public array $calls = [];

    public function __construct(private readonly ?\Closure $onSend = null) {}

    public function send(string $to, string $subject, string $body): bool
    {
        $this->calls[] = ['method' => 'send', 'args' => [$to, $subject, $body]];
        return $this->onSend === null ? true : ($this->onSend)($to, $subject, $body);
    }
}

/** سرویس تحت تست: در شکست ارسال، استثنا می‌دهد */
final class RegistrationService
{
    public function __construct(private readonly MailerContract $mailer) {}

    public function register(string $email, bool $welcome = true): string
    {
        if ($welcome && !$this->mailer->send($email, 'خوش‌آمدید', 'ثبت‌نام کامل شد')) {
            throw new \RuntimeException('ارسال ایمیل خوش‌آمد ناموفق بود');
        }
        return $email;
    }
}

final class MailerMockSpyTest extends TestCase
{
    public function testSpyRecordsWelcomeMail(): void
    {
        $spy = new MailerSpy();
        (new RegistrationService($spy))->register('ali@example.com');
        $this->assertSame(1, $spy->count());
        $this->assertSame('ali@example.com', $spy->lastTo());
        $this->assertSame('خوش‌آمدید', $spy->sent[0]['subject']);
    }

    public function testMockClosureReturnsFalseAndServiceThrows(): void
    {
        $mock = new ClosureMockMailer(fn (string $to): bool => str_contains($to, '@'));
        $svc = new RegistrationService($mock);
        $svc->register('ok@example.com');
        $this->assertCount(1, $mock->calls);
        $this->assertThrows(\RuntimeException::class, fn () => $svc->register('bad-email'));
        $this->assertCount(2, $mock->calls); // mock تعامل ناموفق را هم ثبت کرده
        $this->assertSame('bad-email', $mock->calls[1]['args'][0]);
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
== MailerMockSpyTest
  PASS testSpyRecordsWelcomeMail
  PASS testMockClosureReturnsFalseAndServiceThrows
--------------------------------------------------
Tests: 2 | Passed: 2 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- ادعای «دقیقاً یک‌بار» یا ترتیب صریح فراخوانی‌ها باید با `count()` و index آرایه دستی نوشته شود.
- Spy/Mock فقط تعامل را تأیید می‌کنند نه نتیجه واقعی ارسال ایمیل؛ برای رفتار واقعی از Fake استفاده کنید (T-13).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] Spy/Mock فقط با کد دستی و بدون فریمورک Mock ساخته شده

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/functions.closures.php
- https://www.php.net/manual/en/language.oop5.interfaces.php
