# A-12 — معماری Event-Driven (سبک)

## 1. هدف (Purpose)

جدا کردن «رخودن یک واقعیت» از «واکنش‌های بعدی»: ناشر فقط اعلام می‌کند «سفارش ثبت شد» و از اینکه چه کسی واکنش نشان می‌دهد بی‌خبر است. دستاوردها:

- افزودن واکنش‌های جدید بدون دست‌زدن به کد اصلی (امروز ایمیل، فردا پیامک و انبارداری).
- شل‌کردن کوپلینگ بین ماژول‌ها؛ در DDD نقش **Domain Event** و در Modular Monolith نقش **Event Bus** مرزی را ایفا می‌کند (سندهای A-08 و A-09).
- پیاده‌سازی کاملاً درون-پروسه‌ای با callable (سند C-25: `scaffolds/event-dispatcher.php`)؛ بدون بروکر خارجی و بدون هیچ وابستگی.

## 2. پیش‌نیازها (Prerequisites)

- PHP 8.x با `declare(strict_types=1)`؛ اجرای همه‌چیز با `bin/php`.
- `scaffolds/event-dispatcher.php` — کلاس `Pure\Core\EventDispatcher` (Listener با اولویت، wildcard مانند `user.*`، محافظ عمق ضدحلقه).
- `scaffolds/queue.php` — کلاس `Pure\Infra\FileQueue` برای دلیوری مؤخر (push/reserve/complete/fail با rename اتمیک).
- `scaffolds/mailer.php` — کلاس `Pure\Mail\Mailer` برای Listener اعلان ایمیلی.
- آشنایی با مفهوم Domain Event در A-08 و مرزهای ماژول در A-09.

## 3. مفهوم (Concept)

- **رویداد = واقعیتِ رخ‌داده در گذشته**: نام‌گذاری زمان گذشته (`OrderPlaced`، نه `PlaceOrder`). رویداد فرمان نیست؛ اعلامِ چیزی است که دیگر اتفاق افتاده و قابل انکار نیست.
- سه نقش: **Producer** (فقط منتشر می‌کند)، **Dispatcher** (مسیررسانی با اولویت)، **Listener** (واکنش‌های مستقل که یکدیگر را نمی‌شناسند).
- در سبک سبک، اجرای Listenerها **هم‌زمان و درون همان درخواست** است؛ Listener سنگین باید کار را به صف بسپارد و سریع برگردد.
- ترتیب صحیح: ثبت واقعیت در پایگاه‌داده ← commit ← سپس dispatch؛ تا هیچ Listener روی داده‌ی نیمه‌تمام کار نکند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| Dispatcher درون-پروسه‌ای (callable) | ساده، سریع، بدون زیرساخت | خطای Listener می‌تواند درخواست را ببُرد؛ باید ایزوله شود | پیش‌فرض برنامه‌های PHP خالص |
| صف فایل‌محور (`FileQueue`) | دلیوری مؤخر، تحمل ری‌استارت، برداشت امن کار با rename اتمیک | Worker جدا (CLI/cron) لازم دارد؛ ترتیب دقیق تضمین نیست | اعلان‌ها و کارهای سنگین |
| بروکر خارجی (Redis/RabbitMQ) | ack رسمی، مقیاس، چند مصرف‌کننده | نقض سیاست «بدون وابستگی خارجی»؛ نگهداری سرویس اضافه | خارج از محدوده‌ی این مخزن |
| Event Sourcing کامل | تاریخ‌چه کامل و Replay | پیچیدگی Projection و نسخه‌بندی | نیاز واقعی به دفتر رویداد (A-07) |

**مقایسه‌ی صریح با نزدیک‌ترین جایگزین — Event Sourcing:**

