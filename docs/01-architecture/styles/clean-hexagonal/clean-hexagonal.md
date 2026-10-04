# A-04 — معماری Clean / Hexagonal (Ports & Adapters)

## 1. هدف (Purpose)
این سند معماری Clean / Hexagonal (Ports & Adapters) را برای «سیستم سفارش‌های یک فروشگاه کوچک» مستند می‌کند: هسته‌ی دامنه در مرکز، قابلیت‌های بیرونی به‌صورت Port (اینترفیس در دامنه) و Adapter (پیاده‌سازی در Infrastructure). هدف دوم نشان‌دادن نتیجه‌ی اصلی این سبک — تست‌پذیری با Fake — و دو روش تزریق وابستگی (دستی و با Container) است.

## 2. پیش‌نیازها (Prerequisites)
- `scaffolds/container.php` — DI Container دستی با Autowiring (Pure\Core\Container)
- `scaffolds/pdo-factory.php` + `scaffolds/repository.php` + `scaffolds/test-runner.php` — اتصال PDO، الگوی Repository و اجرای تست با Fake
- `scaffolds/http-client.php` — نمونه‌ی Adapter دیگر برای سرویس‌های بیرونی HTTP
- سند «A-01 — معماری لایه‌ای» — Layered پایه‌ی مقایسه‌ی این سند است

## 3. مفهوم (Concept)
Clean Architecture (رابرت مارتین) سیستم را به دایره‌های هم‌مرکز می‌بیند: Entities در مرکز، Use Cases دور آن، Interface Adapters بعد، و Frameworks & Drivers در بیرونی‌ترین حلقه. Hexagonal (آلیستر کاکبرن) همان پیام را با واژگان دیگری می‌دهد: هسته‌ی برنامه از بیرونِ خود چیزی نمی‌شناسد؛ ارتباط فقط از طریق Portها (قراردادهای اینترفیس) برقرار می‌شود و Adapterها آن‌ها را به PDO، HTTP یا فایل وصل می‌کنند. قانون واحد وابستگی: همه‌ی فلش‌ها به مرکز.

در PHP خالص این یعنی: `OrderRepositoryInterface` در پوشه‌ی Domain تعریف می‌شود (Port) و `PdoOrderRepository` در Infrastructure آن را implements می‌کند (Adapter). Use Case فقط امضای Port را می‌شناسد؛ بنابراین با یک `FakeOrderRepository` درون‌حافظه‌ای، کل منطق فروشگاه بدون دیتابیس و بدون وب‌سرور تست می‌شود.

تفاوت مهم با A-01 در شدت است نه در جنس: Layered با DIP فقط مرز Repository را قراردادی می‌کند؛ Clean/Hexagonal همه‌ی دهانه‌های بیرونی (ذخیره‌سازی، ارسال ایمیل، HTTP، ساعت و…) را Port می‌کند. نتیجه: جانشینی آسان هر درایور (MariaDB، SQLite3، Mailer جعلی)، بهای آن: Boilerplate اینترفیس‌های بیشتر.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| Clean / Hexagonal (این سند) | هسته‌ی کاملاً مستقل؛ هر درایور جانشین‌پذیر؛ تست با Fake | اینترفیس و Adapter به‌ازای هر دهانه‌ی بیرونی | چند کانال ورودی یا چند درایور ذخیره‌سازی |
| Layered با DIP (A-01) | ساده‌تر؛ فقط مرز Repository قراردادی | دهانه‌های دیگر ممکن است به Infrastructure نشت کنند | فروشگاه کوچک با یک دیتابیس |
| Vertical Slice (A-05) یا آداپترهای بدون قرارداد | سرعت تحویل Feature یا کد کمتر | هسته‌ی مشترک دیر شکل می‌گیرد یا تست به زیرساخت گره می‌خورد | تیم کوچک با Featureهای مستقل یا اسکریپت‌های یک‌باره |

مقایسه‌ی صریح با نزدیک‌ترین جایگزین — Layered:

| معیار | Layered با DIP | Clean / Hexagonal |
|---|---|---|
| جهت وابستگی | به داخل، ولی فقط مرز Repository صریح است | همه‌ی وابستگی‌های بیرونی از Port می‌گذرند |
| تغییر درایور / تست | تعویض Repository کافی است؛ تست با Fake برای Repository | تعویض هر سرویس بیرونی بدون لمس هسته؛ تست با Fake برای تمام Portها |
| هزینه فایل | ۱ اینترفیس به‌ازای هر Repository | ۱ اینترفیس به‌ازای هر دهانه + آداپترها |

