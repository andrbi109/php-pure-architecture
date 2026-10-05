# C-27 — Query Handler سبک

## 1. هدف (Purpose)
این سند منطق سمتِ خواندن CQRS را مستند می‌کند: Query Object، Query Handler، و Read Model projection سبک روی SQLite. پیاده‌سازی مرجع `Pure\Bus\QueryBus` در `scaffolds/query-bus.php` است. هدف: همه‌ی خواندن‌ها از یک دروازه با «قرارداد ورودی مشخص» عبور کنند تا ساخت DTOهای خواندنی (Projection) از منطق دامنه جدا شود و خواندن هرگز وضعیت را تغییر ندهد (سند A-10).

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 با `bin/php`؛ ext-pdo_sqlite (بررسی با `bin/php scripts/verify-php-env.php`).
- کپی `scaffolds/query-bus.php` در `src/Pure/Bus/QueryBus.php` و `scaffolds/pdo-factory.php` در `src/Pure/Db/PdoFactory.php`.
- سند C-26 برای نیمه‌ی نوشتن؛ ADR-0005 (تصمیم SQLite/PDO).

## 3. مفهوم (Concept)
Query = پیام declarative به‌صورت «سؤال» (FindOrdersByEmail). Handler آن یک مقدار برمی‌گرداند — معمولاً آرایه‌ی ساده یا DTO خواندنی، نه Entity دامنه. Read Model = نمایِ بهینه‌شده برای خواندن: یا یک جدول flat از پیش پروژه‌شده که commandها موقع نوشتن آن را به‌روز می‌کنند، یا projection در لحظه با SELECT/JOIN/تجمیع. در این نسخه‌ی سبک projection «on-demand» است: هر query خودش SELECT آماده می‌کند و نتیجه را به آرایه‌ی قابل‌سریال‌سازی تبدیل می‌کند (سریالایز: سند C-30).

قواعد: query هیچ write نمی‌کند؛ ورودی‌های کاربر فقط با Prepared Statement به SQL می‌روند؛ ترتیب ستون‌های خروجی قرارداد API است و در handler مستند می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه‌ی خواندن | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| SELECT مستقیم در Controller | سریع‌ترین نوشتن | SQL پخش در view-layer؛ بدون قرارداد؛ تست سخت | رد برای پروژه‌ی واقعی |
| QueryBus + Handler | نقطه‌ی واحد؛ قابل تست با PDO fake؛ قرارداد صریح | یک لایه‌ی indirection | انتخاب پیش‌فرض |
| Read Model ازپیش‌پروژه‌شده (جدول گزارش) | خواندن فوق‌سریع؛ JOIN صفر | همگام نگه‌داشتن با write ها | فقط برای گزارش‌های سنگین |
| ORM/query-builder کامل | امکانات | وابستگی خارجی؛ abstraction leak | رد (ADR-0001) |

مقایسه‌ی CommandBus با QueryBus در §5؛ تفاوت ماهوی: فرمان «دستور» است و شکستش استثناست، پرس‌وجو «سؤال» است و نبودنِ نتیجه یک خروجی معتبر (null/آرایه‌ی خالی) است — نه استثنا.

## 5. طراحی (Design)
| جنبه | CommandBus (C-26) | QueryBus (C-27) |
|---|---|---|
| ماهیت پیام | imperative: CreateOrder | declarative: FindOrdersByEmail |
| تغییر وضعیت | دارد | ندارد (قرارداد) |
| خروجی | شناسه/وضعیت؛ عمداً کم | داده برای نمایش؛ آزاد |
| Middleware | دارد (pipe) | ندارد — سبکِ خواندن |
| شکست | RuntimeException منطقی | نتیجه‌ی خالی معتبر است |
| تراکنش | لازم | لازم نیست |

```
ask($query) → resolve(): handler ثبت‌شده برای $query::class
├─ callable → $handler($query)
└─ object   → $handler->handle($query)
Projection: SELECT flat → آرایه‌ی dot-safe (کلیدهای ثابت) → JSON (C-30)
```
تصمیم‌ها: (۱) بدون middleware چون خواندن‌ها idempotent و بی‌side-effect هستند و پیچیدگی نمی‌ارزد. (۲) خروجی handler آرایه‌ی استاندارد است نه Entity — تا view/API مستقیماً سریالایز شود. (۳) ورودی‌ها در Query Object immutable هستند.