| محور | Event-Driven سبک (این سند) | Event Sourcing (A-07) |
|---|---|---|
| نقش رویداد | اعلان یک‌بارمصرف پس از ثبت واقعیت | منبع حقیقت؛ State از رویدادها ساخته می‌شود |
| ذخیره‌سازی رویداد | اختیاری / معمولاً ذخیره نمی‌شود | اجباری در Event Store |
| Replay و بازسازی State | ندارد | دارد |
| پیچیدگی و ریسک | کم؛ در یک روز قابل اجرا | بالا؛ نسخه‌بندی و Projection می‌خواهد |

## 5. طراحی (Design)

```
                ┌────────────────────────┐
  ثبت سفارش ──► │       OrderService     │  Producer — فقط واقعیت را اعلام می‌کند
                └──────────┬─────────────┘
                           │ dispatch(OrderPlaced)
                           ▼
                ┌────────────────────────┐
                │     EventDispatcher    │  matching + priority + محافظ عمق
                └──────────┬─────────────┘
           ┌───────────────┴────────────────┐
           ▼ (priority 10)                 ▼ (priority 0)
   ┌─────────────────────┐        ┌─────────────────────┐
   │  MailListener       │        │  InventoryListener  │
   │  کار → FileQueue    │        │  کاهش موجودی (سریع) │
   └─────────────────────┘        └─────────────────────┘
```

ساختار پیشنهادی:

```
src/
├── Domain/Event/OrderPlaced.php      ← رویداد readonly
├── Application/OrderService.php      ← Producer
└── Listeners/MailListener.php ، InventoryListener.php
```

تصمیمات کلیدی:
1. رویداد، کلاس `readonly` با پراپرتی‌های `public readonly` است؛ پس از ساخت تغییرناپذیر است.
2. Dispatcher فقط `callable` می‌پذیرد؛ تایپ رویداد در امضای closure تعیین‌کننده است.
3. خطای یک Listener نباید ثبت سفارش را خراب کند: Listener پرریسک، خودش try/catch یا صف دارد.
4. dispatch همیشه **پس از commit تراکنش** انجام می‌شود (Best-Effort پس از واقعیت).

## 6. پیاده‌سازی (Implementation)

```php
<?php

declare(strict_types=1);

/** ۱) رویداد دامنه — واقعیتِ رخ‌داده در گذشته؛ تغییرناپذیر */
final class OrderPlaced
{
    public function __construct(
        public readonly string $orderId,
        public readonly string $sku,
        public readonly int $qty,
        public readonly string $customerEmail,
    ) {}
}

/** ۲) EventDispatcher سبک با callable — نسخه‌ی فشرده‌ی scaffolds/event-dispatcher.php */
final class EventDispatcher
{
    private const MAX_DEPTH = 8; // محافظ ضدحلقه: dispatch درون dispatch

    /** @var array<string, array<int, list<callable>>> event => priority => listeners */
    private array $listeners = [];
    private int $depth = 0;

    public function listen(string $event, callable $listener, int $priority = 0): void
    {
        $this->listeners[$event][$priority][] = $listener;
    }

    public function dispatch(object $event): void
    {
        if (++$this->depth > self::MAX_DEPTH) {
            throw new \RuntimeException('حلقه‌ی رویداد شناسایی شد (عمق مجاز ۸)');
        }
        try {
            $groups = $this->listeners[$event::class] ?? [];
            krsort($groups); // اولویت بالاتر اجرا می‌شود
            foreach ($groups as $items) {
                foreach ($items as $listener) {
                    $listener($event);
                }
            }
        } finally {
            --$this->depth;
        }
    }
}

/** ۳) Listener اعلان ایمیلی — کار سنگین به صف فایل‌محور سپرده می‌شود (scaffolds/queue.php) */
$mailListener = static function (OrderPlaced $e): void {
    // در پروژه‌ی واقعی: $queue->push(['task' => 'send-email', 'to' => $e->customerEmail])
    // سپس Worker جداگانه (CLI با bin/php) صف را reserve کرده و با Pure\Mail\Mailer می‌فرستد.
    echo "[ایمیل] کار ارسال به صف سپرده شد: {$e->customerEmail} (سفارش {$e->orderId})\n";
};

/** ۴) Listener کاهش موجودی — سریع و محلی؛ هم‌زمان با درخواست اجرا می‌شود */
$inventory = ['SKU-9' => 10]; // در پروژه‌ی واقعی: UPDATE با Prepared Statement داخل تراکنش
$inventoryListener = static function (OrderPlaced $e) use (&$inventory): void {
    $inventory[$e->sku] = ($inventory[$e->sku] ?? 0) - $e->qty;
    echo "[موجودی] {$e->sku} اکنون {$inventory[$e->sku]} عدد است\n";
};

/** ۵) سرویس سفارش — فقط واقعیت را ثبت و اعلام می‌کند؛ از واکنش‌ها بی‌خبر است */
final class OrderService
{
    public function __construct(private readonly EventDispatcher $events) {}

    public function place(string $orderId, string $sku, int $qty, string $email): OrderPlaced
    {
        // قواعد دامنه و INSERT سفارش اینجا انجام می‌شود (برای خوانایی حذف شده)
        $event = new OrderPlaced($orderId, $sku, $qty, $email);
        $this->events->dispatch($event); // فقط پس از commit تراکنش
        return $event;
    }
}

// ── سیم‌کشی و اجرای سناریو: ثبت سفارش ← دو واکنش مستقل ────────────────
$dispatcher = new EventDispatcher();
$dispatcher->listen(OrderPlaced::class, $mailListener, priority: 10);
$dispatcher->listen(OrderPlaced::class, $inventoryListener, priority: 0);

(new OrderService($dispatcher))->place('ORD-77', 'SKU-9', 1, 'customer@example.test');
```

