# A-08 — DDD

## 1. هدف (Purpose)
مدل‌سازی منطق کسب‌وکار درون «مدل غنی» با شش ابزار اصلی: Entity، Value Object، Aggregate، Domain Service، Repository Interface و Domain Event — به‌گونه‌ای که قواعد فروشگاه کوچک (Order/Stock) مستقیماً در کد دیده شوند. خروجی نمونه: Aggregate سفارش با invariant «سقف اعتبار خرید مشتری» و انتشار رویداد OrderPlaced، همه در PHP خالص 8.x و بدون فریم‌ورک.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ (خاصیت readonly، عبارت match، سازنده‌ی promoted، Destructuring آرایه).
- `scaffolds/event-dispatcher.php` — قرارداد `Pure\Core\DomainEvent` و کلاس `Pure\Core\EventDispatcher`.
- `scaffolds/repository.php` — الگوی ذخیره (`EntityRepository` + `EntityHydrator`)؛ و `scaffolds/container.php` برای اتصال Interface به پیاده‌سازی در Composition Root.

## 3. مفهوم (Concept)
- **Entity:** شیء دارای هویت (شناسه)؛ دو سفارش با شناسه‌ی متفاوت حتی با محتوای یکسان برابر نیستند.
- **Value Object:** بدون هویت و تغییرناپذیر؛ «مبلغ ۵۰۰ تومان» با اعتبارسنجی در سازنده و مقایسه با مقدار.
- **Aggregate:** خوشه‌ی Entity/VO با یک ریشه و «مرز سازگاری»؛ invariantها فقط داخل این مرز تضمین می‌شوند.
- **Domain Service:** منطقی که به یک Aggregate خاص تعلق ندارد؛ مثلاً محاسبه‌ی اعتبار باقیمانده‌ی مشتری.
- **Repository Interface:** قرارداد ذخیره/بازیابی Aggregate به زبان دامنه؛ پیاده‌سازی PDO بیرون از دامنه است.
- **Domain Event:** واقعیت رخ‌داده (OrderPlaced) که ماژول‌های دیگر (انبار، اعلان) به آن واکنش می‌دهند.
- **Ubiquitous Language و Bounded Context:** واژگان مشترک کد و کسب‌وکار (متدها `place` و `reserve` می‌شوند نه `doIt`)؛ و مرز معنایی مدل که هر Context پوشه و namespace مستقل خودش را دارد.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| Anemic Model | سادگی اولیه؛ نزدیک به جدول DB | قواعد پخش می‌شوند؛ invariant دورزدنی است | فرم‌ها و گزارش‌های ساده |
| Rich Model (DDD) | invariantها در Aggregate قفل می‌شوند | کد بیشتر؛ نیاز به آموزش الگوها | منطق پولی: سقف اعتبار، انبار |
| Transaction Script | سریع برای چند فرمان اول | با رشد، تکرار و خطا زیاد می‌شود | اسکریپت‌های گزارش‌گیری |
| DDD + Domain Event | واکنش‌ها جدا می‌شوند (انبار/ایمیل) | نیاز به Dispatcher و مدیریت ترتیب | وقتی چند ماژول باید واکنش دهند |

مقایسه‌ی صریح با جایگزین نزدیک: نزدیک‌ترین گزینه به Rich Model، «Anemic + Service Layer» است؛ تفاوت کلیدی «محل زندگی قواعد» است. در Anemic سرویس setterها را صدا می‌زند و هیچ‌چیز جلوی مبلغ منفی یا عبور از سقف اعتبار را نمی‌گیرد؛ در Rich Model خودِ متد `place()` پیش از صدور رویداد invariant را بررسی می‌کند و در صورت نقض Exception می‌دهد — مسیر دورزدن وجود ندارد.

## 5. طراحی (Design)
```
src/                                  ← Bounded Context ها در پوشه‌های PHP خالص
├── Ordering/                         ← Context سفارش
│   ├── Order.php                     ← Aggregate Root
│   ├── Money.php                     ← Value Object
│   ├── OrderRepository.php           ← Repository Interface (فقط قرارداد)
│   └── OrderPlaced.php               ← Domain Event
├── Billing/                          ← Domain Service مشترک اعتبار
│   └── CreditPolicy.php
└── Infrastructure/Persistence/       ← پیاده‌سازی‌ها بیرون از دامنه
    └── PdoOrderRepository.php
```
تصمیمات کلیدی:
1. سازنده‌ی Order خصوصی است؛ تنها مسیر ساختن، متد ایستای `place()` است.
2. رویداد فقط پس از عبور invariantها داخل Aggregate ثبت می‌شود (recordEvent).
3. Repository فقط Interface در Context دیده می‌شود و پیاده‌سازی PDO بیرون آن است؛ Money همه‌ی محاسبات مبلغ را کپسوله می‌کند.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace App\Ordering;

// ⛔ نمونه‌ی Anemic برای مقایسه: داده‌ی خام + قاعده‌ی بیرونی؛ هیچ محافظی نیست
final class AnemicOrder
{
    public function __construct(public array $items = [], public int $total = 0) {}
}
final class AnemicCalculator
{
    public function total(AnemicOrder $o): int
    {
        $sum = 0;
        foreach ($o->items as $i) { $sum += $i['qty'] * $i['unit']; }
        return $o->total = $sum;   // دورزدنی: عدد منفی هم می‌پذیرد
    }
}
// ─── Value Object پول: تغییرناپذیر با اعتبارسنجی در سازنده ───
final class Money
{
    public function __construct(public readonly int $amount)
    {
        if ($amount < 0) { throw new \InvalidArgumentException('مبلغ منفی مجاز نیست'); }
    }
    public function add(self $other): self { return new self($this->amount + $other->amount); }
    public function isGreaterThan(self $other): bool { return $this->amount > $other->amount; }
}
// ─── Domain Event: قرارداد سازگار با scaffolds/event-dispatcher.php ───
final class OrderPlaced implements \Pure\Core\DomainEvent
{
    public function __construct(public readonly string $orderId, public readonly int $total, public readonly array $items) {}
    public function name(): string { return 'OrderPlaced'; }
}

