# C-16 — Migration Runner

## 1. هدف (Purpose)
مدیریت تغییر ساختار پایگاه‌داده به‌صورت نسخه‌بندی‌شده: هر تغییر در یک فایل PHP با `up`/`down`، اجرای خودکار مهاجرت‌های اجرانشده به‌ترتیب، ثبت وضعیت در جدول `migrations` و امکان rollback. نتیجه: schema پروژه قابل بازتولید در هر محیط است (sandbox، توسعه، تولید) بدون SQL دستی. پیاده‌سازی مرجع: `scaffolds/migrator.php` (کلاس `Pure\Db\Migrator`).

## 2. پیش‌نیازها (Prerequisites)
- سند C-12 (اتصال PDO از `PDOFactory`).
- کپی `scaffolds/migrator.php` در `src/Pure/Db/Migrator.php`.
- پوشه‌ی `src/App/Database/Migrations/` با اجازه‌ی نوشتن برای تولید فایل جدید.
- sandbox: MariaDB کاربر-فضا با `scripts/mariadb-start.sh`؛ DDL فقط روی موتور InnoDB/XtraDB.

## 3. مفهوم (Concept)
هر مهاجرت یک فایل PHP است که آرایه‌ای با کلیدهای `name` (یکتا)، `up` و `down` (دو callable با امضای `fn(PDO $pdo): void`) برمی‌گرداند. Migrator:
1. جدول ردیابی `migrations(id, name UNIQUE, ran_at)` را در صورت نبود می‌سازد.
2. فایل‌های `*.php` پوشه را به‌ترتیب نام فایل مرتب می‌کند — پس پیشوند عددی (`001_`, `002_`, …) ترتیب اجرا را تعیین می‌کند.
3. نام هر فایل را با سطرهای جدول `migrations` تطبیق می‌دهد و فقط مهاجرت‌های جدید را اجرا می‌کند (Idempotent).
4. ثبت هر مهاجرت بلافاصله پس از `up` انجام می‌شود؛ اجرا **خارج از تراکنش** است چون در MySQL/MariaDB هر DDL تراکنش جاری را implicit commit می‌کند — rollback دستی پس از شکست DDL بی‌معناست، پس هر فایل باید خودش idempotent بنویسد (`IF NOT EXISTS`).

`rollback(n)` آخرین n مهاجرت اجراشده را به‌ترتیب معکوس با `down` برمی‌گرداند و ردیفش را از `migrations` حذف می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک | تصمیم |
|---|---|---|---|
| SQL دستی در هر محیط | بدون ابزار | drift بین محیط‌ها؛ غیرقابل بازتولید | رد |
| فایل PHP با up/down + جدول ردیابی | بازتولیدپذیر؛ rollback؛ بدون وابستگی | DDL تراکنشی نیست در MySQL | انتخاب |
| ترتیب بر اساس timestamp طولانی | درج در وسط ممکن | سردرگمی ترتیب؛ ساعت/منطقه | رد — پیشوند عددی ساده |
| ابزار جانبی (Phinx/Doctrine Migrations) | CLI کامل | وابستگی خارجی (ADR-0001) | رد |

مقایسه با جایگزین کل: فرمت SQL خام (فایل `.sql`) ساده‌تر است اما rollback و validation ساختار را از دست می‌دهد؛ فرمت PHP ما با `require` بارگذاری و با `is_callable` اعتبارسنجی می‌شود — فایل خراب پیام خطای صریح می‌دهد.

## 5. طراحی (Design)
```
src/App/Database/Migrations/
 ├─ 001_create_users.php      ─ name: 001_create_users
 ├─ 002_add_status_column.php ─ name: 002_add_status_column
 └─ 003_create_sessions.php

CLI (bin/migrate)
 ├─ migrate  ─► Migrator->migrate(): اجرای اجرانشده‌ها به‌ترتیب + ثبت ran_at
 ├─ rollback ─► Migrator->rollback(1): down آخرین مهاجرت + حذف ردیف
 └─ status   ─► Migrator->status(): نام، ran_at، y(bool) برای همه‌ی فایل‌ها
```
تصمیم‌ها: (۱) نام منطقی مهاجرت مستقل از نام فایل است اما قرارداد «نام فایل = نام مهاجرت» پیشنهاد می‌شود. (۲) `status` فایل‌های اجرانشده را با `y=false` نشان می‌دهد. (۳) فایل گم‌شده در rollback رد می‌شود نه خطای مرگبار. (۴) CLI هیچ ورودی کاربری به SQL نمی‌دهد.

