# P-11 — PDO Performance

## 1. هدف (Purpose)
افزایش کارایی لایه‌ی دیتابیس با PDO: استفاده‌ی مجدد از Prepared Statement، تنظیم `EMULATE_PREPARES=false`، و انتخاب درست حالت fetch — با benchmark نسبی و ارجاع به `scaffolds/pdo-factory.php`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با درایور `pdo_mysql` (MariaDB در این sandbox) و اجرا با `bin/php`.
- مطالعه‌ی `scaffolds/pdo-factory.php` (کلاس `Pure\Db\PDOFactory`).
- دسترسی به MariaDB؛ اگر موجود نیست، اسکریپت به‌صورت ایمن skip می‌شود.

## 3. مفهوم (Concept)
سه اهرم اصلی کارایی PDO:
1) **Reuse**: `prepare` یک بار و `execute` هزار بار. هر prepare سمت سرور هزینه‌ی پارس و طرح اجرا دارد؛ در حلقه، prepare مکرر یعنی دوباره‌کاری کامل.
2) **EMULATE_PREPARES=false**: prepare واقعی سمت سرور؛ یک بار پارس، رفتار پارامتر درست، و جلوگیری از چندی از سناریوهای تزریق مرتبط با شبیه‌سازی در charsetهای خاص. شبیه‌سازی فقط در محیط‌های خاص (بدون پشتیبانی سرور) توصیه می‌شود.
3) **حالت fetch**: `FETCH_ASSOC` معمولاً ارزان‌تر از `FETCH_OBJ` است (ساخت آبجکت هزینه دارد)؛ `FETCH_NUM` در برخی سناریوها کمی سریع‌تر است اما خوانایی را می‌کاهد. برای مجموعه‌های بزرگ، fetch ردیف‌به‌ردیف (P-06) را به `fetchAll` ترجیح دهید.
نکته‌ی sandbox: `pdo_sqlite` غایب است؛ در توسعه‌ی محلی از SQLite3 استفاده کنید اما سنجش PDO روی MariaDB انجام می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| انتخاب | سود | هزینه | توصیه |
|---|---|---|---|
| prepare یک‌بار + execute مکرر | حذف پارس تکراری | نگهداری یک شیء statement | همیشه در حلقه |
| prepare در هر تکرار | سادگی ظاهری | پارس + طرح اجرا در هر بار | پرهیز |
| `EMULATE_PREPARES=false` | امنیت + پارس سمت سرور | یک round-trip اضافه در prepare | Production |
| `EMULATE_PREPARES=true` | سازگاری گسترده | پارس در هر execute به‌صورت رشته‌ای | استثنا |
| `FETCH_ASSOC` | سرعت + خوانایی | کوچک‌تر از آبجکت نیست | پیش‌فرض |
| `FETCH_OBJ` | دستور typeof ساده‌تر | هزینه‌ی ساخت آبجکت | فقط لایه‌ی Hydrate |