## 5. طراحی (Design)
```
        ┌─ Infrastructure (PDO · HTTP · File · Mailer) ────────┐
        │   ┌─ Application (Use Cases) ────────────────────┐   │
        │   │   ┌─ Domain (Entities · Ports) ──────────┐   │   │
        │   │   │  Order   ·  OrderRepositoryInterface │   │   │
        │   │   └──────────────▲───────────────────────┘   │   │
        │   └──────────────────┼── implements Port ────────┘   │
        └──────────────────────┴───────────────────────────────┘
  قانون: فلش فقط به مرکز؛ دامنه هیچ نامی از PDO/HTTP/فایل نمی‌داند.
```
```
src/Domain/Order/Order.php · OrderRepositoryInterface.php — موجودیت و Port در مرکز
src/Infrastructure/Persistence/PdoOrderRepository.php — Adapter واقعی
src/Infrastructure/Testing/FakeOrderRepository.php — Adapter جعلی برای تست
src/Application/Order/PlaceOrderUseCase.php · tests/Application/PlaceOrderUseCaseTest.php
```
تصمیمات کلیدی:
- Port در دامنه تعریف می‌شود، نه در Infrastructure؛ این همان معنای معکوس‌شدن وابستگی است.
- تزریق با Constructor انجام می‌شود؛ هیچ کلید static و Service Locator در هسته نیست.
- Fake فقط برای تست است و در Production بارگذاری نمی‌شود (جدایی مسیر tests از src).
- Container فقط در Composition Root دیده می‌شود؛ Use Caseها آن را نمی‌شناسند.