## 6. پیاده‌سازی (Implementation)
کد کامل: جدول، projection handler و اجرا با SQLite — همه در یک فایل اجراشدنی:
```php
<?php
declare(strict_types=1);

namespace App\Read;

use Pure\Bus\QueryBus;
use PDO;

/** سؤال: readonly — چه کسی، چه سفارش‌هایی */
final class FindOrdersByEmail
{
    public function __construct(public readonly string $email) {}
}

final class FindOrdersByEmailHandler
{
    public function __construct(private readonly PDO $pdo) {}

    /** Read Model: نمای flat برای جدول سفارش‌ها — هرگز write نمی‌کند */
    public function handle(FindOrdersByEmail $q): array
    {
        // Prepared Statement — ورودی کاربر هیچ‌گاه interpolate نمی‌شود
        $stmt = $this->pdo->prepare(
            'SELECT id, amount, status, created_at FROM orders WHERE email = ? ORDER BY id DESC LIMIT 20'
        );
        $stmt->execute([$q->email]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // پارسر کوچک: تبدیل ردیف خام به DTO خواندنی (کلیدهای ثابت)
        return array_map(static fn (array $r): array => [
            'id'          => (int) $r['id'],
            'amount'      => (int) $r['amount'],
            'status'      => (string) $r['status'],
            'created_at'  => (string) $r['created_at'],
        ], $rows);
    }
}

// سیم‌کشی:
$bus = new QueryBus();
$bus->register(FindOrdersByEmail::class, new FindOrdersByEmailHandler($pdo));
$orders = $bus->ask(new FindOrdersByEmail('ali@example.com'));
echo json_encode($orders, JSON_THROW_ON_ERROR), PHP_EOL;
```

## 7. مثال استفاده (Usage)
```bash
# آماده‌سازی: scaffolds → src/Pure/... سپس:
# فایل: examples/c27-query-demo.php
bin/php examples/c27-query-demo.php
```
دیتای نمونه: یک جدول `orders(email, amount, status, created_at)` با دو ردیف برای `ali@example.com`. خروجی انتظاری:
```json
[{"id":2,"amount":120000,"status":"paid","created_at":"2025-01-01 10:00:00"},
 {"id":1,"amount":250000,"status":"pending","created_at":"2024-12-31 09:00:00"}]
```
اگر پرس‌وجوی بدون handler ارسال شود: `RuntimeException: no handler registered for query: ...`. برای ایمیل بی‌سفارش، خروجی `[]` است (معتبر، نه خطا).

## 8. محدودیت‌ها و هشدارها (Limitations)
- projection در لحظه یعنی JOINهای سنگین هر بار اجرا می‌شوند؛ برای گزارش بزرگ، Read Model ازپیش‌ساخته با Trigger/Event بسازید.
- handler نباید `$_POST`/`$_GET` مستقیم بخواند؛ داده از Query Object می‌آید تا تست‌پذیری حفظ شود.
- LIMIT بدون pagination صریح (سند C-21) ریسک پاسخ عظیم دارد — اینجا سقف ۲۰ گذاشتیم.
- `LIKE '%...%'` با ورودی کاربر حتی با Prepared هم می‌تواند جدول را بکشد؛ مسدودسازی الگو لازم است.
- خروجی آرایه‌ای است و type-safety زمان اجرا ندارد؛ قرارداد فیلدها در handler ثابت نگه داشته شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x (readonly، JSON_THROW_ON_ERROR)
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement همه‌جا؛ خروجی با json_encode استاندارد)
- [ ] اختصاصی: هیچ handler خواندنی، write یا تراکنش باز نمی‌کند
- [ ] اختصاصی: سقف ردیف (LIMIT) در هر query صریح است

## 10. منابع و ارجاعات (References)
- پیاده‌سازی مرجع: `scaffolds/query-bus.php` — `Pure\Bus\QueryBus`
- php.net: https://www.php.net/manual/en/book.pdo.php
- php.net: https://www.php.net/manual/en/pdo.prepared-statements.php
- اسناد مرتبط: A-10 (CQRS)، C-26 (CommandBus)، C-30 (Serializer)، C-21 (Pagination)، ADR-0005
