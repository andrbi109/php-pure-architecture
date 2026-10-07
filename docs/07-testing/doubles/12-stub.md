# T-12 — Stub

## 1. هدف (Purpose)
الگوی Stub: پیاده‌سازی ساده‌ی یک interface با پاسخ‌های ثابت و از پیش تعیین‌شده، برای تست سرویس‌هایی که به همکاران خارجی (ایمیل، درگاه، صف) وابسته‌اند — بدون شبکه و بدون شبیه‌سازی پیشرفته.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01..T-05
- آشنایی با interface و anonymous class در PHP 8.x
- scaffold `scaffolds/test-runner.php`

## 3. مفهوم (Concept)
- **Stub** فقط «پاسخ ثابت می‌دهد»؛ هیچ انتظاری ثبت نمی‌کند و رفتار خود را نگه نمی‌دارد.
- سرویس تحت تست باید به **interface** وابسته باشد (وارونگی وابستگی)، نه به SMTP واقعی؛ Stub همان interface را پیاده می‌کند.
- دو حالت برای هر شاخه‌ی منطق: پاسخ موفق (`true`) و پاسخ ناموفق (`false`) — هرکدام یک متد تست.
- Stub با مقدار از پیش‌تنظیم (`bool $result`) ساخته می‌شود؛ سرویس مطابق آن تصمیم می‌گیرد و ما خروجی سرویس را assert می‌کنیم.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول مقایسه‌ی Test Doubles

| Double | چه می‌کند | ثبت انتظار؟ | کاربرد اصلی |
|---|---|---|---|
| Dummy | فقط جای خالی آرگومان | خیر | پر کردن امضای متد |
| **Stub (این سند)** | پاسخ ثابت از پیش‌تعریف‌شده | خیر | مسیرهای خروجی وابسته |
| Fake | پیاده‌سازی ساده‌ی واقعی (مثل آرایه‌به‌جای DB) | خیر | سناریوهای چندگامی |
| Spy | فراخوانی‌ها را ثبت می‌کند | بررسی بعدی | «آیا صدا زده شد؟» |
| Mock | انتظار صریح قبل از اجرا | بله | قرارداد تعامل |

**مقایسه با جایگزین:** Mock رفتار تعامل را می‌سنجد اما برای آن باید framework انتظار نوشت؛ Stub با چند خط کدِ ثابت، مسیرهای منطق سرویس را پوشش می‌دهد و برای معماری بدون وابستگی، شفاف‌ترین انتخاب است. تفکیک دقیق با سند 13-fake و 14-mock تکمیل می‌شود.

## 5. طراحی (Design)
- `interface Notifier { notify(string $to, string $message): bool }` — تنها قرارداد سرویس.
- `StubNotifier implements Notifier` با آرگومان سازنده‌ی `$result` — بدون هیچ منطق.
- `OrderService` فقط نوع `Notifier` را می‌شناسد؛ در تست، Stub تزریق می‌شود (تزریق سازنده).
- کلاس‌های همکار داخل فایل تست تعریف می‌شوند تا سند خودبسنده و اجراشدنی باشد.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

use Pure\Testing\TestCase;

// قرارداد سرویس — در production پیاده‌سازی واقعی (SMTP/HTTP) دارد
interface Notifier
{
    public function notify(string $to, string $message): bool;
}

// Stub: پاسخ ثابت، بدون منطق، بدون ثبت انتظار
final class StubNotifier implements Notifier
{
    public function __construct(private bool $result = true) {}

    public function notify(string $to, string $message): bool
    {
        return $this->result;
    }
}

// سرویس تحت تست — فقط به Notifier وابسته است
final class OrderService
{
    public function __construct(private Notifier $notifier) {}

    public function place(array $order): bool
    {
        if (empty($order['email'])) {
            return false; // مسیر زودهنگام بدون تماس با notifier
        }
        return $this->notifier->notify($order['email'], 'سفارش ثبت شد');
    }
}

final class OrderServiceStubTest extends TestCase
{
    public function testSuccessfulNotificationReturnsTrue(): void
    {
        $service = new OrderService(new StubNotifier(true));
        $this->assertTrue($service->place(['email' => 'ali@example.com']));
    }

    public function testFailingNotificationReturnsFalse(): void
    {
        $service = new OrderService(new StubNotifier(false));
        $this->assertFalse($service->place(['email' => 'ali@example.com']));
    }

    public function testMissingEmailShortCircuitsBeforeNotifier(): void
    {
        $service = new OrderService(new StubNotifier(true)); // حتی با stub موفق
        $this->assertFalse($service->place([]));
    }
}
```

## 7. مثال استفاده (Usage)

اجرا:

```bash
bin/php scripts/test-runner.php tests/ --filter=OrderServiceStubTest
```

خروجی انتظاری:

```
PASS  OrderServiceStubTest::testSuccessfulNotificationReturnsTrue
PASS  OrderServiceStubTest::testFailingNotificationReturnsFalse
PASS  OrderServiceStubTest::testMissingEmailShortCircuitsBeforeNotifier

3 passed, 0 failed, 0 skipped
```

جایگزین کوتاه با anonymous class:

```php
$stub = new class implements Notifier {
    public function notify(string $to, string $message): bool { return false; }
};
$this->assertFalse((new OrderService($stub))->place(['email' => 'x@example.com']));
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Stub «آیا notify صدا زده شد؟» را نمی‌سنجد — برای آن Spy/Mock لازم است.
- interface با متدهای زیاد، Stub پرحجم می‌شود؛ قرارداد را کوچک نگه دارید.
- پاسخ ثابت یعنی منطق خود Stub تست نمی‌شود — این هدف Stub هم نیست.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — هیچ شبکه و SMTP واقعی درگیر نیست
- [ ] وابستگی از طریق interface تزریق می‌شود (DIP)

## 10. منابع و ارجاعات (References)
- Interfaces — https://www.php.net/manual/en/language.oop5.interfaces.php
- Anonymous Classes — https://www.php.net/manual/en/language.oop5.anonymous.php
- Object Inheritance & Visibility — https://www.php.net/manual/en/language.oop5.visibility.php
