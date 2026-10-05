# C-26 — Command Bus سبک

## 1. هدف (Purpose)
این سند منطق Command Bus سبک را مستند می‌کند: Command Object به‌صورت readonly DTO، Handler ثبت‌شده برای هر کلاس فرمان، Middleware روی خود Bus، و Dispatch همگام. پیاده‌سازی مرجع `Pure\Bus\CommandBus` در `scaffolds/command-bus.php` است. هدف: جدا کردن «مقصود تغییر وضعیت» (create order) از «اجراکننده‌ی آن» (handler)، تا Middlewareهای عرضی (لاگ، تراکنش، اعتبارسنجی) یک‌جا و بدون تغییر handler تزریق شوند (سند A-10 / CQRS).

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 با `bin/php`؛ autoloader سند PS-02.
- کپی `scaffolds/command-bus.php` در `src/Pure/Bus/CommandBus.php`.
- مفاهیم CQRS (سند A-10) و Transaction Manager (سند C-13) برای middleware تراکنشی.

## 3. مفهوم (Concept)
Command = پیام imperative و named به‌صورت «فعل+مفعول» (CreateOrder، ActivateUser). این پیام فقط داده دارد و رفتار ندارد؛ پس `readonly` class با promoted properties بهترین شکل است. Handler منطق تغییر وضعیت را دارد و می‌تواند callable یا شیء با متد `handle()` باشد. Bus سه کار می‌کند: نگاشت کلاسِ فرمان به handler (`register`)، زنجیره‌سازی middleware حول اجرا (`pipe`)، و ارسال (`dispatch`).

زنجیره‌ی middleware مثل Onion ساخته می‌شود: از آخر به اول، هر middleware حول `$next` قبلی می‌پیچد؛ یعنی کدی که اول `pipe` شده «بیرونی‌ترین» لایه است و قبل و بعد از اجرای همه‌ی لایه‌های داخلی اجرا می‌شود — مکان ایده‌آل برای open transaction و commit/rollback.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه‌ی فراخوانی منطق نوشتن | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| فراخوانی مستقیم سرویس (`$svc->create(...)`) | کوتاه‌ترین مسیر؛ static analysis کامل | Middleware باید دستی در هر caller تکرار شود؛ cross-cuttingها پخش می‌شوند | مجاز در sliceهای ساده |
| CommandBus سبک | نقطه‌ی واحد برای لاگ/تراکنش/اعتبارسنجی؛ جای‌گزینی handler آسان | indirection؛ ردیابی handler با search | انتخاب برای مسیرهای نوشتن |
| Queue/Async command | پاسخ فوری به کاربر | پیچیدگی idempotency و خطا | خارج از محدوده (سند C-20) |
| Bus کامل با Handler Map خودکار | کمترین کد ثبت | Reflection سنگین و جادو | رد شده |

مقایسه با فراخوانی مستقیم: در مستقیم، هر controller مسئول باز کردن تراکنش و لاگ است و یادش می‌رود؛ در Bus، این‌ها یک‌بار در `pipe` نوشته می‌شوند و از handler حذف می‌شوند. هزینه‌اش یکی دو سطح indirection است که در پروژه‌ی چندنفره می‌ارزد.

## 5. طراحی (Design)
```
dispatch($command)
├─ ساخت chain: handler → mw[last] → ... → mw[first]   (onion)
├─ mw: fn(object $cmd, callable $next): mixed
│   ├─ قبل از $next(): لاگ / باز کردن تراکنش / اعتبارسنجی
│   └─ بعد از $next(): commit / متریک
└─ invoke(): بدون ثبت؟ RuntimeException | شیء بدون handle()؟ RuntimeException
قواعد فرمان:
- readonly DTO + named constructor (fromRequest) برای ساخت از HTTP
- بدون return-value معنادار: فقط شناسه/وضعیت لازم برمی‌گردد
- یک فرمان = دقیقاً یک handler (آخرین ثبت جایگزین است)
```
تصمیم‌ها: (۱) نگاشت روی `$command::class` است — بدون interface اجباری برای فرمان. (۲) dispatch همگام است و نتیجه را برمی‌گرداند؛ برای پروژه‌های سبک کافی است. (۳) Middleware ترتیب‌محور است؛ تراکنش همیشه اول pipe می‌شود تا بیرونی‌ترین باشد.

