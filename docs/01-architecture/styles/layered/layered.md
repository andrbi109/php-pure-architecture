# A-01 — معماری لایه‌ای (Layered Architecture)

## 1. هدف (Purpose)
این سند معماری لایه‌ای (Layered Architecture) را به‌عنوان نقطه‌ی مرجعِ سری «سبک‌های معماری» برای «سیستم سفارش‌های یک فروشگاه کوچک» مستند می‌کند. هدف اصلی، جداسازی منطق کسب‌وکار (Domain) از جزئیات فنی مانند PDO و HTTP است، با قانون وابستگی یک‌طرفه به داخل. هم‌چنین روشی عملی برای اجرای این قانون در PHP خالص — بدون ابزار Static Analysis آماده — با یک تست معماری خودنویس ارائه می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- `scaffolds/autoloader.php` — بارگذاری دستی کلاس‌ها (Pure\Autoload\Autoloader)
- `scaffolds/pdo-factory.php` + `scaffolds/transaction-manager.php` — اتصال PDO و تراکنش
- `scaffolds/validator.php` — اعتبارسنجی مرزی ورودی (Pure\Validation\Validator)
- `scaffolds/repository.php` + `scaffolds/test-runner.php` — الگوی Repository و اجرای تست معماری
- سند «A-04 — معماری Clean / Hexagonal» برای مقایسه‌ی صریح سبک‌ها

## 3. مفهوم (Concept)
معماری لایه‌ای سیستم را به لایه‌های افقی تقسیم می‌کند و اجازه می‌دهد هر لایه فقط به «درونی‌تر» ارجاع داشته باشد. نقش‌ها در فروشگاه ما: **Presentation** (Router/Controller/View — ترجمه‌ی HTTP)، **Application** (سناریوهای استفاده/Use Case مانند «ثبت سفارش» و «صدور فاکتور»)، **Domain** (منطق خالص سفارش/موجودی/فاکتور: جمع مبلغ، گذار وضعیت، سقف تعداد)، **Infrastructure** (پیاده‌سازی‌های فنی: PdoOrderRepository، Mailer، فایل‌بندی).

قانون کلیدی وابستگی یک‌طرفه به داخل است و نکته‌ی ظریف آنکه Infrastructure هم «به داخل» وابسته است: اینترفیس Repository در Domain تعریف می‌شود و پیاده‌سازی PDO در Infrastructure قرار می‌گیرد (Dependency Inversion)؛ پس Domain هیچ اطلاعی از PDO ندارد. مزایای عملی: منطق کسب‌وکار بدون وب‌سرور و دیتابیس تست می‌شود، تعویض ذخیره‌ساز فقط لایه‌ی بیرونی را تغییر می‌دهد، و قواعد فروشگاه یک‌جا و قابل ممیزی می‌مانند. خطر شناخته‌شده‌ی این سبک، لایه‌ی بی‌اثر (Pass-through) است؛ جایی که Use Case فقط متدها را فوروارد می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| Layered با DIP (این سند) | دامنه‌ی خالص و تست‌پذیر؛ نقشه‌ی ذهنی ساده | یک اینترفیس + یک آداپتر به‌ازای هر Repository | پیش‌فرض معقول برای فروشگاه کوچک |
| Layered کلاسیک (دامنه مستقیم از PDO استفاده کند) | کد کمتر، شروع سریع‌تر | دامنه به DB گره می‌خورد؛ تست نیاز به دیتابیس دارد | اسکریپت‌های یک‌باره با عمر کوتاه |
| Clean / Hexagonal (A-04) یا Vertical Slice (A-05) | مرزهای صریح‌تر یا تغییرات Feature-محور | Boilerplate بیشتر یا قانون مشترک ضعیف‌تر | وقتی چند درایور دارید یا سناریوها مستقل‌اند |

مقایسه‌ی صریح با نزدیک‌ترین جایگزین — Clean Architecture:

| معیار | Layered | Clean Architecture |
|---|---|---|
| سخت‌گیری وابستگی | قاعده‌ی ساده‌ی «فقط به داخل»؛ در عمل لایه‌ی n معمولاً به همه‌ی درونی‌ها دسترسی دارد | صریح‌تر: هر وابستگی بیرونی باید از Port بگذرد؛ دایره‌ی مرکزی چیزی از بیرون نمی‌شناسد |
| جهت‌گیری Use Case | لایه‌ی Application اختیاری است؛ جریان Controller→Repository رایج و قابل‌قبول است | Use Case هسته‌ی طراحی است و API برنامه حول آن تعریف می‌شود |
| هزینه | کم: چهار پوشه + یک اینترفیس به‌ازای هر Repository | متوسط تا بالا: Portها، DTOها و آداپترهای مضاعف |

