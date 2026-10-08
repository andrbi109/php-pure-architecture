# R-48 — Seeder System

## 1. هدف (Purpose)
سیستم داده‌ی اولیه (Seeder) با وابستگی صریح بین seederها، اجرای idempotent (اجرای دوباره بی‌اثر) و گزارش نتیجه — برای پرکردن جداول پایه در توسعه و تست، بدون آلوده‌کردن داده‌ی عملیاتی و بدون وابستگی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- scaffoldها: `scaffolds/pdo-factory.php`، `scaffolds/transaction-manager.php`، `scaffolds/ulid.php`؛ پایگاه‌داده: MariaDB پورت 13306 و افزونه‌ی pdo_mysql (توجه: `pdo_sqlite` در sandbox غایب است)
- تمام فایل‌ها با `declare(strict_types=1);` و امنیت خط پایه: بدون توابع ممنوع (`eval/exec/shell_exec/system/passthru/proc_open/popen`)

## 3. مفهوم (Concept)
- **Dependency**: هر seeder (کلاسی که داده‌ی پایه را درج می‌کند) پیش‌نیازهایش را با `depends(): array` اعلام می‌کند؛ Runner ترتیب را با پیمایش توپولوژیک (DFS) تضمین می‌کند و حلقه را با خطای صریح می‌شکند.
- **Idempotency**: جدول ثبت `seeders(name, ran_at)` نگه می‌شود؛ seeder اجراشده دیگر اجرا نمی‌شود (`skipped`) و درج‌ها با `INSERT IGNORE` از تکرار جلوگیری می‌کنند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| جدول ثبت + وابستگی صریح | تکرارپذیر، ترتیب روشن، حلقه قابل تشخیص | نگه‌داری گراف وابستگی | ✅ انتخاب این Recipe |
| ترتیب بر اساس نام فایل | ساده | وابستگی پنهان و شکننده | ❌ |
| TRUNCATE و پرکردن مجدد | همیشه تمیز | تخریب داده‌ی محیط | ⚠️ فقط dev |

## 5. طراحی (Design)
- اینترفیس `Seeder`: `name(): string`، `depends(): array`، `run(PDO $pdo): int` (تعداد ردیف درج‌شده).
- Runner: `add(Seeder)`، `resolveOrder(): array`، `run(PDO $pdo): array` (نقشه‌ی name ⇒ `inserted:N|skipped`)؛ جدول `seeders` خودکار تضمین می‌شود و درج‌ها فقط با Prepare Statement و بدون ورودی CLI در SQL.

## 6. پیاده‌سازی (Implementation)

### گام ۱: اینترفیس و نمونه seeder — `src/Seed/Seeder.php` و `src/Seed/UserSeed.php`
```php
<?php
declare(strict_types=1);

namespace App\Seed;
use PDO;

interface Seeder
{
    public function name(): string;
    /** @return string[] نام seederهای پیش‌نیاز */
    public function depends(): array;
    /** @return int تعداد ردیف درج‌شده */
    public function run(PDO $pdo): int;
}
```
```php
<?php
declare(strict_types=1);

namespace App\Seed;
use PDO;

final class UserSeed implements Seeder
{
    public function name(): string { return 'user'; }
    public function depends(): array { return []; } // جدول users با Migration (R-47) ساخته می‌شود
    public function run(PDO $pdo): int
    {
        $st = $pdo->prepare('INSERT IGNORE INTO users (name) VALUES (?)');
        $n = 0;
        foreach (['Zahra', 'Ali', 'Maryam'] as $user) {
            $st->execute([$user]);
            $n += $st->rowCount();
        }
        return $n;
    }
}
```

### گام ۲: Runner و فرمان اجرا — `src/Seed/SeedRunner.php` و `bin/devtools/seed.php`
```php
<?php
declare(strict_types=1);

namespace App\Seed;
final class SeedRunner
{
    /** @var array<string, Seeder> */
    private array $seeders = [];
    public function add(Seeder $s): void
    {
        $this->seeders[$s->name()] = $s;
    }
    /** @return string[] ترتیب توپولوژیک */
    public function resolveOrder(): array
    {
        $order = [];
        $visiting = [];
        $visit = function (string $name) use (&$visit, &$order, &$visiting): void {
            if (in_array($name, $order, true)) return;
            if (isset($visiting[$name])) throw new \RuntimeException('حلقه‌ی وابستگی در: ' . $name);
            $visiting[$name] = true;
            foreach ($this->seeders[$name]->depends() as $dep) {
                if (!isset($this->seeders[$dep])) throw new \RuntimeException('پیش‌نیاز ناشناخته: ' . $dep);
                $visit($dep);
            }
            unset($visiting[$name]);
            $order[] = $name;
        };
        foreach (array_keys($this->seeders) as $name) $visit($name);
        return $order;
    }
    public function run(\PDO $pdo): array
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS seeders (name VARCHAR(64) PRIMARY KEY, ran_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $sel = $pdo->prepare('SELECT name FROM seeders WHERE name = ?');
        $ins = $pdo->prepare('INSERT INTO seeders (name) VALUES (?)');
        $done = [];
        foreach ($this->resolveOrder() as $name) {
            $sel->execute([$name]);
            if ($sel->fetchColumn() !== false) { $done[$name] = 'skipped'; continue; }
            $done[$name] = 'inserted:' . $this->seeders[$name]->run($pdo);
            $ins->execute([$name]);
        }
        return $done;
    }
}
```
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../../scaffolds/pdo-factory.php';
require __DIR__ . '/../../src/Seed/Seeder.php';
require __DIR__ . '/../../src/Seed/SeedRunner.php';
require __DIR__ . '/../../src/Seed/UserSeed.php';

$pdo = Pure\Db\PDOFactory::fromConfig(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306, 'database' => 'app', 'username' => 'app', 'password' => getenv('DB_PASS') ?: '', 'charset' => 'utf8mb4']);
$runner = new App\Seed\SeedRunner();
$runner->add(new App\Seed\UserSeed());
print_r($runner->run($pdo));
```

## 7. مثال استفاده (Usage)
```bash
export DB_PASS='...'
bin/php bin/devtools/seed.php   # بار دوم اجرا، خروجی skipped می‌شود
```
خروجی انتظاری (بار اول / بار دوم):
```
Array ( [user] => inserted:3 )
Array ( [user] => skipped )
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- seeder فقط برای داده‌ی پایه در dev/test است؛ در محیط عملیاتی با محافظت صریح فعال کنید.
- `INSERT IGNORE` رفتار MySQL است؛ با `SQLite3` باید `INSERT OR IGNORE` نوشته شود.
- وابستگی‌ها باید DAG باشند؛ حلقه ⇒ خطای صریح، نه سکوت.
- `pdo_sqlite` غایب است (تست روی MariaDB پورت 13306)؛ پردازش‌ها ephemeral هستند و وضعیت فقط در DB ماندگار است.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Statements آماده، بدون SQL ساخته‌شده از ورودی CLI)
- [ ] اجرای دوباره idempotent است و ترتیب وابستگی رعایت می‌شود

## 10. منابع و ارجاعات (References)
- php.net — `PDO::prepare`: https://www.php.net/manual/en/pdo.prepare.php
- php.net — `PDOStatement::rowCount`: https://www.php.net/manual/en/pdostatement.rowcount.php
- php.net — `array_keys`: https://www.php.net/manual/en/function.array-keys.php
