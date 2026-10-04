# A-09 — Modular Monolith

## 1. هدف (Purpose)
ساخت یک اپلیکیشن تک‌مستقر اما چندماژوله: ماژول‌های کسب‌وکاری Catalog و Orders هرکدام پوشه و namespace مستقل دارند و «فقط» از دو کانال مجاز با هم صحبت می‌کنند — فراخوانی Interface عمومی یا انتشار/گوش‌دادن به Domain Event — بدون فریم‌ورک و فقط با PHP خالص. هدف: مرزهای تمیز امروز و مسیر آسان به سمت سرویس‌های مستقل در آینده، در سناریوی سفارش‌های فروشگاه کوچک (Order/Stock).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و autoloader خالص (`scaffolds/autoloader.php` از کلاس `Pure\Autoload\Autoloader`).
- `scaffolds/event-dispatcher.php` — `Pure\Core\EventDispatcher` و قرارداد `DomainEvent` برای کانال رویداد.
- `scaffolds/container.php` — اتصال Interface به پیاده‌سازی در Composition Root (فایل bootstrap).
- سناریوی مرجع: سفارش‌های فروشگاه کوچک (Order/Stock).

## 3. مفهوم (Concept)
- **ماژول کسب‌وکاری:** واحد «مالکیت کد» — پوشه + namespace + قرارداد عمومی کوچک (پوشه‌ی Api/).
- **مرز ماژول (Boundary):** همه‌چیز داخل ماژول خصوصی است؛ فقط `Api/` عمومی است و از بیرون قابل import.
- **ارتباط مجاز:** صدا زدن Interface ماژول دیگر (همگام) یا انتشار/گوش‌دادن به Domain Event (ناهمگام).
- **ارتباط ممنوع:** دسترسی مستقیم به کلاس‌های داخلی، Repository یا جدول‌های ماژول دیگر.
- **Domain Event:** «OrderPlaced» از Orders؛ ماژول گزارش/اعلان با شنونده‌ی خود واکنش می‌دهد بدون وابستگی به Orders.
- **Composition Root:** تنها جایی که پیاده‌سازی‌ها به Interface بسته می‌شوند (معمولاً bootstrap.php).

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| Modular Monolith | تراکنش محلی، دیباگ ساده، بدون شبکه | نظم مرزها را باید با قانون/تست حفظ کرد | پیش‌فرض PHP خالص و تیم کوچک |
| Microservices | استقلال استقرار و مقیاس هر سرویس | هزینه‌ی شبکه، Consistency نهایی، DevOps سنگین | تیم‌های متعدد و بار واقعاً ناهمگن |
| Monolith یکپارچه (بدون ماژول) | سریع‌ترین شروع | کد خمیری و وابستگی‌های چرخه‌ای | نمونه‌سازی اولیه‌ی کوتاه |
| Shared Library مشترک | استفاده‌ی مجدد از کد | جفت‌شدگی نسخه‌ها بین ماژول‌ها | فقط برای Utility واقعاً عمومی |

مقایسه‌ی صریح با جایگزین نزدیک: در PHP خالص و محیط تک‌فرآیندی sandbox، Modular Monolith بر Microservices ترجیح قطعی دارد: فراخوانی بین‌ماژولی «صدا زدن متد» است نه HTTP، تراکنشِ رزرو انبار محلی است نه Saga، و دیباگ روی یک فرآیند انجام می‌شود نه ده سرویس. هزینه‌اش فقط انضباط مرزهاست که با قانون «فقط Api/ و رویداد» قابل اجراست؛ بعداً هر ماژولی که بار مستقل گرفت، با همین مرز قابل استخراج است.

## 5. طراحی (Design)
```
src/
├── Catalog/                      ← ماژول ۱
│   ├── Api/CatalogInterface.php  ← تنها نقطه‌ی ورود عمومی
│   ├── Domain/                   ← خصوصی
│   └── Infrastructure/PdoCatalog.php ← خصوصی
├── Orders/                       ← ماژول ۲
│   ├── Api/                      ← قرارداد + رویداد خودش
│   ├── Domain/OrderPlaced.php    ← Domain Event ماژول
│   └── OrderService.php
└── bootstrap.php                 ← Composition Root: اتصال Interfaceها
```
دیاگرام ارتباط دو ماژول:
```
 Orders ──(CatalogInterface::getProduct / reserve)──▶ Catalog   ← همگام
 Catalog/Orders ──(OrderPlaced)──▶ EventDispatcher ──▶ Listenerهای دیگر ماژول‌ها ← ناهمگام
```
تصمیمات کلیدی:
1. هیچ `use` از `Catalog\Domain` یا `Catalog\Infrastructure` در Orders مجاز نیست؛ فقط `Catalog\Api`.
2. رویداد با نام قراردادی و payload مشخص؛ Producer از Consumer بی‌خبر است (وارونگی وابستگی).
3. هر ماژول جدول‌های خودش را دارد؛ هیچ JOIN بین‌ماژولی در کوئری‌ها مجاز نیست.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace App\Catalog\Api;

// قرارداد عمومی ماژول Catalog — تنها نقطه‌ی اتصال مجاز برای سایر ماژول‌ها
interface CatalogInterface
{
    /** اطلاعات محصول برای نمایش در سفارش؛ null یعنی یافت نشد */
    public function getProduct(string $sku): ?array;

