# C-12 — PDO Connection Factory

## 1. هدف (Purpose)
این سند مرجع ساخت اتصال پایگاه‌داده در معماری Pure است: تولید `PDO` از آرایه‌ی Config با گزینه‌های امن به‌صورت پیش‌فرض، پشتیبانی از MySQL/MariaDB و PostgreSQL، اتصال Lazy با `LazyPDO` و پوشش نکته‌ی خاص sandbox برای SQLite. نتیجه: یک نقطه‌ی واحد برای اتصال که در Repository/Migrator/Seeder تکرار نمی‌شود و هیچ اتصالی پیش از نیاز واقعی باز نمی‌شود. پیاده‌سازی مرجع: `scaffolds/pdo-factory.php`.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.1 با پسوندهای `pdo` و `pdo_mysql`؛ اجرا فقط با `bin/php`.
- کپی `scaffolds/pdo-factory.php` در `src/Pure/Db/PDOFactory.php` (نگاشت namespace مطابق PS-02).
- `scaffolds/config.php` (سند PS-03) برای خواندن کلیدهای `db.*`؛ رمز عبور فقط از process env (سند S-43).
- در sandbox: استارت MariaDB کاربر-فضا با `scripts/mariadb-start.sh` (ADR-0002).

## 3. مفهوم (Concept)
اتصال PDO سه مؤلفه دارد: DSN، credentials و options. تصمیم‌های کلیدی سند:
1. `ERRMODE_EXCEPTION`: خطای SQL باید Exception بدهد تا catchable و loggable باشد؛ حالت خاموشِ پیش‌فرض PDO ضدالگوی خطاست.
2. `EMULATE_PREPARES=false`: prepared statement واقعی سمت سرور — جداسازی کامل SQL/داده و مقاوم در برابر Charset Injection (سند S-22).
3. `LazyPDO`: wrapper سبک که تا اولین فراخوانی اتصال واقعی نمی‌سازد؛ صفحاتِ بدون DB هزینه‌ی handshake و auth را نمی‌پردازند (الگوی Lazy سند P-13).
4. Charset با `SET NAMES ?` به‌صورت prepared ست می‌شود، نه با concat بدون اعتبارسنجی در DSN.
5. `sqlite` در Factory عمداً مسدود است؛ در بیلد استاتیک sandbox معمولاً `pdo_sqlite` وجود ندارد (§8) و مسیر درست `SQLite3` خام یا MariaDB کاربر-فضاست.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| اتصال فوری در Boot | خطای credential زودتر دیده می‌شود | هر درخواستِ بدون DB هم connect می‌کند | رد |
| Lazy با LazyPDO | حذف connect بی‌دلیل | خطای اتصال تا اولین کوئری پنهان است؛ با type-hint \\PDO سازگار نیست | پیش‌فرض فقط برای فراخوانی‌های خام PDO |
| Singleton سراسری PDO | دسترسی ساده | پنهان‌سازی وابستگی؛ تست‌پذیری پایین | رد — Factory + تزریق |
| دو اتصال read/write | مقیاس‌پذیری خواندن | پیچیدگی تراکنش و replication lag | خارج از محدوده |
| `SQLite3` خام به‌جای PDO | در sandbox موجود است | API متفاوت؛ binding دستی | فقط SQLite محلی (ADR-0005) |

مقایسه با جایگزین کل: Doctrine DBAL abstraction کامل با چند پلتفرم دارد اما وابستگی خارجی است و سیاست «صفر وابستگی» (ADR-0001) را می‌شکند؛ `PDOFactory` ما کمتر از ۱۳۰ خط است و فقط دو DSN امن تولید می‌کند.

## 5. طراحی (Design)
```
Config (db.driver, db.host, db.unix_socket, db.database, db.charset)
   │
   ▼
PDOFactory::fromConfig(cfg) ── match(driver)
   ├─ mysql/mariadb ─► DSN با host/port یا unix_socket
   ├─ pgsql/postgres ─► DSN host/port/dbname
   └─ sqlite ─► RuntimeException (راهنما → §8)
   │  + safeOptions(): ERRMODE_EXCEPTION، EMULATE_PREPARES=false، FETCH_ASSOC، TIMEOUT=5
   ▼
PDO (mysql) ─► SET NAMES ? (prepared) + sql_mode STRICT_ALL_TABLES
PDOFactory::lazy(cfg) ─► LazyPDO(closure) ─► inner() ??= fromConfig(cfg)
```
تصمیم‌ها: (۱) Factory فقط static و stateless است؛ هیچ state سراسری ندارد. (۲) `unix_socket` پشتیبانی می‌شود چون MariaDB sandbox با socket auth کار می‌کند (`mariadbViaSocket`). (۳) timeout اتصال ۵ ثانیه تا درخواست‌ها روی اتصال مرده قفل نشوند. (۴) `LazyPDO` متدهای پرکاربرد را type-safe دارد و بقیه با `__call` پاس می‌شوند.

## 6. پیاده‌سازی (Implementation)
کد کامل در `scaffolds/pdo-factory.php`؛ هسته‌ی آن:

```php
<?php
declare(strict_types=1);

namespace Pure\Db;

final class PDOFactory
{
    /** ساخت اتصال از Config؛ در sandbox فقط mysql/mariadb/pgsql معتبرند */
    public static function fromConfig(array $c): \PDO
    {
        $driver = $c['driver'] ?? 'mysql';
        $dsn = match ($driver) {
            'mysql', 'mariadb' => self::mysqlDsn($c),
            'pgsql', 'postgres' => self::pgsqlDsn($c),
            'sqlite' => throw new \RuntimeException(
                'pdo_sqlite در بیلد استاتیک موجود نیست؛ از SQLite3 استفاده کنید یا MariaDB راه‌اندازی کنید'),
            default => throw new \RuntimeException("unsupported driver: {$driver}"),
        };
        $pdo = new \PDO($dsn, $c['username'] ?? null, $c['password'] ?? null, self::safeOptions($driver));
        if ($driver === 'mysql' && isset($c['charset'])) {
            $pdo->prepare('SET NAMES ?')->execute([$c['charset']]); // prepared تا Charset Injection رخ ندهد
        }
        return $pdo;
    }

    private static function mysqlDsn(array $c): string
    {
        if (!empty($c['unix_socket'])) {
            return 'mysql:unix_socket=' . $c['unix_socket'] . ';dbname=' . $c['database'];
        }
        return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $c['host'] ?? '127.0.0.1', (int) ($c['port'] ?? 3306),
            $c['database'] ?? '', $c['charset'] ?? 'utf8mb4');
    }

    private static function safeOptions(string $driver): array
    {
        $opts = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,   // خطا = Exception
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,            // prepared واقعی سمت سرور
            \PDO::ATTR_STRINGIFY_FETCHES => false,
            \PDO::ATTR_TIMEOUT => 5,
        ];
        if ($driver === 'mysql') {
            $opts[\PDO::MYSQL_ATTR_INIT_COMMAND] = "SET sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'";
        }
        return $opts;
    }
}
```

`LazyPDO` در همان فایل: `inner()` با `??=` اتصال را دقیقاً یک‌بار می‌سازد و `__call` بقیه‌ی متدها را به PDO داخلی پاس می‌دهد — اما `LazyPDO` زیرکلاس `\PDO` نیست. هشدار: LazyPDO با کامپوننت‌های تایپ‌دار \PDO سازگار نیست؛ برای آن‌ها از fromConfig() استفاده کنید. lazy() فقط برای فراخوانی‌های خام PDO است.

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "src/autoload.php";
use Pure\Db\PDOFactory;
$pdo = PDOFactory::mariadbViaSocket([
  "socket" => "run/mariadb/mariadb.sock", "database" => "app",
]);
echo "version=", $pdo->query("SELECT VERSION() AS v")->fetch()["v"], "\n";
$lazy = PDOFactory::lazy(["driver" => "mysql", "host" => "127.0.0.1", "database" => "app"]);
echo "lazy-ok=", $lazy->prepare("SELECT 1")->execute() ? "true" : "false", "\n";
'
```
خروجی انتظاری: `version=11.4.x-MariaDB` و سپس `lazy-ok=true`. نکته: اتصال `lazy` تا لحظه‌ی `prepare` هنوز باز نشده بود؛ اجرای `bin/php` بدون کوئری، هیچ اتصالی به DB باز نمی‌کند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- **sandbox**: بیلد استاتیک `gnu-bulk` معمولاً پسوند `pdo_sqlite` ندارد. برای SQLite محلی از `new SQLite3(':memory:')` یا `new SQLite3('data/app.db')` استفاده کنید (ADR-0005)؛ برای SQL کامل، MariaDB کاربر-فضا را با `scripts/mariadb-start.sh` استارت کنید (پورت 13306، socket auth، تنظیم `LD_LIBRARY_PATH` داخل همان اسکریپت).
- datadir MariaDB ماندگار است اما پردازش در هر نشست دوباره استارت می‌شود؛ پس اتصال دائمی بین نشست‌ها بی‌معناست و `PDO::ATTR_PERSISTENT` را استفاده نکنید.
- PostgreSQL در sandbox نصب نیست؛ DSN pgsql برای استقرار واقعی است و اینجا تست نمی‌شود.
- `EMULATE_PREPARES=false` یعنی prepared سمت سرور؛ روی MySQLهای خیلی قدیمی `LIMIT ?` ممکن است خطا بدهد — روی MariaDB 10+ مشکلی نیست.
- هشدار: LazyPDO با کامپوننت‌های تایپ‌دار \PDO سازگار نیست (TransactionManager، QueryBuilder، EntityRepository امضای `\PDO` دارند)؛ برای آن‌ها از fromConfig() استفاده کنید. lazy() فقط برای فراخوانی‌های خام PDO است.
- امنیت خط پایه: همه‌ی کوئری‌های این لایه prepared یا ثابت‌اند؛ توابع ممنوع (`eval/exec/shell_exec/system/passthru/proc_open/popen`) هیچ کاربردی در ساخت اتصال ندارند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط پسوندهای core: pdo و pdo_mysql)
- [ ] سازگار با PHP 8.x (match، readonly، constructor promotion)
- [ ] اجراشدنی با bin/php
- [ ] امن (ERRMODE_EXCEPTION، EMULATE_PREPARES=false، SET NAMES prepared)
- [ ] Lazy: هیچ اتصالی پیش از اولین کوئری باز نمی‌شود

## 10. منابع و ارجاعات (References)
- php.net/manual/book.pdo.php — اتصال و DSN
- php.net/manual/pdo.setattribute.php — ERRMODE و EMULATE_PREPARES
- php.net/manual/ref.pdo-mysql.connection.php — DSN MySQL و unix_socket
- `scaffolds/pdo-factory.php` — پیاده‌سازی کامل `PDOFactory` و `LazyPDO`
- ADR-0002 و ADR-0005 — بیلد استاتیک و تصمیم SQLite3
- سند C-13 (Transaction Manager) و سند C-15 (Repository) — مصرف‌کنندگان این اتصال
