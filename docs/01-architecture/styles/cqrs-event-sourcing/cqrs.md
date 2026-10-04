# A-06 — معماری CQRS

## 1. هدف (Purpose)
این سند الگوی CQRS (Command Query Responsibility Segregation) را برای «سیستم سفارش‌های یک فروشگاه کوچک» مستند می‌کند: جداسازی مسیر نوشتن (Command) از مسیر خواندن (Query) با مدل خواندن جداگانه (Read Model). هدف دوم، جدول تصمیم صریح «چه زمانی CQRS ارزش هزینه دارد» است تا این الگو فقط جایی به‌کار رود که واقعاً سود می‌دهد. این سند CQRS بدون Event Sourcing را پوشش می‌دهد؛ Event Store مبحثی جداگانه است (scaffolds/event-store.php).

## 2. پیش‌نیازها (Prerequisites)
- `scaffolds/command-bus.php` — باس فرمان کامل با middleware (Pure\Bus\CommandBus)
- `scaffolds/query-bus.php` — باس پرس‌وجو برای پروژه‌های بزرگ‌تر (Pure\Bus\QueryBus)
- `scaffolds/pdo-factory.php` + `scaffolds/transaction-manager.php` — اتصال PDO و تراکنش اتمی نوشتن+پروجکشن
- `scaffolds/migrator.php` — مدیریت مهاجرت جداول orders و orders_read (Pure\Db\Migrator)
- `scaffolds/test-runner.php` — تست Handlerها (Pure\Testing\TestCase)
- سند «A-01 — معماری لایه‌ای» برای الگوی Repository و Composition Root

## 3. مفهوم (Concept)
CQRS می‌گوید «نوشتن» و «خواندن» دو مسئله‌ی متفاوت‌اند و به‌هم قفل شده‌اند. **Command** فرمانی به زبان کسب‌وکار است («سفارش سارا را ثبت کن») که وضعیت را تغییر می‌دهد و چیزی برنمی‌گرداند مگر شناسه؛ به Handler می‌رسد که قواعد را اعمال و در جدول orders می‌نویسد. **Query** پرسشی برای خواندن است («فهرست سفارش‌های صفحه‌ی ۱») که هیچ وضعیتی را تغییر نمی‌دهد و از مدل خواندن جداگانه می‌خواند — جدولی تخت به‌نام orders_read که دقیقاً به شکل نمایش ساخته شده و نیازی به JOIN سنگین ندارد.

پروجکشن (Projection) یعنی به‌روزرسانی مدل خواندن هنگام نوشتن؛ در نسخه‌ی هم‌گامِ این سند، Handler فرمان در یک تراکنش واحد هم orders را می‌نویسد هم orders_read را — نتیجه: «خواندنِ آنچه نوشتی» بلافاصله ممکن است و پیچیدگی Eventual Consistency حذف می‌شود. در نسخه‌ی پیشرفته، رخدادهای دامنه از Event Store به مدل خواندن منتشر می‌شوند (مسیر scaffolds/event-store.php) و خواندن چند لحظه عقب می‌ماند.

نکته‌ی مهم: CQRS ≠ Event Sourcing. شما می‌توانید فقط جداسازی Command/Query را بپذیرید و مدل خواندن را ساده نگه دارید؛ هزینه‌ی واقعی، نگهداری دو مدل و کد پروجکشن است، پس تصمیم باید با جدول بخش بعدی گرفته شود، نه به‌عنوان مد روز.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| CQRS با مدل خواندن هم‌گام (این سند) | خواندن بهینه؛ مرز نوشتن/خواندن شفاف؛ بدون تأخیر خواندن | دو مدل + کد پروجکشن در یک تراکنش | فروشگاه با گزارش و لیست‌های بهینه‌خواه |
| CQRS با پروجکشن async/Event Store | نوشتن سبک؛ مقیاس خواندن بالا | Eventual Consistency؛ زیرساخت بیشتر | بار خواندن سنگین یا نیاز به تاریخ‌رخداد |
| CRUD ساده (A-02/A-05) | حداقل کد؛ یک مدل برای همه‌چیز | خواندن‌های پیچیده به JOIN سنگین می‌رسند | دامنه ساده و گزارش‌های کم‌عمق |

جدول تصمیم — چه زمانی CQRS ارزش هزینه دارد:

| وضعیت فروشگاه | توصیه |
|---|---|
| شکل خواندن ≈ شکل نوشتن و گزارش‌ها ساده | خیر — CRUD کافی است؛ CQRS هزینه بیهوده است |
| لیست‌ها/داشبوردهای تجمیعی با فیلترهای زیاد | بله — orders_read با ایندکس اختصاصی پاسخ می‌دهد |
| اختلاف شدید نرخ خواندن و نوشتن (مثلاً ۵۰:۱) | بله — مدل خواندن مستقل مقیاس و کش می‌پذیرد |
| تیم ≤ ۲ نفر و دامنه‌ی بی‌ثبات | خیر — نگهداری دو مدل جلوِ تحویل را می‌گیرد |
| نیاز آینده به Event Sourcing/بازپخش تاریخ | بله — CQRS نقطه‌ی شروع طبیعی است |

## 5. طراحی (Design)
```
 Command (نوشتن)                          Query (خواندن)
 CreateOrder ─► CommandBus ─► Handler ─► │ orders (جدول نوشتن)
                              │ در یک تراکنش: نوشتن + پروجکشن
                              ▼            │ orders_read (مدل خواندن تخت)
                                  GetOrders ─► GetOrdersHandler ─► آرایه‌ی آماده‌ی نمایش
```
```sql
CREATE TABLE orders (
  id CHAR(14) PRIMARY KEY, customer VARCHAR(120) NOT NULL,
  qty INT NOT NULL, unit_price_toman INT NOT NULL, total_toman INT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE orders_read (   -- Read Model: تخت، بدون JOIN، با ایندکس خواندن
  id CHAR(14) PRIMARY KEY, customer VARCHAR(120) NOT NULL,
  total_toman INT NOT NULL, status VARCHAR(20) NOT NULL,
  created_at DATETIME NOT NULL, KEY idx_status_created (status, created_at)
);
```
تصمیمات کلیدی:
- Command فقط وضعیت می‌نویسد و Query فقط می‌خواند؛ هیچ Handler هر دو را با هم انجام نمی‌دهد.
- نوشتن orders و پروجکشن orders_read در یک تراکنش (TransactionManager) اتمی است.
- مدل خواندن قرارداد schema خودش را دارد؛ تغییر شکل نمایش فقط orders_read را لمس می‌کند.
- باس فرمان این سند دستی و مینیمال است؛ نسخه‌ی کامل با middleware در scaffolds/command-bus.php.

## 6. پیاده‌سازی (Implementation)
```php
<?php
// src/Cqrs/CommandBus.php — باس فرمان دستی؛ نسخه‌ی کامل با middleware در scaffolds/command-bus.php
declare(strict_types=1);
namespace Cqrs;
final class CommandBus
{
    /** @var array<class-string, callable> */
    private array $handlers = [];
    public function register(string $commandClass, callable $handler): void { $this->handlers[$commandClass] = $handler; }
    /** اجرای فرمان؛ فرمان وضعیت را تغییر می‌دهد و جز شناسه چیزی برنمی‌گرداند */
    public function dispatch(object $command): mixed
    {
        $h = $this->handlers[$command::class] ?? throw new \RuntimeException('هندلری برای ' . $command::class . ' ثبت نشده');
        return $h($command);
    }
}
```
```php
<?php
// src/Cqrs/Command/{CreateOrder · CreateOrderHandler}.php — فرمان و Handler نوشتن (برای اختصار یکجا)
declare(strict_types=1);
namespace Cqrs\Command;
use PDO;
use Pure\Db\TransactionManager;
final readonly class CreateOrder
{
    public function __construct(public string $customer, public int $qty, public int $unitPriceToman) {}
}
final class CreateOrderHandler
{
    public function __construct(private readonly PDO $pdo, private readonly TransactionManager $tx) {}
    public function __invoke(CreateOrder $c): string
    {
        return $this->tx->transaction(function (PDO $db) use ($c): string {
            $id = 'ORD-' . bin2hex(random_bytes(7));
            $db->prepare('INSERT INTO orders (id, customer, qty, unit_price_toman, total_toman) VALUES (:id,:c,:q,:p,:t)')
                ->execute([':id' => $id, ':c' => trim($c->customer), ':q' => $c->qty, ':p' => $c->unitPriceToman, ':t' => $c->qty * $c->unitPriceToman]);
            // پروجکشن هم‌گام به مدل خواندن — در همان تراکنش (خواندنِ فوری پس از نوشتن)
            $db->prepare('INSERT INTO orders_read (id, customer, total_toman, status, created_at) VALUES (:id,:c,:t,"pending",NOW())')
                ->execute([':id' => $id, ':c' => trim($c->customer), ':t' => $c->qty * $c->unitPriceToman]);
            return $id;
        });
    }
}
```
```php
<?php
// src/Cqrs/Query/GetOrders.php — پرس‌وجوی خواندن: فقط از orders_read می‌خواند، هرگز نمی‌نویسد
declare(strict_types=1);
namespace Cqrs\Query;
use PDO;
final readonly class GetOrders
{
    public function __construct(public int $page = 1, public int $perPage = 20) {}
}
final class GetOrdersHandler
{
    public function __construct(private readonly PDO $pdo) {}
    /** خروجی: ردیف‌های آماده‌ی نمایش؛ منطق کسب‌وکار اینجا ممنوع است */
    public function __invoke(GetOrders $q): array
    {
        $st = $this->pdo->prepare('SELECT id, customer, total_toman, status, created_at FROM orders_read ORDER BY created_at DESC LIMIT :l OFFSET :o');
        $st->execute([':l' => $q->perPage, ':o' => ($q->page - 1) * $q->perPage]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
```
```php
<?php
// examples/a06-cqrs.php — نوشتن با Command Bus، خواندن با Query Handler از مدل جداگانه
declare(strict_types=1);
use Cqrs\CommandBus;
use Cqrs\Command\{CreateOrder, CreateOrderHandler};
use Cqrs\Query\{GetOrders, GetOrdersHandler};
use Pure\Db\PDOFactory;
require __DIR__ . '/../scaffolds/autoloader.php';
// ... ثبت نگاشت‌های Autoloader طبق سند A-01 ...
$pdo = PDOFactory::fromConfig(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306, 'database' => 'shop', 'username' => 'shop', 'password' => 'shop']);
$bus = new CommandBus();
$bus->register(CreateOrder::class, new CreateOrderHandler($pdo, new Pure\Db\TransactionManager($pdo)));
$id = $bus->dispatch(new CreateOrder('سارا احمدی', 2, 1_500_000));      // Command — نوشتن
$rows = (new GetOrdersHandler($pdo))(new GetOrders(page: 1, perPage: 20)); // Query — خواندن از orders_read
printf("فرمان ثبت شد: %s | ردیف‌های مدل خواندن: %d%s", $id, count($rows), PHP_EOL);
```