    /** رزرو موجودی انبار؛ false یعنی موجودی کافی نیست */
    public function reserve(string $sku, int $qty): bool;
}

namespace App\Catalog;

use App\Catalog\Api\CatalogInterface;
use PDO;

// پیاده‌سازی خصوصی ماژول — از بیرون فقط با Interface دیده می‌شود
final class PdoCatalog implements CatalogInterface
{
    public function __construct(private PDO $pdo) {}

    public function getProduct(string $sku): ?array
    {
        $stmt = $this->pdo->prepare('SELECT sku, title, price, stock FROM catalog_products WHERE sku = ?');
        $stmt->execute([$sku]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function reserve(string $sku, int $qty): bool
    {
        // تراکنش محلی: یا رزرو کامل یا هیچ — بدون شبکه و بدون Saga
        $this->pdo->beginTransaction();
        $stmt = $this->pdo->prepare('UPDATE catalog_products SET stock = stock - ? WHERE sku = ? AND stock >= ?');
        $stmt->execute([$qty, $sku, $qty]);
        if ($stmt->rowCount() === 1) { $this->pdo->commit(); return true; }
        $this->pdo->rollBack();
        return false;
    }
}

namespace App\Orders\Domain;

use Pure\Core\DomainEvent;

// رویداد دامنه‌ی ماژول Orders — سایر ماژول‌ها آزادند به آن گوش دهند
final class OrderPlaced implements DomainEvent
{
    public function __construct(
        public readonly string $orderId,
        public readonly string $sku,
        public readonly int $qty,
        public readonly int $total,
    ) {}
    public function name(): string { return 'OrderPlaced'; }
}

namespace App\Orders;

use App\Catalog\Api\CatalogInterface;
use App\Orders\Domain\OrderPlaced;
use PDO;

// سرویس سفارش — فقط با Interface و رویداد با ماژول Catalog در ارتباط است
final class OrderService
{
    public function __construct(
        private CatalogInterface $catalog,
        private \Pure\Core\EventDispatcher $dispatcher,
        private PDO $pdo,
    ) {}

    /** ثبت سفارش: خواندن محصول، رزرو انبار، ذخیره و انتشار رویداد دامنه */
    public function place(string $orderId, string $sku, int $qty): void
    {
        $product = $this->catalog->getProduct($sku);
        if ($product === null) {
            throw new RuntimeException('محصول یافت نشد: ' . $sku);
        }
        if (!$this->catalog->reserve($sku, $qty)) {
            throw new RuntimeException('موجودی کافی نیست: ' . $sku);
        }
        $total = (int) $product['price'] * $qty;
        $stmt = $this->pdo->prepare('INSERT INTO orders (id, sku, qty, total) VALUES (?, ?, ?, ?)');
        $stmt->execute([$orderId, $sku, $qty, $total]);

        // انتشار رویداد: Producer از Consumer بی‌خبر است — مرز ماژول حفظ می‌شود
        $this->dispatcher->dispatch(new OrderPlaced($orderId, $sku, $qty, $total));
    }
}
```
Use Case کامل: سفارش «دو کیلو پسته» — ماژول Orders محصول را از CatalogInterface می‌خواند، موجودی را در Catalog رزرو می‌کند، سطر سفارش را ذخیره می‌کند و رویداد OrderPlaced را منتشر می‌کند؛ ماژول گزارش با شنونده‌ی خودش بدون هیچ import از Orders واکنش می‌دهد.

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "scaffolds/autoloader.php";
$pdo = Pure\Db\PDOFactory::mariadbViaSocket(["socket" => "run/mariadb/mariadb.sock", "database" => "app"]);
$dispatcher = new Pure\Core\EventDispatcher();
// شنونده‌ی متعلق به ماژول دیگر — بدون دانش از Orders
$dispatcher->listen("OrderPlaced", fn($e) => print "گزارش: سفارش " . $e->orderId . PHP_EOL);
$catalog = new App\Catalog\PdoCatalog($pdo);   // در عمل: Container + bootstrap.php
$orders  = new App\Orders\OrderService($catalog, $dispatcher, $pdo);
$orders->place("ORD-77", "pistachio-500g", 2);
'
# خروجی انتظاری:
# گزارش: سفارش ORD-77
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- pdo_sqlite در بیلد استاتیک sandbox غایب است → SQLite3 یا MariaDB کاربر-فضا روی پورت 13306.
- php -S تک‌نخی است؛ رویدادها همگام در همان درخواست پردازش می‌شوند نه در صف مستقل.
- پردازش‌ها در هر نشست دوباره استارت می‌شوند؛ ماژول‌ها State بین‌درخواستی در حافظه ندارند.
- اجرای همه‌چیز فقط با bin/php؛ eval/exec/system/passthru/proc_open/popen ممنوع.
- مرزها را با تست یا اسکن `use` پایش کنید تا «فرسایش مرز» (Boundary Erosion) رخ ندهد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (فقط Prepared Statement و بدون توابع اجرای فرمان)
- [ ] هیچ use از پوشه‌ی داخلی ماژول دیگر در کدها نیست (فقط Api/)

## 10. منابع و ارجاعات (References)
- php.net/manual/en/language.namespaces.php — namespace به‌عنوان مرز ماژول
- php.net/manual/en/language.oop5.interfaces.php — Interface به‌عنوان قرارداد عمومی
- php.net/manual/en/pdo.transactions.php — تراکنش محلی برای رزرو انبار
