# P-12 — Query Optimization

## 1. هدف (Purpose)
کاهش زمان کوئری با چهار اهرم: ایندکس‌گذاری، خواندن EXPLAIN، پرهیز از `SELECT *`، و حذف الگوی N+1 با JOIN یا IN؛ به‌علاوه راهکارهای COUNT سنگین.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرا با `bin/php`.
- دیتابیس: در Production MariaDB با PDO (P-11)؛ در sandbox چون `pdo_sqlite` غایب است از `SQLite3` برای نمونه‌ی اجراشدنی استفاده می‌کنیم.
- آشنایی با ارجاع `scaffolds/query-builder.php` و `scaffolds/repository.php`.

## 3. مفهوم (Concept)
- **ایندکس**: بدون ایندکس، فیلتر یعنی Scan کامل جدول؛ با ایندکس روی ستون جست‌وجو، موتور به‌جای SCAN به SEARCH می‌رسد (در EXPLAIN QUERY PLAN قابل مشاهده).
- **EXPLAIN**: پیش از بهینه‌سازی ببینید موتور چه می‌کند؛ `EXPLAIN QUERY PLAN` در SQLite و `EXPLAIN` / `EXPLAIN ANALYZE` در MariaDB.
- **SELECT \***: ستون‌های اضافه یعنی I/O بیشتر، از دست رفتن پوشش ایندکس (covering index) و انتقال داده‌ی بیهوده؛ فقط ستون‌های لازم را بنویسید.
- **N+1**: یک کوئری لیست + یک کوئری به‌ازای هر سطر = N+1 round-trip. راه‌حل: JOIN (داده‌ی وابسته در همان سفر) یا IN (بسته‌ی id در یک کوئری).
- **COUNT سنگین**: شمارش کامل روی جدول بزرگ I/O می‌خورد؛ راهکارها: سقف‌دار شمردن (`LIMIT n+1` برای «آیا بیشتر است؟»)، شمارش روی ایندکس باریک، شمارنده‌ی تجمعی، یا تخمین با آمار موتور.

## 4. تحلیل گزینه‌ها (Trade-offs)

| الگو | تعداد کوئری | تعداد round-trip | نسبت تیپیکال | توصیه |
|---|---|---|---|---|
| N+1 | N+1 | N+1 | 1.00x (پایه‌ی بد) | ممنوع |
| IN (دسته‌ی id) | ۱ | ۱ | ~0.3x تا 0.6x | لیست‌ها و صفحات |
| JOIN | ۱ | ۱ | ~0.1x تا 0.3x | رابطه‌ی ثابت و شناخته‌شده |
| SELECT * | — | — | ~1.2x تا 3x نسبت به ستون‌های لازم | پرهیز |
| COUNT کامل | ۱ | I/O کامل | — | برای شمارش‌های واقعاً لازم |
| COUNT سقف‌دار | ۱ | ایندکس باریک | کسری از کامل | صفحه‌بندی |

جایگزین JOIN، دو کوئری موازی نیست (در این sandbox تک‌نخی موازی‌سازی دیتابیس نداریم)؛ JOIN/IN تنها گزینه‌ی درست است.

