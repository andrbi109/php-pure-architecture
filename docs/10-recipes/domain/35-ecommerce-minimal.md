# R-35 — E-commerce حداقلی
## 1. هدف (Purpose)
پیاده‌سازی فروشگاه حداقلی با Product، Cart، Order، درگاه پرداخت stub و مدیریت موجودی (Inventory) بدون Race Condition — با Transaction و قفل ردیفی، به‌طوری که موجودی هرگز منفی نشود.
## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای تمام اسکریپت‌ها با `bin/php`
- scaffolds: `pdo-factory.php`، `transaction-manager.php`
- MariaDB روی پورت 13306 برای `SELECT ... FOR UPDATE` واقعی؛ SQLite3 فقط کل فایل را قفل می‌کند
## 3. مفهوم (Concept)
سناریوی خطا: دو کاربر همزمان آخرین موجودی را می‌خرند؛ اگر «خواندن موجودی» و «کم کردن آن» بدون قفل انجام شود، موجودی منفی می‌شود. راه‌حل: کل فرآیند سفارش در یک Transaction با `SELECT ... FOR UPDATE` (قفل انحصاری روی ردیف محصول) انجام می‌شود؛ تراکنش دوم تا commit اولی منتظر می‌ماند و موجودی به‌روز را می‌بیند و هر خطا به rollback کامل می‌انجامد.
## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| SELECT ... FOR UPDATE | صحت کامل، ساده | تأخیر قفل، ریسک Deadlock |
| Optimistic Lock (version) | بدون انتظار قفل | نیاز به منطق retry |
| UPDATE شرطی (stock >= qty) | سریع‌ترین حالت | پیام خطای کم‌دقت‌تر |
## 5. طراحی (Design)
- جداول: `products(id, name, price, stock)` ، `orders(id, status, total, created_at)` ، `order_items`
- Cart سبک در session؛ نهایی‌سازی در `OrderService` داخل یک تراکنش با قفل ردیفی
- `PaymentStub` رفتار قطعی از روی token دارد؛ مبالغ همیشه Integer (ریال) نه float
## 6. پیاده‌سازی (Implementation)

