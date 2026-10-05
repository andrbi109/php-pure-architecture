# C-13 — Transaction Manager

## 1. هدف (Purpose)
این سند قاعده‌ی واحد اجرای عملیات چندمرحله‌ای روی پایگاه‌داده را تعریف می‌کند: الگوی Callback با commit/rollback خودکار، شبیه‌سازی تراکنش تو در تو با Savepoint و شفاف‌سازی خطاهای رایج. اصل کلیدی: «هر مجموعه‌ی نوشتنِ مرتبط، دقیقاً یک تراکنش و دقیقاً یک نقطه‌ی تصمیم commit». پیاده‌سازی مرجع: `scaffolds/transaction-manager.php`.

## 2. پیش‌نیازها (Prerequisites)
- سند C-12: اتصال PDO آماده (ایده‌آل از `PDOFactory`).
- کپی `scaffolds/transaction-manager.php` در `src/Pure/Db/TransactionManager.php` (نگاشت مطابق PS-02).
- جدول‌ها موتور transactional داشته باشند (InnoDB/XtraDB؛ MyISAM تراکنش ندارد) و در sandbox با `scripts/mariadb-start.sh` استارت شود.

## 3. مفهوم (Concept)
الگوی Callback یعنی به‌جای سه فراخوانی دستی begin/commit/rollback، بدنه‌ی عملیات در closure می‌آید و TransactionManager هر دو مسیر را قفل می‌کند: موفقیت → commit؛ استثنا → rollback و rethrow همان exception تا لایه‌ی بالاتر تصمیم بگیرد (خطا هرگز بلعیده نمی‌شود). Nested Transaction واقعی در PDO وجود ندارد (`beginTransaction` تودرتو استثنا می‌دهد). راه‌حل استاندارد شبیه‌سازی با SAVEPOINT است: شمارنده‌ی `depth` نگه داشته می‌شود؛ اولین begin تراکنش واقعی است، beginهای بعدی `SAVEPOINT spN` می‌سازند، commit داخلی `RELEASE SAVEPOINT` و rollback داخلی `ROLLBACK TO SAVEPOINT` اجرا می‌کند. نتیجه: هر لایه‌ی دامنه می‌تواند مستقلاً «تراکنش» بخواهد، بدون دانستن اینکه کدام بیرونی‌ترین است. نام savepointها عددی و سینک با depth است (`sp0`, `sp1`, …)؛ بنابراین commit/rollback باید دقیقاً به‌ترتیب LIFO جفت‌ شوند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک | تصمیم |
|---|---|---|---|
| begin/commit/rollback دستی در هر سرویس | شفافیت کامل | فراموشی rollback؛ boilerplate تکراری | رد |
| Callback با rollback خودکار | مسیر خطا قفل‌شده؛ تست‌پذیر | باید exception رها شود نه بلعیده شود | انتخاب پیش‌فرض |
| Savepoint برای nested | API یکنواخت در همه‌ی لایه‌ها | فقط روی موتور transactional؛ سربار جزئی | انتخاب |
| Nested واقعی با دو اتصال جدا | ایزوله‌ی کامل | deadlock با خودش؛ همگام‌سازی سخت | رد |
| Retry خودکار deadlock داخل Manager | راحتی | پنهان‌کردن partial state | رد — در لایه‌ی مصرف‌کننده |

مقایسه با جایگزین کل: ORMها (مثل Doctrine) با Unit-of-Work تراکنش را داخلی مدیریت می‌کنند؛ در معماری سبک ما همین قرارداد با کمتر از ۷۰ خط و صفر وابستگی دارد — تفاوت: tracking خودکار Entity نداریم که در سند C-19 جداگانه پوشش داده می‌شود.

## 5. طراحی (Design)
```
OrderService->place($order)
 └─ TransactionManager::transaction(fn)              ← depth 0 → BEGIN
     ├─ Inventory::reserve(...)                       ← بدون تراکنش
     ├─ Payment::charge(...)
     │   └─ TransactionManager::transaction(fn)      ← depth 1 → SAVEPOINT sp1
     │        └─ استثنا؟ → ROLLBACK TO SAVEPOINT sp1 → rethrow به بیرون
     └─ commit بیرونی فقط وقتی همه‌ی depthها موفق: RELEASE + COMMIT
```
تصمیم‌ها: (۱) Manager به‌صورت singleton در Container نگه داشته می‌شود تا depth بین سرویس‌ها یکسان بماند. (۲) `inTransaction()` بر اساس depth است نه `$pdo->inTransaction()` تا منطق nested درست باشد. (۳) خطا با `LogicException` وقتی commit/rollback بی‌جفت صدا زده شود — fail-fast.

## 6. پیاده‌سازی (Implementation)
کد کامل (منبع: `scaffolds/transaction-manager.php`):

