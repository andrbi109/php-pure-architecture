# P-14 — Transaction Performance

## 1. هدف (Purpose)
کاهش هزینه‌ی نوشتن انبوه (Bulk Insert/Update) با گروه‌بندی چند دستور در **یک تراکنش**.
هر COMMIT جداگانه حداقل یک همگام‌سازی دیسک (fsync) ایجاد می‌کند؛ با قرار دادن N دستور
در یک تراکنش، این هزینه فقط یک‌بار پرداخت می‌شود و اتمی‌بودن و تداوم هر دو حفظ می‌گردد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php` و `declare(strict_types=1)`.
- درایور قابل‌اجرا در sandbox: افزونه‌ی `SQLite3` (pdo_sqlite غایب است) یا PDO + MariaDB.
- scaffold مرجع: `scaffolds/transaction-manager.php` — کلاس `Pure\Db\TransactionManager` (سند C-13).
- سندهای مکمل: P-16 (تنظیمات PRAGMA) و P-15 (chunking برای جدول‌های بزرگ).

## 3. مفهوم (Concept)
در حالت autocommit، هر INSERT چرخه‌ی کامل «BEGIN → WRITE → COMMIT → fsync» را طی می‌کند.
هزینه‌ی غالب، صبر روی دیسک است نه خود دستور SQL؛ بنابراین زمان کل تقریباً خطی با تعداد
COMMIT رشد می‌کند. با یک تراکنش واحد: یک fsync به‌جای N، نگهداری نوشتن‌ها در بافر
دیتابیس، و rollback کامل در خطا. اندازه‌ی دسته را محدود کنید (۵۰۰–۲۰۰۰ ردیف) تا قفل
نویسنده طولانی نشود و WAL/journal رشد بی‌رویه نکند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | زمان نوشتن نسبی | اتمی‌بودن | ریسک | کاربرد |
|---|---|---|---|---|
| autocommit (تک-insert) | ۱× (خط پایه) | هر ردیف جدا | کندترین حالت | تعداد کم، تداوم فوری |
| یک تراکنش بزرگ (کل داده) | ~۰٫۰۱×–۰٫۰۵× | کل دسته | قفل طولانی، WAL حجیم | ETL / بارگذاری آفلاین |
| تراکنش chunk شده (۵۰–۵۰۰ ردیفی) | ~۰٫۰۵×–۰٫۲× | هر chunk | نیمه‌اتمی بین chunkها | ورودی حجیم در وب |

جایگزین مقایسه‌شده: multi-row INSERT (`VALUES (...),(...)`) نیز fsync را کم می‌کند اما فقط
برای Insert خالص است؛ تراکنش عمومی‌تر است و Update/Delete و منطق شرطی را هم می‌پوشاند.

## 5. طراحی (Design)
- مرز تراکنش: `TransactionManager::transaction(callable)` با commit/rollback خودکار؛
  در این سند معادل آن با SQLite3 (`BEGIN/COMMIT`) شبیه‌سازی شده تا با bin/php اجرا شود.
- تابع `measure()` مشترک با **warmup اجباری** و `hrtime(true)`؛ خروجی فقط نسبی گزارش می‌شود.
- سه سناریو: autocommit، یک تراکنش واحد، و chunk شده.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-14 — benchmark نسبی: تک-insert (autocommit) در برابر دسته‌ای در یک تراکنش */
$path = sys_get_temp_dir() . '/p14-bench.db';
@unlink($path);
$db = new SQLite3($path); // فایل‌محور تا هزینه‌ی fsync دیده شود؛ :memory: اختلاف را می‌پوشاند
$db->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, ref TEXT)');

const ROWS = 200;

/** اندازه‌گیری با warmup اجباری — خروجی فقط برای محاسبه‌ی نسبت استفاده می‌شود */
function measure(callable $fn, int $warmup = 1, int $rounds = 2): float
{
    for ($w = 0; $w < $warmup; $w++) { $fn(); } // warmup: آماده‌سازی کش صفحه و کد
    $best = INF;
    for ($r = 0; $r < $rounds; $r++) {
        $t0 = hrtime(true);
        $fn();
        $best = min($best, (hrtime(true) - $t0) / 1e6); // میلی‌ثانیه
    }
    return $best;
}

/** سناریوی ۱: هر ردیف یک تراکنش (autocommit) — خط پایه */
$single = function () use ($db): void {
    $db->exec('DELETE FROM orders');
    $st = $db->prepare('INSERT INTO orders (ref) VALUES (:r)');
    for ($i = 0; $i < ROWS; $i++) {
        $st->bindValue(':r', 'ref-' . $i, SQLITE3_TEXT);
        $st->execute(); // COMMIT خودکار => یک sync منطقی به‌ازای هر ردیف
    }
};

/** سناریوی ۲: کل دسته در یک تراکنش — معادل TransactionManager::transaction() در scaffold */
$batch = function () use ($db): void {
    $db->exec('DELETE FROM orders');
    $db->exec('BEGIN'); // شروع تراکنش واحد
    $st = $db->prepare('INSERT INTO orders (ref) VALUES (:r)');
    for ($i = 0; $i < ROWS; $i++) {
        $st->bindValue(':r', 'ref-' . $i, SQLITE3_TEXT);
        $st->execute();
    }
    $db->exec('COMMIT'); // تنها یک sync برای کل دسته
};

/** سناریوی ۳: chunk شده — تعادل سرعت و طول قفل نویسنده */
$chunked = function (int $size = 50) use ($db): void {
    $db->exec('DELETE FROM orders');
    $st = $db->prepare('INSERT INTO orders (ref) VALUES (:r)');
    $inTx = false;
    for ($i = 0; $i < ROWS; $i++) {
        if ($i % $size === 0) { $db->exec('BEGIN'); $inTx = true; }
        $st->bindValue(':r', 'ref-' . $i, SQLITE3_TEXT);
        $st->execute();
        if (($i + 1) % $size === 0) { $db->exec('COMMIT'); $inTx = false; }
    }
    if ($inTx) { $db->exec('COMMIT'); } // دسته‌ی آخر ناقص
};

$msSingle = measure($single);
printf("single (autocommit): 1.00x\n");
printf("batch   (one tx)   : %.2fx\n", measure($batch) / $msSingle);
printf("chunked (50/tx)    : %.2fx\n", measure($chunked) / $msSingle);
$db->close();
@unlink($path);
```