### گام ۱: اسکیما
```php
<?php
declare(strict_types=1);
// src/Shop/Install.php
$pdo = App\pdo(); // از scaffolds/pdo-factory.php
$pdo->query('CREATE TABLE IF NOT EXISTS products (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, price INTEGER NOT NULL, stock INTEGER NOT NULL)');
$pdo->query('CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL, total INTEGER NOT NULL, created_at INTEGER NOT NULL)');
$pdo->query('CREATE TABLE IF NOT EXISTS order_items (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER NOT NULL, product_id INTEGER NOT NULL, qty INTEGER NOT NULL, price INTEGER NOT NULL)');
```
### گام ۲: سرویس سفارش با قفل ردیفی
```php
<?php
declare(strict_types=1);
// src/Shop/OrderService.php
namespace App\Shop;
use PDO;
final class OrderService
{
    public function __construct(private PDO $pdo) {}
    /** @param array<int, int> $items نقشه productId => qty */
    public function placeOrder(array $items, string $payToken): int
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT INTO orders (status, total, created_at) VALUES (?, 0, ?)')->execute(['pending', time()]);
            $orderId = (int) $this->pdo->lastInsertId();
            $total = 0;
            foreach ($items as $productId => $qty) {
                // قفل انحصاری ردیف محصول — در SQLite3 نادیده گرفته می‌شود
                $stmt = $this->pdo->prepare('SELECT price, stock FROM products WHERE id = ? FOR UPDATE');
                $stmt->execute([$productId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row === false || (int) $row['stock'] < $qty) {
                    throw new RuntimeException('موجودی ناکافی');
                }
                $total += ((int) $row['price']) * $qty;
                $this->pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?')->execute([$qty, $productId]);
                $this->pdo->prepare('INSERT INTO order_items (order_id, product_id, qty, price) SELECT ?, ?, ?, price FROM products WHERE id = ?')
                    ->execute([$orderId, $productId, $qty, $productId]);
            }
            if (!(new PaymentStub())->charge($total, $payToken)) {
                throw new RuntimeException('پرداخت ناموفق');
            }
            $this->pdo->prepare('UPDATE orders SET status = ?, total = ? WHERE id = ?')->execute(['paid', $total, $orderId]);
            $this->pdo->commit();
            return $orderId;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
```
### گام ۳: درگاه stub و سبد خرید
```php
<?php
declare(strict_types=1);
// src/Shop/PaymentStub.php — فقط تست؛ در production از R-38 استفاده کنید
namespace App\Shop;
final class PaymentStub
{
    public function charge(int $amount, string $token): bool
    {
        return $token === 'tok_ok' && $amount > 0;
    }
}
// —————————————————————— src/Shop/Cart.php
final class Cart
{
    /** @var array<int, int> */
    private array $items = [];
    public function add(int $productId, int $qty): void
    {
        if ($qty < 1) { throw new InvalidArgumentException('تعداد نامعتبر'); }
        $this->items[$productId] = ($this->items[$productId] ?? 0) + $qty;
    }
    /** @return array<int, int> */
    public function items(): array { return $this->items; }
    public function save(): void { $_SESSION['cart'] = $this->items; }
    public static function fromSession(): self
    {
        $cart = new self();
        foreach ($_SESSION['cart'] ?? [] as $pid => $qty) {
            $cart->items[(int) $pid] = (int) $qty;
        }
        return $cart;
    }
}
```
### گام ۴: تست CLI
```php
<?php
declare(strict_types=1);
// tests/ecommerce_test.php — اجرا با bin/php
require __DIR__ . '/../src/Shop/PaymentStub.php';
require __DIR__ . '/../src/Shop/Cart.php';
use App\Shop\Cart;
use App\Shop\PaymentStub;
assert((new PaymentStub())->charge(150000, 'tok_ok') === true);
assert((new PaymentStub())->charge(150000, 'tok_bad') === false);
$c = new Cart();
$c->add(10, 2);
$c->add(10, 1);
assert($c->items() === [10 => 3]);
echo "OK\n";
```
## 7. مثال استفاده (Usage)
```bash
bin/php tests/ecommerce_test.php
bin/php place_order.php & bin/php place_order.php & wait
# با موجودی 1: یکی سفارش می‌سازد؛ دیگری RuntimeException «موجودی ناکافی»
```
خروجی انتظاری تست:
```
OK
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` غایب است و SQLite3 درگیری را در سطح فایل حل می‌کند؛ `FOR UPDATE` آن نادیده گرفته می‌شود — قفل ردیفی واقعی فقط در MariaDB (پورت 13306).
- `php -S` تک‌نخی است؛ تست همزمانی فقط با چند پردازش CLI معنادار است نه چند درخواست HTTP.
- پردازش‌ها ephemeral اند؛ Cart فقط در session و Order در DB منبع حقیقت‌اند.
- PaymentStub هرگز به درگاه واقعی وصل نمی‌شود؛ برای production از R-38 با idempotency استفاده کنید.
- Deadlock در سفارش چند ردیفی: ردیف‌ها را همیشه با ترتیب صعودی id قفل کنید.
- خروجی HTML این ماژول باید با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` رندر شود.
## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، stub بدون side-effect، مبالغ Integer)
- [ ] موجودی هرگز منفی نمی‌شود (قفل + rollback)
- [ ] خطای پرداخت کل تراکنش را برمی‌گرداند
## 10. منابع و ارجاعات (References)
- php.net — Transactions: https://www.php.net/manual/en/pdo.transactions.php
- php.net — `beginTransaction`: https://www.php.net/manual/en/pdo.begintransaction.php
- php.net — PDO::prepare: https://www.php.net/manual/en/pdo.prepare.php
