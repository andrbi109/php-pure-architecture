# D-14 — Database Backup قبل از Deploy

## 1. هدف (Purpose)
ایجاد Backup خودکار و قابل‌بازگردانی از پایگاه‌داده پیش از هر Deploy، همراه تست دوره‌ای Restore و سیاست نگهداری مشخص، تا هر گام Deploy یک نقطه بازگشت (Rollback Point) امن داشته باشد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با افزونه `sqlite3` (SQLite API — ADR-0005) یا `pdo_mysql` (streaming)
- کنترل سرویس MariaDB با `scripts/mariadb-start.sh` و `scripts/mariadb-stop.sh`
- مطالعه سند C-58 (`docs/04-core-components/infra/58-backup-restore.md`) به‌عنوان مرجع مفهومی
- پوشه `storage/backups` با مجوز 700 و خارج از ریشه وب

## 3. مفهوم (Concept)
Backup باید «سریع، Atomic و تست‌شده» باشد:
- در SQLite از API بومی `SQLite3::backup()` استفاده می‌کنیم؛ یک فایل آماده‌به‌بازگردانی بدون قفل طولانی می‌سازد (ارجاع C-58).
- در MySQL/MariaDB مسیر streaming با PDO است: تولید INSERTهای استاندارد در یک جریان فایل، بدون فراخوانی باینری خارجی از PHP (ممنوعیت exec).
- هر Backup یک Checksum SHA-256 و یک تست Restore خودکار دارد؛ «Backup بی‌تست، Backup نیست».

## 4. تحلیل گزینه‌ها (Trade-offs)

| روش | مزیت | عیب | مناسب برای |
|---|---|---|---|
| SQLite3::backup() (API) | Atomic، بدون باینری خارجی، سریع | فقط SQLite | SQLite محلی |
| PDO Streaming Dump | بدون وابستگی باینری، قابل‌کنترل | کندتر در حجم بالا | MySQL/MariaDB کوچک‌متوسط |
| mariadb-dump در bash | استاندارد و کامل | وابسته به باینری سرور | MariaDB تولیدی |
| Snapshot سطح فایل | بسیار سریع | خطر ناسازگاری هنگام Write | فقط با توقف کوتاه سرویس |

مقایسه با جایگزین: سرویس‌های Managed Backup راحت‌اند اما خروجی به زیرساخت ابر گره می‌خورد؛ روش این سند فایل ساده `.sqlite`/`.sql` می‌سازد که با scp نیز منتقل می‌شود و به هیچ سرویس بیرونی وابسته نیست.

## 5. طراحی (Design)
گام‌های pre-deploy:
1. `bin/php bin/backup.php` → فایل timestampدار در `storage/backups`
2. نوشتن Checksum در فایل `.sha256` کنار Backup
3. تست Restore در دیتابیس موقت و شمارش جداول کلیدی
4. حذف نسخه‌های قدیمی‌تر از RETENTION (پیش‌فرض ۷ نسخه)
5. فقط پس از موفقیت، گام Migration (سند D-13) ادامه می‌یابد

## 6. پیاده‌سازی (Implementation)
`bin/backup.php`:

```php
<?php
declare(strict_types=1);
// bin/backup.php — Backup خودکار قبل از Deploy (SQLite API / PDO streaming)

function backupSqlite(string $src, string $dst): bool {
    $in  = new SQLite3($src, SQLITE3_OPEN_READONLY);
    $out = new SQLite3($dst);
    $ok  = $in->backup($out, -1, null); // کل پایگاه‌داده در یک فراخوانی (ارجاع C-58)
    $out->close(); $in->close();
    return (bool) $ok;
}

function backupMysql(string $dsn, string $user, string $pass, string $dst): bool {
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $fh  = fopen($dst, 'w');
    fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\nSTART TRANSACTION;\n");
    foreach ($pdo->query('SHOW TABLES') as [$table]) {
        fwrite($fh, "DROP TABLE IF EXISTS `{$table}`;\n");
        fwrite($fh, (string) $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch()[1] . ";\n");
        foreach ($pdo->query("SELECT * FROM `{$table}`", PDO::FETCH_NUM) as $row) {
            $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row);
            fwrite($fh, "INSERT INTO `{$table}` VALUES (" . implode(',', $vals) . ");\n");
        }
    }
    fwrite($fh, "COMMIT;\nSET FOREIGN_KEY_CHECKS=1;\n");
    fclose($fh);
    return true;
}

$dir = __DIR__ . '/../storage/backups';
if (!is_dir($dir)) { mkdir($dir, 0700, true); }
$target = "{$dir}/backup-" . date('Ymd-His');

$adapter = (string) (getenv('DB_ADAPTER') ?: 'sqlite');
if ($adapter === 'sqlite') {
    if (!backupSqlite(__DIR__ . '/../data/app.sqlite', "{$target}.sqlite")) { exit(1); }
    $file = "{$target}.sqlite";
} else {
    backupMysql((string) getenv('DB_DSN'), (string) getenv('DB_USER'),
        (string) getenv('DB_PASS'), "{$target}.sql");
    $file = "{$target}.sql";
}
file_put_contents("{$target}.sha256", hash_file('sha256', $file) . "\n");
echo "[BACKUP] ساخته شد: {$file}\n";
exit(0);
```

`scripts/restore-test.sh` (تست Restore + Retention):

```bash
#!/usr/bin/env bash
set -euo pipefail
PREFIX="/var/www/app"
LATEST="$(ls -1t "$PREFIX/storage/backups"/backup-*.sqlite 2>/dev/null | head -n1)"
[ -n "${LATEST:-}" ] || { echo "[FAIL] Backupی یافت نشد"; exit 1; }
TMP="$PREFIX/storage/backups/restore-check.sqlite"
cp "$LATEST" "$TMP"
"$PREFIX/bin/php" -r '
$db = new SQLite3($argv[1]);
$n = (int) $db->querySingle("SELECT count(*) FROM sqlite_master WHERE type = \"table\"");
echo "[RESTORE-TEST] جداول بازگردانی‌شده: {$n}\n";
if ($n < 3) { exit(1); }
' "$TMP"
rm -f "$TMP"
ls -1t "$PREFIX/storage/backups"/backup-* | tail -n +8 | xargs -r rm -f  # نگهداری: ۷ نسخه
echo "[BACKUP] تست Restore موفق و Retention اعمال شد"
```

## 7. مثال استفاده (Usage)

```bash
DB_ADAPTER=sqlite bin/php bin/backup.php
# خروجی انتظاری: [BACKUP] ساخته شد: storage/backups/backup-20240601-091500.sqlite
bash scripts/restore-test.sh
# خروجی انتظاری:
# [RESTORE-TEST] جداول بازگردانی‌شده: 5
# [BACKUP] تست Restore موفق و Retention اعمال شد
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- PDO Streaming نگاه‌داشت Consistency در ترافیک سنگین را با تراکنش فقط‌خواندنی تضمین نمی‌کند؛ در پنجره کم‌ترافیک اجرا شود
- فایل Backup حاوی داده حساس است؛ مجوز 700 و هرگز در `public/` قرار نگیرد (سند D-23)
- تست Restore در MariaDB واقعی باید ماهانه هم اجرا شود (`scripts/mariadb-start.sh`)
- حذف نسخه‌های قدیمی بازگشت‌ناپذیر است؛ پیش از اجرای اسکریپت، چند نسخه خارج سرور نگه دارید

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (مجوز 700 + خارج از public + بدون exec)
- [ ] تست Restore خودکار و Retention فعال و زمان‌بندی‌شده است (سند D-17)

## 10. منابع و ارجاعات (References)
- php.net/manual/en/sqlite3.backup.php
- php.net/manual/en/book.pdo.php
- مخزن: سند C-58، scripts/mariadb-start.sh، سند D-13
