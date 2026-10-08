# R-11 — Backup/Restore دیتابیس

## 1. هدف (Purpose)
ساخت نسخه پشتیبان کامل و بازگردانی قابل اطمینان از پایگاه داده با PHP خالص؛ بدون mysqldump و بدون توابع سیستمی ممنوع (exec و خانواده) و با اجرای کامل از طریق bin/php.

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/pdo-factory.php برای ساخت اتصال PDO و scaffolds/logger.php برای ثبت رویداد
- MariaDB روی پورت 13306؛ در sandbox درایور pdo_sqlite غایب است
- دایرکتوری قابل‌نوشتن storage/backups با مجوز 0770؛ آشنایی با scaffolds/transaction-manager.php

## 3. مفهوم (Concept)
برای MariaDB یک «Dump خالص PHP» می‌سازیم: SHOW TABLES فهرست جدول‌ها را می‌دهد، SHOW CREATE TABLE شِما را و SELECTهای دسته‌ای ردیف‌ها را به INSERT تبدیل می‌کنند. خروجی با gzencode فشرده و با hash('sha256') امضا می‌شود. برای SQLite بومی، SQLite3::backup یک اسنپ‌شات تراکنشی می‌دهد. بازگردانی یعنی اجرای ترتیبی دستورات فایل روی اتصال تازه و سپس «تست یک‌گردشی» با مقایسهٔ شمارش ردیف‌ها و چک‌سوم فایل.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | در sandbox |
| --- | --- | --- | --- |
| mysqldump با exec | استاندارد و سریع | exec ممنوع؛ وابسته به shell | ❌ |
| Dump خالص PHP | بدون وابستگی، کنترل کامل | کندتر روی دادهٔ حجیم | ✅ |
| SQLite3::backup | یک‌فرمانی و تراکنشی | فقط برای SQLite بومی | ✅ |
| کپی خام فایل DB | بسیار سریع | ناسازگار با MariaDB فعال | ❌ |

## 5. طراحی (Design)
- کلاس DbBackup با متدهای dump(): string و restore(string $path): void
- فرمت فایل: سرآیند متادیتا + بخش شِما + بخش داده با INSERTهای دسته‌ای ۱۰۰تایی
- نام‌گذاری backup-YYYYmmdd-HHmmss.sql.gz به‌همراه فایل کناری .sha256
- چرخش نسخه‌ها: نگهداری ۷ نسخهٔ آخر و حذف امن بقیه

## 6. پیاده‌سازی (Implementation)

### گام ۱: اسکلت کلاس، Dump شِما و امضای فایل
```php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/pdo-factory.php';

final class DbBackup
{
    public function __construct(private \PDO $pdo, private string $dir) {}
    public function dump(): string
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0770, true)) {
            throw new \RuntimeException('backup dir not writable');
        }
        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $out = "-- pure-php-dump " . date('c') . "\nSET FOREIGN_KEY_CHECKS=0;\n";
        foreach ($tables as $t) {
            $row = $this->pdo->query("SHOW CREATE TABLE `{$t}`")->fetch(\PDO::FETCH_NUM);
            $out .= $row[1] . ";\n";
        }
        $out .= $this->data($tables) . "SET FOREIGN_KEY_CHECKS=1;\n";
        $path = $this->dir . '/backup-' . date('Ymd-His') . '.sql.gz';
        file_put_contents($path, gzencode($out, 6));
        file_put_contents($path . '.sha256', hash('sha256', $out));
        $this->rotate();
        return $path;
    }
    private function rotate(int $keep = 7): void
    {
        $files = glob($this->dir . '/backup-*.sql.gz') ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - $keep)) as $old) {
            @unlink($old); @unlink($old . '.sha256');
        }
    }
}
```

### گام ۲: Dump داده‌ها به‌صورت دسته‌ای
```php
// متدهای خصوصی DbBackup
private function data(array $tables): string
{
    $sql = '';
    foreach ($tables as $t) {
        $offset = 0;
        do {
            $st = $this->pdo->prepare("SELECT * FROM `{$t}` LIMIT 100 OFFSET :o");
            $st->bindValue(':o', $offset, \PDO::PARAM_INT);
            $st->execute();
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows !== []) { $sql .= $this->insertBlock($t, $rows); }
            $offset += 100;
        } while (count($rows) === 100);
    }
    return $sql;
}
private function insertBlock(string $table, array $rows): string
{
    $cols = array_keys($rows[0]); $values = [];
    foreach ($rows as $r) {
        $values[] = '(' . implode(', ', array_map(
            fn ($v) => $v === null ? 'NULL' : $this->pdo->quote((string) $v), array_values($r))) . ')';
    }
    return 'INSERT INTO `' . $table . '` (`' . implode('`, `', $cols) . '`) VALUES '
        . implode(",\n  ", $values) . ";\n";
}
```

### گام ۳: بازگردانی با بررسی چک‌سوم
```php
public function restore(string $path): void
{
    $raw = gzdecode((string) file_get_contents($path));
    $expected = (string) file_get_contents($path . '.sha256');
    if (!hash_equals($expected, hash('sha256', $raw))) {
        throw new \RuntimeException('checksum mismatch — فایل پشتیبان معتبر نیست');
    }
    $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach (explode(";\n", $raw) as $stmt) {
            $stmt = trim($stmt);
            if ($stmt !== '' && !str_starts_with($stmt, '--')) {
                $this->pdo->exec($stmt);
            }
        }
    } finally {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }
}
```

### گام ۴: تست یک‌گردشی (Round-trip)
```php
$pdo = \Pure\Db\PDOFactory::fromConfig(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306, 'database' => 'app', 'username' => 'user', 'password' => 'pass', 'charset' => 'utf8mb4']);
$before = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
$b = new DbBackup($pdo, __DIR__ . '/../storage/backups');
// زمان‌بندی واقعی: cron «0 2 * * * php /app/bin/backup.php»؛ در sandbox اجرای دستی با bin/php
$path = $b->dump();
$b->restore($path);
$after = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
echo $before === $after ? 'roundtrip OK' : 'roundtrip FAIL', PHP_EOL;
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/backup.php
# خروجی انتظاری:
# backup: storage/backups/backup-20250601-020000.sql.gz
# roundtrip OK
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- exec و ابزارهایی مثل mysqldump در دسترس نیستند؛ فقط مسیر PHP خالص مجاز است.
- درایور pdo_sqlite در sandbox غایب است؛ برای SQLite از کلاس SQLite3 و برای MySQL از MariaDB پورت 13306 استفاده کنید.
- پردازش‌ها ephemeral هستند و cron پایدار وجود ندارد؛ «زمان‌بندی» در sandbox یعنی اجرای دستی با bin/php.
- Dump خالص برای جدول‌های عظیم کند است؛ نام جدول‌ها فقط از متادیتای سرور می‌آید نه از کاربر.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بررسی چک‌سوم با hash_equals، مجوز 0770، بدون exec و خانوادهٔ آن)
- [ ] چرخش نسخه‌ها پیاده شده و پشتیبان خارج از ریشهٔ عمومی ذخیره می‌شود

## 10. منابع و ارجاعات (References)
- PHP: PDO — https://www.php.net/manual/book.pdo.php
- PHP: SQLite3::backup — https://www.php.net/manual/sqlite3.backup.php
- PHP: hash — https://www.php.net/manual/function.hash.php