## 5. طراحی (Design)
- `PDOFactory` (scaffolds/pdo-factory.php) گزینه‌های ثابت: `ERRMODE_EXCEPTION`، `EMULATE_PREPARES=false`، `DEFAULT_FETCH_MODE=FETCH_ASSOC`.
- Repositoryها statement را در طول یک فرآیند کش می‌کنند (per-process؛ حافظه‌ی مشترک بین Requestها وجود ندارد).
- benchmark دو سناریو: insert تکراری (reuse در برابر re-prepare) و SELECT با دو حالت fetch.
- اسکریپت بدون سرور با پیام skip خاتمه می‌یابد تا «اجراشدنی با bin/php» حفظ شود.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// benchmark PDO — اجرا: bin/php pdo-bench.php (نیازمند MariaDB و BENCH_DSN)
$dsn = getenv('BENCH_DSN') ?: '';
if ($dsn === '' || !in_array('mysql', \PDO::getAvailableDrivers(), true)) {
    echo "skipped: درایور PDO MySQL یا BENCH_DSN موجود نیست — روی MariaDB اجرا کنید\n";
    exit(0);
}
$pdo = new \PDO($dsn, getenv('BENCH_USER') ?: 'root', getenv('BENCH_PASS') ?: '', [
    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
    \PDO::ATTR_EMULATE_PREPARES => false, // prepare واقعی سمت سرور
    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
]);
$pdo->exec('DROP TABLE IF EXISTS p11');
$pdo->exec('CREATE TABLE p11(u INT NOT NULL, v INT NOT NULL)');
$pdo->query('SELECT 1')->fetchAll(); // warmup: گرم‌کردن اتصال و executor الزامی است
// الف) Reuse در برابر prepare مکرر — ۲۰۰۰ درج
$stmt = $pdo->prepare('INSERT INTO p11(u, v) VALUES(?, ?)'); // یک بار prepare
$t = hrtime(true);
for ($i = 0; $i < 2000; $i++) { $stmt->execute([$i % 100, $i]); }
$dReuse = hrtime(true) - $t;
$t = hrtime(true);
for ($i = 0; $i < 2000; $i++) { $s = $pdo->prepare('INSERT INTO p11(u, v) VALUES(?, ?)'); $s->execute([$i % 100, $i]); }
$dRePrep = hrtime(true) - $t;
// ب) FETCH_ASSOC در برابر FETCH_OBJ روی ۲۰۰۰ سطر
$t = hrtime(true);
foreach ($pdo->query('SELECT u, v FROM p11') as $row) { $x = $row['v']; }
$dAssoc = hrtime(true) - $t;
$t = hrtime(true);
foreach ($pdo->query('SELECT u, v FROM p11', \PDO::FETCH_OBJ) as $row) { $x = $row->v; }
$dObj = hrtime(true) - $t;
printf("insert: reuse=1.00x | re-prepare=%.2fx\n", $dRePrep / $dReuse);
printf("fetch : assoc=1.00x | obj=%.2fx\n", $dObj / $dAssoc);
$stmt = null; // آزادسازی صریح statement پس از پایان batch
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی معتبر است.
```

## 7. مثال استفاده (Usage)

```bash
export BENCH_DSN='mysql:host=127.0.0.1;dbname=test;charset=utf8mb4'
bin/php pdo-bench.php
```

خروجی انتظاری (نسبت‌ها تیپیکال است):

```text
insert: reuse=1.00x | re-prepare=1.35x
fetch : assoc=1.00x | obj=1.12x
```

| سناریو | پایه | جایگزین | نسبت تیپیکال |
|---|---|---|---|
| درج ۲۰۰۰ رکورد | prepare یک‌بار | prepare در هر تکرار | re-prepare ≈ 1.2x تا 1.6x |
| SELECT ۲۰۰۰ سطر | FETCH_ASSOC | FETCH_OBJ | obj ≈ 1.05x تا 1.2x |
| SELECT ۲۰۰۰ سطر | FETCH_ASSOC | FETCH_NUM | num ≈ 0.95x تا 1.0x |

## 8. محدودیت‌ها و هشدارها (Limitations)
- درایور/سرور متفاوت (MariaDB در برابر SQLite3) نسبت‌ها را تغییر می‌دهد؛ فقط نسبیت در همان محیط معتبر است.
- sandbox فاقد حافظه‌ی مشترک بین Requestها و با پروسه‌های ephemeral است؛ کش statement فقط در طول یک پروسه معنا دارد.
- `EMULATE_PREPARES=false` با برخی توابع خاص MySQL محدودیت دارد (مثل LIMIT پارامتری در نسخه‌های قدیمی).
- اتصال شبکه‌ی کدرم در sandbox می‌تواند نویز بدهد؛ پاس‌ها را تکرار و بهترین زمان را گزارش کنید.
- در sandbox بدون MariaDB اسکریپت skip می‌شود — این رفتار عمدی و ایمن است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] در حلقه‌ها هیچ prepare تکراری باقی نمانده است

## 10. منابع و ارجاعات (References)
- PDO Prepared statements: https://www.php.net/manual/en/pdo.prepared-statements.php
- PDO::setAttribute: https://www.php.net/manual/en/pdo.setattribute.php
- PDO::FETCH_ASSOC / FETCH_OBJ: https://www.php.net/manual/en/pdostatement.fetch.php
