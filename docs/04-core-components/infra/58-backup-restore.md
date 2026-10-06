# C-58 — Backup / Restore سبک

## 1. هدف (Purpose)
پشتیبان‌گیری و بازیابی سبک برای SQLite و MySQL/MariaDB و پوشه فایل‌ها، «فقط با PHP خالص»؛ ابزار خط فرمان (mysqldump، sqlite3، tar) و توابع ممنوعه (`exec`، `proc_open`، `shell_exec`، `system`، `passthru`، `popen`) در کد تولیدی جایی ندارند و مسیر Restore گام‌به‌گام روی نسخه کپی تست می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با اکستنشن‌های sqlite3/pdo_sqlite و pdo_mysql
- scaffoldهای `pdo-factory.php`، `file-storage.php`، `config.php`
- اجرا با `bin/php`؛ sandbox بدون حافظه مشترک بین Requestها → زمان‌بندی داخل برنامه یا کرون بیرونی

## 3. مفهوم (Concept)
سه مسیر پشتیبان‌گیری: (۱) **SQLite آنلاین** با `SQLite3::backup()` که کپی صفحه‌به‌صفحه رسمی است و حین فعالیت هم سازگار می‌ماند (کپی ساده فایل فقط وقتی امن است که نویسنده‌ای فعال نباشد)، (۲) **MySQL/MariaDB** با SELECT استریم‌شده (unbuffered) که هر جدول را ردیف‌به‌ردیف خوانده و به INSERTهای متنی در فایل `.sql` می‌نویسد (حافظه مستقل از حجم جدول) و (۳) **فایل‌ها** با کپی بازگشتی دایرکتوری. زمان‌بندی سبک: نشانه‌ی زمانی `.last-run` کنار نسخه‌ها؛ `runSchedule()` اگر فاصله لازم گذشته باشد پشتیبان می‌گیرد و با کرون بیرونی (`bin/php bin/backup.php`) صدا زده می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| SQLite3::backup() | سازگار حین نوشتن؛ سریع؛ رسمی | فقط SQLite | ✅ برای SQLite |
| کپی فایل خام SQLite | ساده‌ترین روش | فقط در سکوت کامل نویسندگان امن است | ⚠️ فقط وقتی سرویس فریز است |
| Dump PHP استریمی برای MySQL | بدون exec؛ حافظه ثابت؛ فایل متنی قابل‌بازخوانی | کندتر از mysqldump؛ View/Trigger را dump نمی‌کند | ✅ انتخاب |
| mysqldump با exec/proc_open | سریع و کامل | توابع ممنوعه؛ مسیر باینری نامطمئن | ❌ ممنوع در کد تولیدی |

مقایسه با جایگزین: خروجی Dump ما فقط داده جدول‌هاست (Schema از Migrationها می‌آید)؛ این محدودیت عمدی است تا Restore همیشه با ترتیب معلوم «Schema اول، داده بعد» انجام شود.

## 5. طراحی (Design)
- `BackupManager` با عملیات `backupSqlite()`، `dumpMysql()`، `backupFiles(dir)` و زمان‌بندی `runSchedule(hours)`.
- نام فایل‌ها: `sqlite-YYYYmmdd-HHMMSS.db`، `mysql-….sql`، `files-…/` در پوشه backup خارج از webroot با مجوز 0770.
- ایمنی SQL: شناسه‌ها با escape بک‌تیک، مقادیر فقط با `PDO::quote`، `SET FOREIGN_KEY_CHECKS=0/1` در ابتدا/انتها و استریم با `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY = false`.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

namespace Pure\Infra;

use PDO;
use RuntimeException;
use SQLite3;

/** پشتیبان‌گیری سبک — فقط PHP خالص؛ بدون exec/proc_open و ابزار خط فرمان. */
final class BackupManager
{
    public function __construct(private readonly string $backupDir, private readonly ?PDO $mysql = null, private readonly ?string $sqlitePath = null) {} // پوشه نسخه خارج از webroot