## 7. مثال استفاده (Usage)

```bash
# کد بخش ۶ را در examples/order-events.php ذخیره کنید و با bin/php اجرا کنید:
bin/php examples/order-events.php
# خروجی انتظاری:
# [ایمیل] کار ارسال به صف سپرده شد: customer@example.test (سفارش ORD-77)
# [موجودی] SKU-9 اکنون 9 عدد است
```

## 8. محدودیت‌ها و هشدارها (Limitations)

- PHP خالص **event loop دائمی ندارد**؛ اسکریپت با پایان درخواست می‌میرد. دلیوری مؤخر فقط با Worker جداگانه (CLI با `bin/php` یا cron) معنا دارد.
- `php -S` تک‌نخی است؛ اجرای هم‌زمان Producer و Worker روی یک سرور داخلی، درخواست‌ها را صف می‌کند.
- پروسه‌ها **ephemeral** هستند؛ هر چیزی که «حتماً» باید اجرا شود را در `FileQueue` بنویسید، نه در Listener حافظه‌ای.
- ترتیب اجرای Listenerها فقط با اولویت کنترل می‌شود؛ وابستگی ترتیبی را به Listenerها تحمیل نکنید.
- در sandbox پایگاه‌داده با SQLite3 یا MariaDB کاربر-فضا (پورت 13306) در دسترس است؛ `pdo_sqlite` غایب است.

## 9. چک‌لیست کیفیت (Checklist)

- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (رویداد داده‌ی خام حمل نمی‌کند؛ خروجی Listenerها فقط echo/json_encode کنترل‌شده)
- [ ] dispatch پس از commit تراکنش + محافظ عمق ضدحلقه در Dispatcher

## 10. منابع و ارجاعات (References)

- php.net — First-class callable syntax: https://www.php.net/manual/en/functions.first-class-callable-syntax.php
- php.net — Readonly properties: https://www.php.net/manual/en/language.properties.readonly.php
- php.net — krsort (اولویت‌بندی Listenerها): https://www.php.net/manual/en/function.krsort.php
- php.net — SplObserver / SplSubject (الگوی Observer استاندارد): https://www.php.net/manual/en/class.splobserver.php
