# S-38 — Business Logic Flaws

> پوشه‌ی حملات امنیتی · سطح خطر: بالا (High) · OWASP A04:2021 — Insecure Design · مرتبط با سند S-36

## 1. هدف (Purpose)
مستندسازی الگوهای رایج نقص منطق بیزینسی و دفاع استاندارد پروژه: قیمت‌ها فقط سمت سرور محاسبه می‌شوند، محدودیت‌ها (سقف تخفیف، یک‌بارمصرف‌بودن کد) با بررسی اتمی اعمال می‌شوند و به‌روزرسانی‌های موجودی انبار داخل Transaction با قفل انجام می‌شود تا Race Condition امکان‌پذیر نشود.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولدها: `scaffolds/transaction-manager.php` (`Pure\Db\TransactionManager`)، `scaffolds/pdo-factory.php`، `scaffolds/mutex.php` (`Pure\Infra\FileMutex`)، `scaffolds/logger.php`.
- خط پایه‌ی SQL: فقط Prepared Statement (سند S-11) و decimal/bcmath برای مبالغ.
- مطالعه‌ی سند S-36 (فیلدهای قابل‌پر) و S-35 (پاسخ یکسان).

## 3. مفهوم (Concept)
نقص منطق بیزینسی یعنی «سیستم طبق قواعد فنی کار می‌کند اما قاعده‌ی تجاری دور زده می‌شود»:
- **تغییر قیمت سمت کلاینت**: مقدار `total` یا `price` از فرم/API خوانده می‌شود؛ مهاجم قیمت را صفر می‌کند.
- **دور زدن محدودیت**: کوپن چند‌بارمصرف، اعمالِ هم‌زمانِ چند تخفیف، خرید با سقف منفی (`qty=-5`) — چون سرور فقط «قیمت × تعداد» را حساب می‌کند.
- **Race Condition در موجودی انبار**: دو درخواست موازی موجودی آخر را می‌خوانند (هر دو «۱» می‌بینند)، هر دو سفارش ثبت می‌شود و موجودی منفی می‌شود. دفاع: همه‌ی خواندن و نوشتنِ مرتبط داخل یک Transaction با قفل سطر (`SELECT ... FOR UPDATE`) و برای قفل‌های فرآیندی/فایل، `FileMutex::withLock`.

## 4. تحلیل گزینه‌ها (Trade-offs)

| سناریو | راه‌حل اشتباه | راه‌حل استاندارد پروژه |
|---|---|---|
| قیمت سفارش | اعتماد به total کلاینت | محاسبه از قیمت DB + bcmath |
| سقف و اعتبار تخفیف | چک فقط در UI | بررسی اتمی داخل `UPDATE ... WHERE` |
| یک‌بارمصرفِ کوپن | SELECT بعد INSERT | `UPDATE ... SET used_at=NOW() WHERE used_at IS NULL` |
| موجودی انبار | خواندن-محاسبه-نوشتن بی‌قفل | Transaction + `FOR UPDATE` (+ FileMutex) |
| پرداخت دوباره‌ی سفارش | توکن فقط در فرم | وضعیت سفارش در همان Transaction چک می‌شود |

مقایسه با جایگزین: اعتماد به «validation سمت کلاینت» یا قفل به‌صورت «فقط transaction بدون lock» ناکافی است؛ isolation پیش‌فرض (REPEATABLE READ در MariaDB) خوانش‌های تکراری را یکسان می‌دهد اما مانع از نوشتنِ هم‌زمانِ دو تراکنشِ مبتنی بر یک خوانش کهنه نمی‌شود — قفل سطر یا موتور قفل لازم است.