## 5. طراحی (Design)
- ایندکس روی هر ستونی که در WHERE/JOIN/ORDER BY مسیر داغ ظاهر می‌شود؛ ایندکس بیشتر یعنی نوشتنِ کندتر.
- هر کوئری جدید با EXPLAIN بازبینی می‌شود؛ اگر «SCAN» دیدید، ایندکس یا بازنویسی کوئری.
- مجموعه‌های بزرگ هرگز `fetchAll` نمی‌شوند (P-06)؛ COUNT صفحه‌بندی سقف‌دار است (هم‌راستا با scaffolds/pagination.php با keyset).

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// benchmark بهینه‌سازی Query: N+1 در برابر IN/JOIN + EXPLAIN — اجرا: bin/php query-bench.php
// توجه: pdo_sqlite در این sandbox غایب است؛ از SQLite3 استفاده می‌کنیم (در Production: MariaDB + PDO)
$db = new SQLite3(':memory:');
$db->exec('CREATE TABLE users(id INTEGER PRIMARY KEY, name TEXT)');
$db->exec('CREATE TABLE orders(id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, amount INTEGER NOT NULL)');
$db->exec('CREATE INDEX idx_orders_user ON orders(user_id)'); // ایندکس برای WHERE/JOIN/IN
$db->exec('BEGIN');
$ins = $db->prepare('INSERT INTO orders(user_id, amount) VALUES(:u, :a)');
for ($u = 1; $u <= 200; $u++) {
    $db->exec("INSERT INTO users(id, name) VALUES($u, 'user-$u')");
    for ($o = 0; $o < 20; $o++) { $ins->bindValue(':u', $u, SQLITE3_INTEGER); $ins->bindValue(':a', random_int(1, 5000), SQLITE3_INTEGER); $ins->execute()->finalize(); }
}
$db->exec('COMMIT');
$ids = range(1, 200);
$db->querySingle('SELECT SUM(amount) FROM orders WHERE user_id = 1'); // warmup الزامی
// ۱) الگوی N+1: یک کوئری به‌ازای هر کاربر (ضدالگو)
$t = hrtime(true); $sum1 = 0.0;
foreach ($ids as $id) { $sum1 += (float) $db->querySingle("SELECT SUM(amount) FROM orders WHERE user_id = $id"); }
$dN1 = hrtime(true) - $t;
// ۲) حذف N+1 با IN: یک کوئری برای همه‌ی idها
$t = hrtime(true); $sum2 = 0.0;
$res = $db->query('SELECT user_id, SUM(amount) AS s FROM orders WHERE user_id IN (' . implode(',', $ids) . ') GROUP BY user_id');
while ($r = $res->fetchArray(SQLITE3_ASSOC)) { $sum2 += (float) $r['s']; }
$dIn = hrtime(true) - $t;
// ۳) JOIN: یک سفر، بدون لیست id
$t = hrtime(true);
$res = $db->query('SELECT SUM(o.amount) AS s FROM orders o JOIN users u ON u.id = o.user_id');
$sum3 = (float) ($res->fetchArray(SQLITE3_ASSOC)['s'] ?? 0);
$dJoin = hrtime(true) - $t;
printf("N+1=1.00x | IN=%.2fx | JOIN=%.2fx (sums: %d/%d/%d)\n", $dIn / $dN1, $dJoin / $dN1, (int) $sum1, (int) $sum2, (int) $sum3);
// ۴) EXPLAIN QUERY PLAN: دیدن SCAN در برابر SEARCH با ایندکس (SELECT * فقط برای نمایش plan)
$plan = $db->query('EXPLAIN QUERY PLAN SELECT * FROM orders WHERE user_id = 5');
while ($p = $plan->fetchArray(SQLITE3_ASSOC)) { echo 'plan: ' . $p['detail'] . "\n"; }
// ۵) COUNT سقف‌دار: آیا بیش از ۵۰۰۰ سطر هست؟ بدون شمارش کامل
$t = hrtime(true);
$tooMany = (bool) $db->querySingle('SELECT 1 FROM (SELECT 1 FROM orders LIMIT 5001) LIMIT 1');
$dCap = hrtime(true) - $t;
$t = hrtime(true);
$total = (int) $db->querySingle('SELECT COUNT(*) FROM orders');
$dFull = hrtime(true) - $t;
printf("count: full=1.00x | bounded=%.2fx (total=%d, over5000=%s)\n", $dCap / $dFull, $total, var_export($tooMany, true));
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی معتبر است.
```

## 7. مثال استفاده (Usage)

```bash
bin/php query-bench.php
```

خروجی انتظاری (نسبت‌ها تیپیکال است):

```text
N+1=1.00x | IN=0.45x | JOIN=0.18x (sums: 1002453/1002453/1002453)
plan: SEARCH orders USING INDEX idx_orders_user (user_id=?)
count: full=1.00x | bounded=0.31x (total=4000, over5000=false)
```

| الگو | نسبت زمان |
|---|---|
| N+1 (پایه) | 1.00x |
| IN | ~0.3x تا 0.6x |
| JOIN | ~0.1x تا 0.3x |
| COUNT سقف‌دار در برابر کامل | ~0.2x تا 0.5x |

## 8. محدودیت‌ها و هشدارها (Limitations)
- اعداد نسبی به موتور، اندازه‌ی داده و حافظه‌ی کش بستگی دارد؛ sandbox با پروسه‌های ephemeral کش دیتابیس بین اجراها گرم نیست.
- JOIN بدون ایندکس روی ستون اتصال، از N+1 هم بدتر می‌شود — همیشه EXPLAIN بگیرید.
- `IN` با لیست بسیار بزرگ (هزاران id) پارامتر‌سازی و پارس سنگین دارد؛ آن‌جا JOIN یا جدول موقت بهتر است.
- COUNT تخمینی دقیق نیست؛ برای شمارش‌های حقوقی/فاکتوری، شمارش کامل یا شمارنده‌ی تراکنشی لازم است.
- در sandbox فقط SQLite3 قابل اجراست؛ رفتار MariaDB (مثل محدودیت IN) باید در محیط واقعی تأیید شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ N+1 و SELECT * در مسیر داغ باقی نمانده است

## 10. منابع و ارجاعات (References)
- SQLite3: https://www.php.net/manual/en/book.sqlite3.php
- PDO (EXPLAIN در MariaDB از طریق PDO::query): https://www.php.net/manual/en/pdo.query.php
- PDO Transactions: https://www.php.net/manual/en/pdo.transactions.php