## 6. پیاده‌سازی (Implementation)
```php
<?php
// src/Domain/Order/{Order.php · OrderRepositoryInterface.php} — موجودیت و Port در مرکز
declare(strict_types=1);
namespace Domain\Order;
final class Order
{
    public function __construct(
        public readonly string $id,
        public readonly string $customer,
        public readonly int $qty,
        public readonly int $unitPriceToman,
    ) {}
    public function totalToman(): int { return $this->qty * $this->unitPriceToman; }
}
interface OrderRepositoryInterface   // Port: تنها قراردادی که هسته می‌شناسد
{
    public function nextId(): string;
    public function save(Order $order): void;
    public function findById(string $id): ?Order;
}
```
```php
<?php
// src/Infrastructure/Persistence/PdoOrderRepository.php — Adapter واقعی (PDO)
declare(strict_types=1);
namespace Infrastructure\Persistence;
use Domain\Order\Order;
use Domain\Order\OrderRepositoryInterface;
use PDO;
final class PdoOrderRepository implements OrderRepositoryInterface
{
    public function __construct(private readonly PDO $pdo) {}
    public function nextId(): string { return 'ORD-' . bin2hex(random_bytes(8)); }
    public function save(Order $o): void
    {   // Prepared Statement — ضد SQL Injection
        $this->pdo->prepare('INSERT INTO orders (id, customer, qty, unit_price_toman, total_toman) VALUES (:id,:c,:q,:p,:t)')
            ->execute([':id' => $o->id, ':c' => $o->customer, ':q' => $o->qty, ':p' => $o->unitPriceToman, ':t' => $o->totalToman()]);
    }
    public function findById(string $id): ?Order
    {
        $st = $this->pdo->prepare('SELECT * FROM orders WHERE id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        return $r === null ? null : new Order($r['id'], $r['customer'], (int) $r['qty'], (int) $r['unit_price_toman']);
    }
}
```
```php
<?php
// src/Infrastructure/Testing/FakeOrderRepository.php — Adapter جعلی برای تست بدون دیتابیس
declare(strict_types=1);
namespace Infrastructure\Testing;
use Domain\Order\Order;
use Domain\Order\OrderRepositoryInterface;
final class FakeOrderRepository implements OrderRepositoryInterface
{
    /** @var array<string, Order> */
    public array $saved = [];
    public function nextId(): string { return 'ORD-TEST-' . (count($this->saved) + 1); }
    public function save(Order $o): void { $this->saved[$o->id] = $o; }
    public function findById(string $id): ?Order { return $this->saved[$id] ?? null; }
}
```
```php
<?php
// src/Application/Order/PlaceOrderUseCase.php — Use Case فقط به Port وابسته است
declare(strict_types=1);
namespace Application\Order;
use Domain\Order\Order;
use Domain\Order\OrderRepositoryInterface;
final class PlaceOrderUseCase
{
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly int $maxQty = 100, // تنظیم از بیرون؛ نه هاردکد در دامنه
    ) {}
    public function execute(string $customer, int $qty, int $unitPriceToman): Order
    {
        if (trim($customer) === '' || $qty < 1 || $qty > $this->maxQty) {
            throw new \InvalidArgumentException('ورودی سفارش نامعتبر است');
        }
        $o = new Order($this->orders->nextId(), trim($customer), $qty, $unitPriceToman);
        $this->orders->save($o);
        return $o;
    }
}
```
```php
<?php
// روش ۱ — تزریق دستی Constructor بدون Container (Composition Root)
$pdo = Pure\Db\PDOFactory::fromConfig(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306,
    'database' => 'shop', 'username' => 'shop', 'password' => 'shop']);
$useCase = new Application\Order\PlaceOrderUseCase(new Infrastructure\Persistence\PdoOrderRepository($pdo));
// روش ۲ — با Container مخزن (scaffolds/container.php — Pure\Core\Container)
$c = new Pure\Core\Container();
$c->instance(PDO::class, $pdo);
$c->singleton(Domain\Order\OrderRepositoryInterface::class,
    fn (Pure\Core\Container $c) => new Infrastructure\Persistence\PdoOrderRepository($c->get(PDO::class)));
$useCase = $c->get(Application\Order\PlaceOrderUseCase::class); // Autowiring سازنده
```
```php
<?php
// tests/Application/PlaceOrderUseCaseTest.php — تست با Fake: بدون PDO و بدون وب‌سرور
declare(strict_types=1);
use Application\Order\PlaceOrderUseCase;
use Infrastructure\Testing\FakeOrderRepository;
use Pure\Testing\TestCase;
final class PlaceOrderUseCaseTest extends TestCase
{
    public function test_order_is_saved_with_correct_total(): void
    {
        $fake = new FakeOrderRepository();
        $o = (new PlaceOrderUseCase($fake))->execute('سارا', 2, 1_500_000);
        $this->assertSame(3_000_000, $o->totalToman());
        $this->assertCount(1, $fake->saved);
    }
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php scaffolds/test-runner.php tests/Application --filter=PlaceOrder   # تست با Fake
bin/php examples/a04-checkout.php                                          # اجرای واقعی با PDO
```
خروجی انتظاری:
```
== PlaceOrderUseCaseTest
  PASS test_order_is_saved_with_correct_total
سفارش ORD-5a1c… با جمع 3000000 تومان در MariaDB ثبت شد
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Boilerplate واقعی است: هر دهانه‌ی بیرونی اینترفیس + حداقل دو پیاده‌سازی می‌خواهد؛ برای اسکریپت‌های کوچک زائد است.
- اینترفیس «چاق» (ده‌ها متد) Port را بی‌معنا می‌کند؛ هر Port باید حداقل‌گرا بماند (Interface Segregation).
- Container اگر همه‌جا تزریق شود به Service Locator جهانی تبدیل می‌شود؛ فقط در Composition Root بماند. بین Requestها حافظه‌ی مشترک نیست و Container در هر درخواست از نو ساخته می‌شود — Wiring سنگین ممنوع.
- تست با Fake، رفتار واقعی SQL (قیدها، تراکنش، لاک) را پوشش نمی‌دهد؛ یک لایه‌ی تست یکپارچگی با MariaDB (پورت 13306) هم لازم است. `pdo_sqlite` در بیلد استاتیک غایب است؛ درایور SQLite باید از اکستنشن SQLite3 به‌صورت Adapter جدا بیاید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط PHP خالص و scaffoldهای محلی)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، اعتبارسنجی ورودی، جدایی مسیر Fake از Production)
- [ ] هیچ use از Infrastructure در Domain و Application نیست
- [ ] هر Port حداقل یک Fake برای تست دارد

## 10. منابع و ارجاعات (References)
- اینترفیس‌ها در PHP: https://www.php.net/manual/en/language.oop5.interfaces.php
- ReflectionClass — پایه‌ی Autowiring: https://www.php.net/manual/en/class.reflectionclass.php
- PDO و Prepared Statementها: https://www.php.net/manual/en/book.pdo.php
- PSR-11 — قرارداد Container (مرجع مفهومی): https://www.php-fig.org/psr/psr-11/
- PSR-4 — قرارداد بارگذاری خودکار (مرجع مفهومی): https://www.php-fig.org/psr/psr-4/