## 5. طراحی (Design)
قواعد سه‌گانه: (۱) هر مقدار مالی از منبع معتبر (DB) بازخوانی و با `bcmath` جمع/ضرب می‌شود؛ (۲) هر قید تجاری به‌صورت **عملیات اتمی مشروط** نوشته می‌شود (تعداد سطرهای تغییرکرده معیار موفقیت است، نه وجود رکورد)؛ (۳) هر تغییر چندمرحله‌ای (کاهش موجودی + ثبت سفارش) در `TransactionManager::transaction` و روی منابع رقابتی با `FOR UPDATE` یا `FileMutex::withLock` است. لاگ تصمیم‌های مالی با `Logger` برای ردیابی تقلب.

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — قیمت از کلاینت + موجودی بی‌قفل
$total = (float)$_POST['price'] * (int)$_POST['qty'];      // قیمت‌دهی مهاجم!
$stock = (int)$db->query('SELECT qty FROM stock WHERE sku = ?', [$sku])->fetchColumn();
if ($stock > 0) {                                          // چک بدون قفل
    $db->query('UPDATE stock SET qty = qty - ? WHERE sku = ?', [$_POST['qty'], $sku]);
    $db->query('INSERT INTO orders ... ', [$sku, $total]);
}
// دلیل خطر: (۱) total="0" سفارش رایگان می‌سازد؛ qty="-9" موجودی اضافه می‌کند؛
// (۲) دو درخواست موازی stock=1 را می‌بینند و هر دو می‌خرند → qty منفی.
```

```php
// ✅ امن — قیمت سرورمحور + تراکنش + قفل سطر (MariaDB) / FileMutex (SQLite)
use Pure\Db\TransactionManager;
use Pure\Infra\FileMutex;

final readonly class OrderService {
    public function place(string $sku, int $qty, array $client): array {
        $unit = $this->repo->priceOf($sku);                 // منبع قیمت = DB
        if ($unit === null || $qty < 1 || $qty > 10) { throw new InvalidArgumentException(); }
        $total = bcmul((string)$unit, (string)$qty, 2);     // محاسبه‌ی مالی سرور

        return $this->tm->transaction(function () use ($sku, $qty, $total, $client) {
            // MariaDB: SELECT qty FROM stock WHERE sku = ? FOR UPDATE  ← قفل سطر
            $row = $this->repo->lockStock($sku);            // در داخل همان تراکنش
            if ($row['qty'] < $qty) { throw new DomainException('موجودی ناکافی'); }
            $this->repo->reserve($sku, $qty);               // UPDATE داخل قفل
            return $this->repo->createOrder($sku, $qty, $total); // هر دو یا هیچ
        });
        // قفل فرآیندی برای SQLite/منابع غیرDB — رفع M2-class (withLock متد نمونه‌ای است، نه استاتیک):
        // (new FileMutex(__DIR__ . '/storage/mutex'))->withLock('stock:' . $sku, fn () => ...)
    }
}
// دلیل امن بودن: قیمت و قیدها از سرور می‌آیند؛ خواندن موجودی با قفل سطر داخل
// تراکنش است؛ رقابت دو درخواست، نتیجه‌ی «یکی می‌برد، دیگری موجودی ناکافی» دارد.
```

## 7. مثال استفاده (Usage)
از ریشه‌ی پروژه با `bin/php`:
```bash
$ bin/php -r '$unit = "1500.00"; $qty = (int)($_SERVER["argv"][1] ?? 2); // qty کلاینت
var_dump(bcmul($unit, (string)$qty, 2));' 5
string(7) "7500.00"    ← قیمت unit از DB؛ ورودی کلاینت فقط تعداد معتبر است
$ bin/php -r 'require "scaffolds/mutex.php";
echo Pure\Infra\FileMutex::class, ": withLock -> transaction ready", PHP_EOL;'
Pure\Infra\FileMutex: withLock -> transaction ready
```
خروجی انتظاری: total همیشه از قیمتِ سمت سرور محاسبه می‌شود و مسیر تسویه‌ی هم‌زمان با قفل/تراکنش سری می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `FOR UPDATE` در SQLite اعمال نمی‌شود؛ روی SQLite از `FileMutex::withLock` به‌عنوان قفل فرآیندی استفاده کنید و در ADR استقرار، تفاوت backend را مستند کنید.
- تراکنش طولانی (شامل تماس HTTP پرداخت) قفل‌ها را طولانی نگه می‌دارد؛ عملیات خارجی را بیرون تراکنش و با وضعیت قابل-ادامه طراحی کنید.
- `bcmath` خروجی string می‌دهد؛ تبدیل به float برای ذخیره‌ی مالی ممنوع است (ستون DECIMAL).
- سناریوهای بیزینسی تازه (referral، امتیاز وفاداری) باید پیش از پیاده‌سازی، «جدول سوءاستفاده» اختصاصی داشته باشند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] همه‌ی مقادیر مالی از DB بازخوانی شده و تغییرات چندمرحله‌ای داخل تراکنشِ قفل‌دار است

## 10. منابع و ارجاعات (References)
- OWASP Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Secure_Product_Design_Cheat_Sheet.html
- php.net (bcmath برای محاسبات مالی): https://www.php.net/manual/en/book.bc.php
- php.net (PDO Transactions): https://www.php.net/manual/en/pdo.transactions.php