// ─── Aggregate Root: نگهبان invariant «سقف اعتبار» ───
final class Order
{
    /** @var list<OrderPlaced> رویدادهای ثبت‌شده در این تراکنش */
    private array $recorded = [];
    private function __construct(public readonly string $id) {}

    /** تنها مسیر مجاز ساختن سفارش: اعتبارسنجی اقلام، جمع، invariant و صدور رویداد */
    public static function place(string $id, array $items, int $creditLimit, int $customerDebt): self
    {
        if ($items === []) { throw new \DomainException('سفارش خالی مجاز نیست'); }
        $order = new self($id);
        $total = new Money(0);
        foreach ($items as ['sku' => $sku, 'qty' => $qty, 'unit' => $unit]) {
            if ($qty <= 0) { throw new \DomainException('تعداد نامعتبر برای کالای ' . $sku); }
            $total = $total->add(new Money($qty * $unit));
        }
        // invariant: جمع سفارش نباید از اعتبار باقیمانده‌ی مشتری عبور کند
        if ($total->isGreaterThan(new Money($creditLimit - $customerDebt))) {
            throw new \DomainException('سقف اعتبار مشتری نقض شد؛ سفارش رد شد');
        }
        $order->recorded[] = new OrderPlaced($id, $total->amount, $items);
        return $order;
    }
    /** تحویل رویدادها به Dispatcher پس از ذخیره‌ی Aggregate */
    public function pullRecordedEvents(): array
    {
        $events = $this->recorded;
        $this->recorded = [];
        return $events;
    }
}
// ─── Repository Interface: قرارداد به زبان دامنه، درون Context ───
interface OrderRepository
{
    public function add(Order $order): void;
}

namespace App\Billing;

// ─── Domain Service: منطقی بین دو Context (مشتری و سفارش) ───
final class CreditPolicy
{
    public function __construct(private \PDO $pdo) {}
    /** اعتبار باقیمانده از جدول customers — فقط Prepared Statement */
    public function remainingCredit(string $customerId): int
    {
        $stmt = $this->pdo->prepare('SELECT credit_limit, debt FROM customers WHERE id = ?');
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) { throw new \RuntimeException('مشتری یافت نشد: ' . $customerId); }
        return (int) $row['credit_limit'] - (int) $row['debt'];
    }
}

namespace App\Infrastructure\Persistence;

use App\Ordering\Order;
use App\Ordering\OrderRepository;

// ─── پیاده‌سازی Repository بیرون از Context: فقط PDO و Prepared Statement ───
final class PdoOrderRepository implements OrderRepository
{
    public function __construct(private \PDO $pdo) {}
    public function add(Order $order): void
    {
        foreach ($order->pullRecordedEvents() as $e) {
            $stmt = $this->pdo->prepare('INSERT INTO orders (id, total) VALUES (?, ?)');
            $stmt->execute([$e->orderId, $e->total]);
        }
    }
}
```
Use Case کامل: مشتری با اعتبار ۵۰۰ هزار تومان و بدهی ۱۰۰ هزار، سفارش ۳۰۰ هزار تومانی پسته ثبت می‌کند → `place` عبور می‌کند و OrderPlaced ثبت می‌شود؛ سفارش ۶۰۰ هزار → DomainException و بدون هیچ رویدادی.

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "scaffolds/autoloader.php";
$pdo = Pure\Db\PDOFactory::mariadbViaSocket(["socket" => "run/mariadb/mariadb.sock", "database" => "app"]);
$policy = new App\Billing\CreditPolicy($pdo);
$order = App\Ordering\Order::place(
    "ORD-9",
    [["sku" => "pistachio-500g", "qty" => 2, "unit" => 150000]],
    500000,                       // سقف اعتبار مشتری
    $policy->remainingCredit("C-1")
);
foreach ($order->pullRecordedEvents() as $e) {
    echo $e->name() . " / جمع=" . $e->total . PHP_EOL;
}
'
# خروجی انتظاری:
# OrderPlaced / جمع=300000
# (سفارش 600000 → Uncaught DomainException: سقف اعتبار مشتری نقض شد)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- pdo_sqlite در بیلد استاتیک sandbox غایب است → SQLite3 یا MariaDB کاربر-فضا روی پورت 13306.
- php -S تک‌نخی است؛ Dispatcher را همگام صدا بزنید، صف پس‌زمینه‌ای ندارید.
- پردازش‌ها در هر نشست دوباره استارت می‌شوند؛ وضعیت فقط در DB می‌ماند نه حافظه.
- اجرای همه‌چیز فقط با bin/php؛ eval/exec/system/passthru/proc_open/popen ممنوع.
- Aggregate را کوچک نگه دارید؛ مرز بزرگ یعنی تراکنش‌های بلند و قفل‌های سنگین.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (فقط Prepared Statement و بدون توابع اجرای فرمان)
- [ ] هیچ setter عمومی روی Aggregate وجود ندارد (حفظ invariantها)

## 10. منابع و ارجاعات (References)
- php.net/manual/en/language.oop5.properties.php — خواص readonly در Value Object و Aggregate
- php.net/manual/en/class.domainexception.php — استثنای مخصوص نقض قواعد دامنه
- php.net/manual/en/pdo.prepared-statements.php — Prepared Statement در Domain Service