    /** SQLite آنلاین با API رسمی backup؛ حین فعالیت هم سازگار. */
    public function backupSqlite(): string
    {
        if ($this->sqlitePath === null) { throw new RuntimeException('مسیر SQLite تنظیم نشده'); }
        $dest = $this->targetFile('sqlite', '.db');
        $src = new SQLite3($this->sqlitePath, SQLITE3_OPEN_READONLY); $dst = new SQLite3($dest, SQLITE3_OPEN_CREATE | SQLITE3_OPEN_READWRITE);
        try {
            if (!$src->backup($dst, -1)) { throw new RuntimeException('SQLite3::backup ناموفق'); } // -1: کل دیتابیس
        } finally { $src->close(); $dst->close(); }
        return $dest;
    }
    /** Dump خالص MySQL/MariaDB: SELECT استریم → INSERTهای متنی در .sql */
    public function dumpMysql(): string
    {
        if ($this->mysql === null) { throw new RuntimeException('اتصال MySQL تنظیم نشده'); }
        $this->mysql->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false); // حافظه ثابت
        $file = $this->targetFile('mysql', '.sql');
        if (($fh = fopen($file, 'wb')) === false) { throw new RuntimeException('ساخت فایل dump ناموفق'); }
        fwrite($fh, '-- Pure dump ' . date('c') . "\nSET FOREIGN_KEY_CHECKS=0;\n");
        try {
            $tables = $this->mysql->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $t) {
                $tq = '`' . str_replace('`', '``', (string) $t) . '`'; // escape شناسه
                fwrite($fh, "\n-- table: {$t}\nTRUNCATE {$tq};\n");
                $st = $this->mysql->query("SELECT * FROM {$tq}");
                if ($st === false) { throw new RuntimeException("SELECT ناموفق: {$t}"); }
                while (($row = $st->fetch(PDO::FETCH_ASSOC)) !== false) { // ردیف‌به‌ردیف؛ حافظه ثابت
                    $cols = array_map(static fn ($c) => '`' . str_replace('`', '``', (string) $c) . '`', array_keys($row));
                    $vals = array_map(static fn ($v) => $v === null ? 'NULL' : $this->mysql->quote((string) $v), $row);
                    fwrite($fh, "INSERT INTO {$tq} (" . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ");\n");
                }
                $st->closeCursor();
            }
            fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        } finally {
            fclose($fh);
        }
        return $file;
    }
    /** پشتیبان فایل‌ها: کپی بازگشتی به پوشه نسخه. */
    public function backupFiles(string $srcDir): string
    {
        $src = rtrim($srcDir, '/'); $dest = $this->backupDir . '/files-' . date('Ymd-His');
        if (!is_dir($dest) && !mkdir($dest, 0770, true)) { throw new RuntimeException('ساخت پوشه نسخه ناموفق'); }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $to = $dest . '/' . substr($f->getPathname(), strlen($src) + 1);
            if (!is_dir(dirname($to))) { mkdir(dirname($to), 0770, true); }
            copy($f->getPathname(), $to);
        }
        return $dest;
    }
    /** زمان‌بندی سبک با نشانه .last-run؛ مناسب کرون: bin/php bin/backup.php */
    public function runSchedule(int $intervalHours = 24): ?string
    {
        $mark = $this->backupDir . '/.last-run'; $last = is_file($mark) ? (int) (file_get_contents($mark) ?: '0') : 0;
        if (time() - $last < $intervalHours * 3600) { return null; } // هنوز نوبت نیست
        $made = $this->sqlitePath !== null ? $this->backupSqlite() : ($this->mysql !== null ? $this->dumpMysql() : null);
        if ($made !== null) { file_put_contents($mark, (string) time()); }
        return $made;
    }

    private function targetFile(string $kind, string $ext): string
    {
        if (!is_dir($this->backupDir) && !mkdir($this->backupDir, 0770, true)) { throw new RuntimeException('پوشه backup قابل ساخت نیست'); }
        return $this->backupDir . '/' . $kind . '-' . date('Ymd-His') . $ext;
    }
}
```

## 7. مثال استفاده (Usage)
`bin/backup.php`:
```php
<?php
declare(strict_types=1);
$cfg = require __DIR__ . '/../config/config.php';
$m = new \Pure\Infra\BackupManager($cfg['backup_dir'], null, $cfg['sqlite_path']);
echo $m->runSchedule(24) ?? 'no-op: هنوز نوبت پشتیبان نیست', PHP_EOL;
```
اجرا: `bin/php bin/backup.php` → خروجی انتظاری: `…/backups/sqlite-20250101-030000.db`
جدول زمان‌بندی پیشنهادی:
| نسخه | فاصله | نگه‌داری | ابزار |
|---|---|---|---|
| دیتابیس (SQLite/MySQL) | شبانه 03:00 | 14 روز | `bin/php bin/backup.php` + کرون |
| فایل‌ها (uploads) | هفتگی جمعه | 4 نسخه | `backupFiles()` |
| تست Restore | ماهانه | — | بازیابی روی کپی + `PRAGMA integrity_check` |

**Restore گام‌به‌گام SQLite:** (۱) سرویس را متوقف کنید؛ (۲) فایل نسخه را به مسیر کاری کپی کنید؛ (۳) با `PRAGMA integrity_check` صحت را بگیرید؛ (۴) اجرا را روی نسخه باز کنید.
**Restore MySQL:** (۱) دیتابیس خالی بسازید و Schema مایگریشن‌ها را اجرا کنید؛ (۲) فایل `.sql` را خط‌به‌خط اجرا کنید؛ (۳) `SELECT COUNT(*)` جدول‌ها را با گزارش نسخه مقایسه کنید.

## 8. محدودیت‌ها و هشدارها (Limitations)
- ⚠️ Dump PHP فقط داده جدول‌هاست: View، Trigger و Procedure پوشش داده نمی‌شود؛ Schema از Migrationها می‌آید.
- فایل `.sql` شامل داده خام است؛ مجوز پوشه نسخه باید 0770 و خارج از webroot باشد؛ `PDO::quote` در حجم‌های بسیار بزرگ کند است.
- توابع `exec/proc_open/…` عمداً غایب‌اند؛ در sandbox بدون حافظه مشترک، زمان‌بندی فقط از Request اول روز یا کرون بیرونی اجرا می‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (quote/escape شناسه، مجوز 0770، خارج از webroot، بدون توابع ممنوعه)
- [ ] SQLite با SQLite3::backup و MySQL با SELECT استریم
- [ ] Restore گام‌به‌گام مستند و قابل‌تست روی نسخه کپی

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/sqlite3.backup.php — API رسمی پشتیبان SQLite
- https://www.php.net/manual/en/ref.pdo-mysql.php — MYSQL_ATTR_USE_BUFFERED_QUERY
- https://www.php.net/manual/en/pdo.quote.php — quote امن مقدار و کپی فایل‌ها (function.copy.php)
- ارجاع درونی: scaffolds/pdo-factory.php و file-storage.php