```php
<?php
declare(strict_types=1);

final class TransactionManager
{
    private int $depth = 0;

    public function __construct(private readonly \PDO $pdo) {}

    /** الگوی callback: استثنا => rollback + rethrow */
    public function transaction(callable $fn): mixed
    {
        $this->begin();
        try {
            $result = $fn($this->pdo);
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    public function begin(): void
    {
        if ($this->depth === 0) {
            if (!$this->pdo->beginTransaction()) {
                throw new \RuntimeException('cannot begin transaction');
            }
        } else {
            $this->pdo->exec('SAVEPOINT sp' . $this->depth); // nested => savepoint
        }
        $this->depth++;
    }

    public function commit(): void
    {
        if ($this->depth === 0) { throw new \LogicException('no active transaction'); }
        $this->depth--;
        if ($this->depth === 0) {
            $this->pdo->commit();
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT sp' . $this->depth);
        }
    }

    public function rollBack(): void
    {
        if ($this->depth === 0) { throw new \LogicException('no active transaction'); }
        $this->depth--;
        if ($this->depth === 0) {
            $this->pdo->rollBack();
        } else {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT sp' . $this->depth);
        }
    }

    public function inTransaction(): bool { return $this->depth > 0; }
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "src/autoload.php";
use Pure\Db\PDOFactory; use Pure\Db\TransactionManager;
$pdo = PDOFactory::mariadbViaSocket(["socket" => "run/mariadb/mariadb.sock", "database" => "app"]); $tm = new TransactionManager($pdo);
$pdo->exec("DROP TABLE IF EXISTS t13"); $pdo->exec("CREATE TABLE t13 (id INT PRIMARY KEY, v INT) ENGINE=InnoDB");
// موفق: هر دو ردیف می‌مانند
$tm->transaction(function ($pdo) {
    $pdo->prepare("INSERT INTO t13 VALUES (?,?)")->execute([1, 10]);
    $pdo->prepare("INSERT INTO t13 VALUES (?,?)")->execute([2, 20]);
});
// ناموفق: ردیف اول باید rollback شود
try {
    $tm->transaction(function ($pdo) {
        $pdo->prepare("INSERT INTO t13 VALUES (?,?)")->execute([3, 30]);
        throw new \RuntimeException("boom");
    });
} catch (\RuntimeException $e) { echo "caught: ", $e->getMessage(), "\n"; }
// nested: rollback داخلی فقط sp1 را برمی‌گرداند
$tm->transaction(function () use ($tm, $pdo) {
    $pdo->prepare("INSERT INTO t13 VALUES (?,?)")->execute([4, 40]);
    try { $tm->transaction(fn () => throw new \RuntimeException("inner")); } catch (\RuntimeException) { echo "inner rolled back\n"; }
});
echo "rows=", $pdo->query("SELECT COUNT(*) c FROM t13")->fetch()["c"], "\n";
'
```
خروجی انتظاری: `caught: boom`، سپس `inner rolled back` و در پایان `rows=3` (ردیف‌های 1، 2 و 4).

## 8. محدودیت‌ها و هشدارها (Limitations)
جدول خطاهای رایج:

| خطا/علامت | علت رایج | راه‌حل |
|---|---|---|
| «There is no active transaction» | commit/rollback بی‌جفت | فقط الگوی callback؛ begin دستی را بنویس |
| تغییرات وسط تراکنش commit شده‌اند | DDL در MySQL/MariaDB تراکنش را implicit commit می‌کند | DDL خارج از تراکنش (سند C-16) |
| Deadlock (کد 1213) | ترتیب قفل متفاوت در تراکنش‌های هم‌زمان | ترتیب دسترسی یکسان به جدول‌ها؛ retry در لایه‌ی مصرف |
| Lock wait timeout (کد 1205) | تراکنش طولانی/شامل I/O خارجی | تراکنش کوتاه؛ هیچ HTTP/file call داخل callback |
| Savepoint not found | commit/rollback خارج از ترتیب LIFO | هر begin با یک commit/rollback جفت شود |
| تغییرات نمی‌مانند | جدول MyISAM | موتور InnoDB/XtraDB |

- در sandbox پردازش MariaDB هر نشست دوباره استارت می‌شود (datadir ماندگار)؛ تراکنش بازِ بین نشست‌ها بی‌معناست. امنیت: همه‌ی کوئری‌ها prepared یا DDL ثابت‌اند؛ ورودی کاربر هرگز به SQL concat نمی‌شود و توابع ممنوع (eval/exec/…) در این لایه کاربرد ندارند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (prepared statements، بدون concat ورودی کاربر)
- [ ] Nested با Savepoint و ترتیب LIFO صحیح + جدول خطاهای رایج مستند

## 10. منابع و ارجاعات (References)
- php.net/manual/pdo.transactions.php — تراکنش در PDO
- php.net/manual/language.exceptions.php — rethrow و مدیریت خطا
- `scaffolds/transaction-manager.php` — پیاده‌سازی کامل
- سند C-19 (Unit of Work — flush در یک تراکنش)، سند C-16 (DDL خارج از تراکنش)
