# R-47 — Migration System

## 1. هدف (Purpose)
سیستم مهاجرت نسخه‌بندی‌شده برای شمای پایگاه‌داده: فایل‌های migration، Runner با ثبت وضعیت در جدول `migrations`، فرمان وضعیت (status) و Rollback امن — بر پایه‌ی scaffold `Pure\Db\Migrator` و بدون ابزار خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای همه‌چیز با `bin/php` با افزونه‌ی pdo_mysql
- scaffoldها: `scaffolds/migrator.php` (کلاس `Pure\Db\Migrator`)، `scaffolds/pdo-factory.php`، `scaffolds/transaction-manager.php`
- پایگاه‌داده: MariaDB پورت 13306 (توجه: `pdo_sqlite` در sandbox غایب است)
- تمام فایل‌ها با `declare(strict_types=1);`
- امنیت خط پایه: بدون `eval/exec/shell_exec/system/passthru/proc_open/popen`

## 3. مفهوم (Concept)
هر migration یک فایل PHP با دو متد `up(PDO $pdo): void` و `down(PDO $pdo): void` است. Runner سه کار می‌کند:
1. جدول ثبت `migrations(name VARCHAR PRIMARY KEY, ran_at)` را تضمین می‌کند.
2. فایل‌های `migrations/*.php` را به ترتیب نام نسخه‌ای (لغت‌نگار) اجرا می‌کند؛ فقط موارد اجرانشده.
3. هر گام موفق در جدول ثبت می‌شود ⇒ اجرای دوباره بی‌اثر (idempotent).
Rollback آخرین نسخه‌ی اجراشده را برمی‌گرداند: اجرای `down` + حذف ردیف ثبت. Status فهرست فایل‌ها با وضعیت `[ran]` یا `[pending]` می‌دهد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| فایل PHP + جدول ثبت | بدون ابزار خارجی، قابل بازبینی، down صریح | نگه‌داری دستی down | ✅ انتخاب این Recipe |
| فایل SQL خام + شماره | ساده‌تر | منطق شرطی و rollback سخت‌تر | ⚠️ |
| ابزار خارجی (Phinx و مانند آن) | امکانات کامل | نقض «بدون وابستگی خارجی» | ❌ |
| حذف و ساخت مجدد شِما | سریع در dev | تخریب داده | ❌ ممنوع در عملیات |

## 5. طراحی (Design)
- نام‌گذاری: `001_create_users.php`، `002_add_index_orders.php` (ترتیب لغت‌نگار = ترتیب اجرا).
- `Pure\Db\Migrator` با سازنده‌ی `(PDO, مسیر پوشه migrations)` و متدهای نمونه‌ای `migrate()`, `rollback()`, `status()` (رفع M2-class: صدا زدن استاتیک مثل `Migrator::status()` توهم API است).
- هر `up` در تراکنش اجرا می‌شود؛ شکست ⇒ بازگشت همان گام و توقف.
- توجه: DDL در MySQL تراکنش‌پذیر کامل نیست (implicit commit)؛ پس گام‌ها باید کوچک و مستقل باشند.
- فرمان‌ها از CLI فقط به‌صورت enum معتبر (`migrate|rollback|status`) پذیرفته می‌شوند؛ هیچ رشته‌ای از CLI به SQL نمی‌رود.

## 6. پیاده‌سازی (Implementation)

### گام ۱: یک Migration نمونه — `migrations/001_create_users.php`
```php
<?php
declare(strict_types=1);

use PDO;

return new class {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS users');
    }
};
```

### گام ۲: Runner CLI — `bin/devtools/migrate.php`
```php
<?php
declare(strict_types=1);

require __DIR__ . '/../../scaffolds/pdo-factory.php';
require __DIR__ . '/../../scaffolds/migrator.php';

use Pure\Db\Migrator;
use Pure\Db\PDOFactory;

$pdo = PDOFactory::fromConfig([
    'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306, 'database' => 'app',
    'username' => 'app', 'password' => getenv('DB_PASS') ?: '', 'charset' => 'utf8mb4',
]);
$m = new Migrator($pdo, __DIR__ . '/../../migrations');

$cmd = $argv[1] ?? 'status';
if (!in_array($cmd, ['migrate', 'rollback', 'status'], true)) {
    fwrite(STDERR, "فرمان نامعتبر؛ مجاز: migrate|rollback|status\n");
    exit(1);
}

switch ($cmd) {
    case 'migrate':
        echo $m->migrate() ? "migrate: ok\n" : "migrate: no pending\n";
        break;
    case 'rollback':
        echo $m->rollback() ? "rollback: ok\n" : "rollback: nothing\n";
        break;
    case 'status':
        foreach ($m->status() as $line) {
            echo $line, PHP_EOL;
        }
        break;
}
```

### گام ۳: خروجی استاندارد status — قالب قراردادی
```php
<?php
declare(strict_types=1);

// قالب مورد انتظار هر خط از متد status() روی نمونه‌ی Migrator (رفع M2-class: status متد نمونه‌ای است):
// "001_create_users.php [ran]"
// "002_add_index_orders.php [pending]"
// هیچ رشته‌ای از ورودی کاربر در این خروجی ترکیب نمی‌شود.
```

## 7. مثال استفاده (Usage)
```bash
export DB_PASS='...'
bin/php bin/devtools/migrate.php status
bin/php bin/devtools/migrate.php migrate
bin/php bin/devtools/migrate.php rollback
```
خروجی انتظاری:
```
001_create_users.php [pending]
migrate: ok
001_create_users.php [ran]
rollback: ok
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- MySQL DDL تراکنش‌پذیر کامل نیست؛ هر گام باید کوچک، مستقل و قابل تکرار باشد.
- `pdo_sqlite` غایب است؛ تست با MariaDB پورت 13306 یا درایور `SQLite3` بومی.
- پردازش‌ها ephemeral هستند؛ منبع حقیقت فقط جدول `migrations` است، نه فایل‌های موقت.
- `down` تضمین بازگشت داده نیست؛ `DROP` داده را نابود می‌کند — قبل از rollback نسخه‌ی پشتیبان بگیرید.
- توابع ممنوع استفاده نشده‌اند؛ فایل‌های migration فقط از پوشه‌ی ثابت و نام whitelist‌شده خوانده می‌شوند.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون ورودی SQL از CLI، ثبت وضعیت با کلید یکتا)
- [ ] اجرای دوباره idempotent است و status/rollback کار می‌کند

## 10. منابع و ارجاعات (References)
- php.net — `PDO::exec`: https://www.php.net/manual/en/pdo.exec.php
- php.net — `glob`: https://www.php.net/manual/en/function.glob.php
- php.net — `in_array`: https://www.php.net/manual/en/function.in-array.php