## 7. مثال استفاده (Usage)
```bash
bin/php scaffolds/migrator.php migrations          # ساخت orders و orders_read
bin/php examples/a06-cqrs.php                      # یک فرمان + یک پرس‌وجو
```
خروجی انتظاری:
```
فرمان ثبت شد: ORD-9c31f0a2… | ردیف‌های مدل خواندن: 1
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- مدل خواندن هم‌گام، «خواندنِ فوری» می‌دهد اما نوشتن را کمی سنگین‌تر می‌کند؛ پروجکشن async این هزینه را به تأخیر خواندن تبدیل می‌کند (Eventual Consistency).
- دو مدل یعنی دو مهاجرت و دو تست؛ پروجکشن فراموش‌شده یعنی داده‌ی خواندن کهنه — پوشش تست برای پروجکشن اجباری است.
- حذف/به‌روزرسانی سفارش باید هر دو جدول را تغییر دهد؛ قاعده‌ی «فرمان = یک تراکنش» را نشکنید.
- بین Requestها حافظه‌ی مشترک نیست؛ کش مدل خواندن در هر درخواست از نو ساخته می‌شود (scaffolds/cache.php گزینه‌ی فایل‌محور است).
- `pdo_sqlite` در بیلد استاتیک غایب است؛ از MariaDB کاربر-فضا (پورت 13306) یا اکستنشن SQLite3 استفاده کنید و `php -S` را فقط برای توسعه نگه دارید.
- پردازش‌ها در هر نشست دوباره استارت می‌شوند؛ در این sandbox مصرف‌کننده‌ی پس‌زمینه‌ای برای پروجکشن async ندارید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط PHP خالص و scaffoldهای محلی)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement در هر دو مسیر، تراکنش اتمی، بدون ورودی خام در SQL)
- [ ] هیچ Query جدول orders و هیچ Command جدول orders_read را لمس نمی‌کند
- [ ] جدول تصمیم بخش ۴ پیش از انتخاب CQRS پر شده است

## 10. منابع و ارجاعات (References)
- تراکنش‌ها در PDO: https://www.php.net/manual/en/pdo.transactions.php
- readonly class و ارتقای property سازنده: https://www.php.net/manual/en/language.oop5.decon.php
- First-class callable syntax (PHP 8.1+): https://www.php.net/manual/en/functions.first_class_callable_syntax.php
- PSR-11 — قرارداد Container برای Wiring Handlerها (مرجع مفهومی): https://www.php-fig.org/psr/psr-11/
- PSR-20 — ساعت برای آزمون‌پذیری پروجکشن‌های زمان‌دار (مرجع مفهومی): https://www.php-fig.org/psr/psr-20/