## 5. طراحی (Design)
```
┌────────────────────────────────────────────────────────────┐
│ Presentation → Application → Domain (خالص)                 │
│ Infrastructure ── implements ──► OrderRepositoryInterface  │
└────────────────────────────────────────────────────────────┘
```
```
src/
├── Application/Order/CreateOrderUseCase.php
├── Domain/Order/Order.php  +  Domain/Order/OrderRepositoryInterface.php (Port)
└── Infrastructure/Persistence/PdoOrderRepository.php (Adapter)
tests/Architecture/DomainPurityTest.php · examples/a01-create-order.php
```
تصمیمات کلیدی:
- قانون وابستگی با یک تست خودنویس (token_get_all) اجرا می‌شود، نه ابزار بیرونی.
- فقط مرز Domain↔Infrastructure با اینترفیس قرارداد می‌شود؛ مرزهای دیگر با تایپ‌ها.
- اعتبارسنجی خام ورودی در مرز Application؛ قواعد کسب‌وکار فقط در Domain.
- Composition Root تنها جایی است که لایه‌ها را به هم می‌دوزد؛ تراکنش‌ها در Application.

## 6. پیاده‌سازی (Implementation)
```php
<?php
// src/Domain/Order/Order.php — موجودیت سفارش؛ خالص از HTTP و PDO
declare(strict_types=1);
namespace Domain\Order;
final class Order
{
    public function __construct(
        public readonly string $id,
        public readonly string $customer,
        public readonly int $qty,
        public readonly int $unitPriceToman,
        public readonly string $status = 'pending',
    ) {}
    /** قاعده‌ی کسب‌وکار: جمع فاکتور (Invoice) */
    public function totalToman(): int { return $this->qty * $this->unitPriceToman; }
}
```
```php
<?php
// src/Domain/Order/OrderRepositoryInterface.php — قرارداد ذخیره‌سازی؛ PDO در دامنه ممنوع
declare(strict_types=1);
namespace Domain\Order;
interface OrderRepositoryInterface
{
    public function nextId(): string;
    public function save(Order $order): void;
    public function findById(string $id): ?Order;
}
```
```php
<?php
// src/Application/Order/CreateOrderUseCase.php — سناریوی ثبت سفارش (Use Case)
declare(strict_types=1);
namespace Application\Order;
use Domain\Order\Order;
use Domain\Order\OrderRepositoryInterface;
use Pure\Validation\Validator; // scaffold — اعتبارسنجی مرزی
final class CreateOrderUseCase
{
    public function __construct(private readonly OrderRepositoryInterface $orders) {}
    public function execute(string $customer, mixed $qty, mixed $unitPriceToman): Order
    {
        $v = (new Validator())->rules(['customer' => 'required', 'qty' => 'required|int|min:1', 'price' => 'required|int|min:1000']);
        if (!$v->validate(['customer' => $customer, 'qty' => $qty, 'price' => $unitPriceToman]) || mb_strlen(trim($customer)) > 120) {
            throw new \InvalidArgumentException(implode('؛ ', $v->firstErrors() ?: ['نام مشتری طولانی است']));
        }
        $o = new Order($this->orders->nextId(), trim($customer), (int) $qty, (int) $unitPriceToman);
        $this->orders->save($o);
        return $o;
    }
}
```
```php
<?php
// src/Infrastructure/Persistence/PdoOrderRepository.php — تنها جایی که PDO مجاز است
declare(strict_types=1);
namespace Infrastructure\Persistence;
use Domain\Order\Order;
use Domain\Order\OrderRepositoryInterface;
use PDO;
final class PdoOrderRepository implements OrderRepositoryInterface
{
    public function __construct(private readonly PDO $pdo) {}
    public function nextId(): string { return 'ORD-' . bin2hex(random_bytes(8)); } // شناسه‌ی غیرترتیبی
    public function save(Order $o): void
    {   // Prepared Statement — خط پایه‌ی امنیتی در برابر SQL Injection
        $this->pdo->prepare('INSERT INTO orders (id, customer, qty, unit_price_toman, total_toman, status) VALUES (:id, :c, :q, :p, :t, :s)')
            ->execute([':id' => $o->id, ':c' => $o->customer, ':q' => $o->qty, ':p' => $o->unitPriceToman, ':t' => $o->totalToman(), ':s' => $o->status]);
    }
    public function findById(string $id): ?Order
    {
        $st = $this->pdo->prepare('SELECT * FROM orders WHERE id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        return $r === null ? null : new Order($r['id'], $r['customer'], (int) $r['qty'], (int) $r['unit_price_toman'], $r['status']);
    }
}
```
```php
<?php
// tests/Architecture/DomainPurityTest.php — اجرای قانون وابستگی بدون ابزار Static Analysis آماده
// روش: توکن‌سازی فایل‌های src/Domain با token_get_all و یافتن T_STRING با نام نمادهای ممنوع
declare(strict_types=1);
use Pure\Testing\TestCase;
final class DomainPurityTest extends TestCase
{
    private const FORBIDDEN = ['pdo', 'header', 'session_start', 'setcookie', 'curl_init', 'file_get_contents'];
    public function test_domain_is_free_of_infrastructure_symbols(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src/Domain'));
        $bad = [];
        foreach ($it as $f) {
            if (!$f->isFile() || $f->getExtension() !== 'php') { continue; }
            foreach (token_get_all((string) file_get_contents($f->getPathname())) as $t) {
                if (is_array($t) && $t[0] === T_STRING && in_array(strtolower($t[1]), self::FORBIDDEN, true)) {
                    $bad[] = $f->getBasename() . ' → ' . $t[1] . ' (خط ' . $t[2] . ')';
                }
            }
        }
        $this->assertSame([], $bad, 'نقض قانون وابستگی: ' . implode(', ', $bad));
    }
}
```
```php
<?php
// examples/a01-create-order.php — Composition Root: تنها جای اتصال لایه‌ها
declare(strict_types=1);
use Application\Order\CreateOrderUseCase;
use Infrastructure\Persistence\PdoOrderRepository;
use Pure\Db\PDOFactory;
require __DIR__ . '/../scaffolds/autoloader.php';
$root = dirname(__DIR__);
Pure\Autoload\Autoloader::register([
    'Domain\\' => $root . '/src/Domain', 'Application\\' => $root . '/src/Application',
    'Infrastructure\\' => $root . '/src/Infrastructure',
], [ // classmap برای scaffoldهای تخت (بدون ساختار پوشه‌ای)
    'Pure\\Validation\\Validator' => $root . '/scaffolds/validator.php',
    'Pure\\Db\\PDOFactory'        => $root . '/scaffolds/pdo-factory.php',
]);
$pdo = PDOFactory::fromConfig(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306, 'database' => 'shop', 'username' => 'shop', 'password' => 'shop']);
$o = (new CreateOrderUseCase(new PdoOrderRepository($pdo)))->execute('سارا احمدی', 2, 1_500_000);
printf('سفارش %s | مشتری: %s | جمع: %d تومان | وضعیت: %s%s', $o->id, $o->customer, $o->totalToman(), $o->status, PHP_EOL);
```