## 6. پیاده‌سازی (Implementation)
نمونه‌ی فایل مهاجرت (`src/App/Database/Migrations/001_create_users.php`):

```php
<?php
declare(strict_types=1);

use PDO;

/** مهاجرت نمونه: هر دو مسیر up/down باید idempotent باشند */
return [
    'name' => '001_create_users',
    'up' => function (PDO $pdo): void {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  email VARCHAR(190) NOT NULL UNIQUE,
  name VARCHAR(100) NOT NULL,
  status ENUM('active','blocked') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
    },
    'down' => function (PDO $pdo): void {
        $pdo->exec('DROP TABLE IF EXISTS users');
    },
];
```

CLI سبک (`bin/migrate`) با whitelist کاماند:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use Pure\Db\Migrator;
use Pure\Db\PDOFactory;

$cmd = $argv[1] ?? 'status';
if (!in_array($cmd, ['migrate', 'rollback', 'status'], true)) {
    throw new RuntimeException("unknown command: {$cmd}"); // whitelist
}
$pdo = PDOFactory::mariadbViaSocket(['socket' => 'run/mariadb/mariadb.sock', 'database' => 'app']);
$m = new Migrator($pdo, __DIR__ . '/../src/App/Database/Migrations');

match ($cmd) {
    'migrate'  => printf("applied=%d\n", $m->migrate()),
    'rollback' => printf("reverted=%d\n", $m->rollback((int) ($argv[2] ?? 1))),
    'status'   => array_map(fn (array $s) => printf("%s %s %s\n",
                    $s['y'] ? '[x]' : '[ ]', $s['name'], $s['ran_at'] ?? 'pending'), $m->status()),
};
```

هسته‌ی Migrator در `scaffolds/migrator.php`: `files()` با `glob` + `sort`، `load()` با `require` و اعتبارسنجی `name/up/down`، `migrate()` با تطبیق نام‌های اجراشده و `INSERT INTO migrations` با prepared statement، `rollback()` معکوس با `DELETE FROM migrations WHERE name = ?`.

## 7. مثال استفاده (Usage)
```bash
bin/php bin/migrate status    # [ ] 001_create_users  pending
bin/php bin/migrate migrate   # applied=3
bin/php bin/migrate status    # [x] 001_create_users  2025-01-01 10:00:00 …
bin/php bin/migrate rollback  # reverted=1 (اجرای down برای 003)
bin/php bin/migrate migrate   # applied=1 (فقط 003 دوباره اجرا می‌شود)
```
خروجی انتظاری: اجرای دومِ `migrate` باید `applied=0` بدهد (idempotency)؛ `status` همیشه فهرست کامل فایل‌ها را با وضعیت نشان می‌دهد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- DDL در MySQL/MariaDB تراکنشی نیست؛ شکست وسط فایل multi-statement می‌تواند نیمه‌وضعیت بگذارد — هر مهاجرت را کوچک و اتمی بنویسید.
- rollback فایل گمشده را رد می‌کند: فایل مهاجرتِ اجراشده را هرگز از مخزن پاک نکنید.
- در sandbox پردازش MariaDB هر نشست دوباره استارت می‌شود ولی datadir ماندگار است؛ جدول `migrations` بین نشست‌ها می‌ماند.
- SQLite با PDO در sandbox نیست (سند C-12 §8)؛ اگر schema را با `SQLite3` خام می‌سازید، Migrator را به یک wrapper PDO-like وصل نکنید — dialect را جدا نگه دارید.
- امنیت: فایل‌های مهاجرت فقط از مسیر مخزن با `require` بارگذاری می‌شوند (نه ورودی کاربر)؛ توابع ممنوع استفاده نشده‌اند؛ مقادیر ثبت وضعیت prepared است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (require از مسیر مخزن، prepared برای ثبت وضعیت، whitelist کاماند CLI)
- [ ] Idempotent: اجرای دوباره migrate هیچ کاری نکند (applied=0)

## 10. منابع و ارجاعات (References)
- php.net/manual/function.glob.php — فهرست فایل‌های مهاجرت با sort
- php.net/manual/function.require.php — بارگذاری و اعتبارسنجی فایل مهاجرت
- php.net/manual/pdo.prepare.php — ثبت وضعیت با prepared statement
- `scaffolds/migrator.php` — پیاده‌سازی کامل `Migrator::migrate/rollback/status`
- سند C-12 (اتصال)، سند C-17 (Seeder پس از migrate)، ADR-0008 (امنیت)