## 6. پیاده‌سازی (Implementation)
کد کامل `CreateOrder` با DTO، handler و دو middleware:
```php
<?php
declare(strict_types=1);

namespace App\Order;

use Pure\Bus\CommandBus;

/** فرمان: فقط داده — readonly یعنی غیرقابل‌تغییر پس از dispatch */
final class CreateOrder
{
    public function __construct(
        public readonly string $customerEmail,
        public readonly int $amount, // به ریال؛ بدون اعشار
    ) {}
}

final class CreateOrderHandler
{
    public function __construct(private readonly \PDO $pdo) {}

    public function handle(CreateOrder $cmd): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO orders (email, amount, status) VALUES (?, ?, ?)'
        );
        $stmt->execute([$cmd->customerEmail, $cmd->amount, 'pending']);
        return (int) $this->pdo->lastInsertId();
    }
}

// Middleware بیرونی: تراکنش — فقط اینجا commit/rollback، هیچ‌جای دیگر
$transactional = static function (object $cmd, callable $next) use ($pdo): mixed {
    $pdo->beginTransaction();
    try { $out = $next($cmd); $pdo->commit(); return $out; }
    catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
};
// Middleware داخلی: لاگ کوتاه (Logger سند C-08)
$logging = static function (object $cmd, callable $next): mixed {
    echo 'cmd: ', $cmd::class, PHP_EOL; return $next($cmd);
};
$bus = new CommandBus();
$bus->pipe($transactional);      // بیرونی‌ترین
$bus->pipe($logging);            // داخلی‌تر
$bus->register(CreateOrder::class, new CreateOrderHandler($pdo));
$orderId = $bus->dispatch(new CreateOrder('ali@example.com', 250000));
```
نکته‌ی امنیت: ورودی HTTP پیش از ساخت فرمان با Validator (سند C-29) پاک‌سازی می‌شود؛ هنگام نمایش ایمیل در view، همیشه `htmlspecialchars($email, ENT_QUOTES, 'UTF-8')`.

## 7. مثال استفاده (Usage)
```bash
# آماده‌سازی: scaffolds/command-bus.php → src/Pure/Bus/CommandBus.php
# فایل: examples/c26-command-bus-demo.php
bin/php examples/c26-command-bus-demo.php
```
خروجی انتظاری برای فرمان ثبت‌شده‌ی `CreateOrder('ali@example.com', 250000)`:
```
cmd: App\Order\CreateOrder
```
و مقدار بازگشتی `$orderId` عدد صحیح (مثلاً `1`) است. اگر فرمانی بدون handler ارسال شود: `RuntimeException: no handler registered for command: ...`. اگر handler شیء بدون متد `handle` باشد: `handler object must define handle(): ...`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Bus از ثبت شدن handlerها خبردار نیست تا dispatch — نگاشت کلاس فرمان به handler دستی است؛ برای کشف خودکار نیاز به scan دارید که عمداً حذف شده.
- همگام بودن یعنی فرمان سنگین، مسیر HTTP را بلوکه می‌کند؛ برای کار سنگین از Queue (سند C-20) استفاده کنید، نه از `retries`.
- idempotency وظیفه‌ی handler است (کلید یکتا در DB)؛ Bus خودش de-duplicate نمی‌کند.
- خطای middleware بیرونی، تراکنش را rollback می‌کند ولی خطای داخلیِ handler را نگه می‌دارد — لاگ در middleware باید از پیام exception محافظت کند (بدون dump مقادیر حساس).
- ترتیب pipe معنا دارد؛ جابجایی تراکنش و لاگ، رفتار را عوض می‌کند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x (readonly class، first-class callable)
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement در handler؛ بدون eval/exec/shell_exec/system/passthru/proc_open/popen)
- [ ] اختصاصی: هر فرمان readonly DTO است و متد نوشتن ندارد
- [ ] اختصاصی: تراکنش فقط به‌صورت middleware بیرونی مدیریت می‌شود

## 10. منابع و ارجاعات (References)
- پیاده‌سازی مرجع: `scaffolds/command-bus.php` — `Pure\Bus\CommandBus`
- php.net: https://www.php.net/manual/en/language.oop5.properties.php
- php.net: https://www.php.net/manual/en/function.is-callable.php
- اسناد مرتبط: A-10 (CQRS)، C-27 (QueryBus)، C-29 (Validator)، C-13 (Transaction)، C-20 (Queue)