## 7. مثال استفاده (Usage)
اجرا: `bin/php` روی کد بخش ۶ (کپی در فایل مثال پروژه).
خروجی انتظاری (نمونه‌ی یک ماشین — فقط نسبت‌ها معنادارند):
```
single (autocommit): 1.00x
batch   (one tx)   : 0.04x
chunked (50/tx)    : 0.15x
```
تفسیر: دسته‌ای کردن ده‌ها برابر سریع‌تر است؛ عدد دقیق به دیسک و PRAGMA (سند P-16) بستگی دارد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- در SQLite نویسنده یکتاست؛ تراکنش بلند، بقیه‌ی درخواست‌ها را نگه می‌دارد — `busy_timeout` را تنظیم کنید (P-16).
- تراکنش خیلی بزرگ، rollback و فایل WAL را پرهزینه می‌کند؛ chunk ۵۰۰–۲۰۰۰ ردیفی توصیه می‌شود.
- اگر هر ردیف باید فوراً تداوم یابد (مثلاً ثبت پرداخت)، دسته‌ای کردن معنی‌دار نیست.
- اعداد مطلق در sandbox بی‌معناست؛ فقط نسبت سناریوها را گزارش کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (prepared statement، بدون تزریق رشته‌ی SQL)
- [ ] اندازه‌گیری با warmup و hrtime و گزارش فقط نسبی انجام شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/sqlite3.exec.php
- https://www.php.net/manual/en/pdo.begintransaction.php
- https://www.php.net/manual/en/function.hrtime.php