## 7. مثال استفاده (Usage)
```bash
bin/php scaffolds/test-runner.php tests/Architecture   # تست معماری باید سبز بماند
bin/php examples/a01-create-order.php                  # سناریوی ثبت سفارش بدون HTTP
```
خروجی انتظاری:
```
  PASS test_domain_is_free_of_infrastructure_symbols
سفارش ORD-9f2c… | مشتری: سارا احمدی | جمع: 3000000 تومان | وضعیت: pending
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- تست معماری لفظی (Lexical) است نه معنایی: `new $class` با نام رشته‌ای یا `class_alias` می‌تواند از فیلتر عبور کند و T_STRING ممکن است همنام‌های بی‌خطر را بگیرد؛ نتیجه‌ی تست مکمل Code Review است، نه جانشین آن.
- تست فقط پوشه‌ی Domain را قفل می‌کند؛ برای Application باید مسیرها و نمادها را گسترش دهید.
- `php -S` تک‌نخی است و فقط برای توسعه؛ بین Requestها حافظه‌ی مشترک نیست و پردازش‌ها در هر نشست دوباره استارت می‌شوند — Composition Root هر بار از نو اجرا می‌شود.
- `pdo_sqlite` در بیلد استاتیک غایب است؛ برای دیتابیس واقعی از MariaDB کاربر-فضا روی پورت 13306 یا اکستنشن SQLite3 استفاده کنید.
- ریسک لایه‌ی Pass-through: اگر Use Case فقط متدها را فوروارد کند ارزش معماری از بین می‌رود؛ برای فروشگاه کوچک چهار لایه سنگین است — با A-04 و A-05 مقایسه کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط PHP خالص و scaffoldهای محلی)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، اعتبارسنجی ورودی، هیچ SQL دست‌سازِ متغیر)
- [ ] تست معماری Domain با token_get_all سبز است
- [ ] Composition Root تنها جایی است که لایه‌ها را می‌شناساند

## 10. منابع و ارجاعات (References)
- token_get_all — پایه‌ی تست معماری: https://www.php.net/manual/en/function.token-get-all.php
- PDO و Prepared Statementها: https://www.php.net/manual/en/book.pdo.php
- PSR-4 — قرارداد بارگذاری خودکار (مرجع مفهومی): https://www.php-fig.org/psr/psr-4/
- PSR-11 — قرارداد Container (مرجع مفهومی): https://www.php-fig.org/psr/psr-11/
