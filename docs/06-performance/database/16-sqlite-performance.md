# P-16 — SQLite Performance

## 1. هدف (Purpose)
استخراج بیشترین کارایی از SQLite بدون افزونه‌ی اضافه: تنظیم PRAGMAها (WAL،
`synchronous=NORMAL`، `cache_size`، `busy_timeout`)، طراحی ایندکس درست، و شناخت
محدودیت همزمانی (قفل نویسنده‌ی واحد). خروجی: کلاس bootstrap آماده + benchmark نسبی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`؛ افزونه‌ی `SQLite3` فعال (pdo_sqlite در sandbox غایب است).
- scaffoldهای مرتبط: `scaffolds/pdo-factory.php` و `scaffolds/repository.php`؛ سندهای مکمل: P-14 و P-15.

## 3. مفهوم (Concept)
تنظیمات پیش‌فرض SQLite برای تداوم حداکثری است: `journal=DELETE` و `synchronous=FULL`
یعنی همگام‌سازی دیسک در هر COMMIT. برای وب‌اپلیکیشن معمول، `WAL + NORMAL` خواندن
هم‌زمان را ممکن می‌کند و نوشتن را ده‌ها برابر سریع می‌کند با ریسک پذیرفتنی (فقط در قطع
برق سیستم‌عامل ممکن است آخرین تراکنش‌ها گم شوند؛ خرابی ساختار رخ نمی‌دهد).
- `WAL`: نوشتن در فایل wal؛ خواننده‌ها بسته نمی‌شوند؛ `synchronous=NORMAL` یعنی sync فقط در checkpoint.
- `cache_size=-K` بر حسب KB؛ `busy_timeout`: انتظار ms به‌جای خطای فوری SQLITE_BUSY.
- ایندکس: تبدیل اسکن کامل به جستجوی B-tree.

## 4. تحلیل گزینه‌ها (Trade-offs)

| پیکربندی | سرعت COMMITهای ریز (نسبی) | تداوم | خواندن هم‌زمان | کاربرد |
|---|---|---|---|---|
| DELETE + FULL (پیش‌فرض) | ۱× (خط پایه) | حداکثری | محدود | مالی سخت‌گیر |
| WAL + NORMAL | ~۳×–۳۰× | خوب | آزاد | وب معمول (توصیه) |
| WAL + OFF | بیشترین | ریسک گم‌شدن آخرین‌ها | آزاد | داده‌ی بازسازپذیر |

جایگزین مقایسه‌شده: MariaDB (از طریق scaffolds/pdo-factory.php) برای هم‌زمانی واقعی چند
نویسنده. SQLite برای «یک نویسنده + چند خواننده» عالی است؛ بار نوشتن موازی سنگین → MariaDB.

## 5. طراحی (Design)
- `SqliteTuner::bootstrap(SQLite3 $db)`: تنظیم PRAGMA پس از **هر** اتصال جدید (WAL فقط روی فایل‌محور معنا دارد).
- benchmark دو سناریو: ۱۰۰ COMMIT ریز (پیش‌فرض در برابر تنظیم‌شده) و خواندن با/بدون ایندکس.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-16 — bootstrap PRAGMA برای SQLite فایل‌محور + benchmark نسبی */
final class SqliteTuner
{
    /** یک‌بار پس از هر اتصال — تنظیمات پیشنهادی وب */
    public static function bootstrap(SQLite3 $db, int $busyTimeoutMs = 5000): void
    {
        $db->busyTimeout($busyTimeoutMs);          // انتظار به‌جای خطای فوری قفل
        $db->exec('PRAGMA journal_mode = WAL');    // خواننده/نویسنده هم‌زمان (فقط فایل‌محور)
        $db->exec('PRAGMA synchronous = NORMAL');  // تعادل سرعت/تداوم در WAL
        $db->exec('PRAGMA cache_size = -8000');    // کش صفحه ~۸MB (عدد منفی = KB)
        $db->exec('PRAGMA temp_store = MEMORY'); $db->exec('PRAGMA foreign_keys = ON');
    }
}

$path = sys_get_temp_dir() . '/p16-bench-' . getmypid() . '.db';
@unlink($path); @unlink($path . '-wal'); @unlink($path . '-shm');

/** اندازه‌گیری با warmup اجباری — فقط نسبت‌ها گزارش می‌شود */
function measure(callable $fn, int $warmup = 1, int $rounds = 3): float
{
    for ($w = 0; $w < $warmup; $w++) { $fn(); }
    $best = INF;
    for ($r = 0; $r < $rounds; $r++) {
        $t0 = hrtime(true);
        $fn();
        $best = min($best, (hrtime(true) - $t0) / 1e6);
    }
    return $best;
}

/** سناریوی نوشتن: ۱۰۰ تراکنش ریز — هزینه‌ی هر COMMIT نمایان می‌شود */
$manyCommits = function (bool $tuned) use ($path): void {
    $db = new SQLite3($path);
    if ($tuned) { SqliteTuner::bootstrap($db); }
    $db->exec('DROP TABLE IF EXISTS t');
    $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
    $st = $db->prepare('INSERT INTO t (v) VALUES (:v)');
    for ($i = 0; $i < 100; $i++) {
        $db->exec('BEGIN');
        $st->bindValue(':v', 'x' . $i, SQLITE3_TEXT);
        $st->execute();
        $db->exec('COMMIT');
    }
    $db->close();
};

$wDefault = measure(fn () => $manyCommits(false)); $wTuned = measure(fn () => $manyCommits(true));

// جدول بزرگ برای تست خواندن و ایندکس
$db = new SQLite3($path);
SqliteTuner::bootstrap($db);
$db->exec('DROP TABLE IF EXISTS big');
$db->exec('CREATE TABLE big (id INTEGER PRIMARY KEY, v TEXT)');
$db->exec('BEGIN');
$st = $db->prepare('INSERT INTO big (v) VALUES (:v)');
for ($i = 0; $i < 20000; $i++) { $st->bindValue(':v', 'v' . $i, SQLITE3_TEXT); $st->execute(); }
$db->exec('COMMIT');

$readNoIndex = function () use ($db): int {
    $res = $db->query("SELECT id FROM big WHERE v = 'v19999'"); // اسکن کامل
    $n = 0;
    while ($res->fetchArray(SQLITE3_NUM) !== false) { $n++; }
    return $n;
};
$readNoIndex(); $r1 = measure($readNoIndex); // warmup سپس اندازه‌گیری

$db->exec('CREATE INDEX idx_big_v ON big (v)'); // ایندکس روی ستون جستجو
$r2 = measure($readNoIndex);                    // همان کوئری، اکنون با ایندکس

printf("write 100 tiny tx default    : 1.00x\n");
printf("write 100 tiny tx WAL+NORMAL : %.2fx\n", $wTuned / $wDefault);
printf("read equality no-index       : 1.00x\n");
printf("read equality with-index     : %.2fx\n", $r2 / $r1);
$db->close();
@unlink($path); @unlink($path . '-wal'); @unlink($path . '-shm');
```

## 7. مثال استفاده (Usage)
اجرا: `bin/php` روی کد بخش ۶.
خروجی انتظاری (نسبی):
```
write 100 tiny tx default    : 1.00x
write 100 tiny tx WAL+NORMAL : 0.12x
read equality no-index       : 1.00x
read equality with-index     : 0.35x
```
تفسیر: WAL+NORMAL هزینه‌ی هر COMMIT را چند برابر کم می‌کند؛ روی دیسک واقعی اختلاف پررنگ‌تر است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- یک نویسنده در هر لحظه (تراکنش بلند با SQLITE_BUSY بقیه را نگه می‌دارد)؛ WAL هم به فایل‌سیستم استاندارد نیاز دارد (NFS مشکل‌ساز).
- پردازش‌های sandbox‌ی ephemeral‌اند؛ دیتابیس عملی باید در مسیر ماندگار پروژه باشد نه temp.
- سناریوی چندنویسنده‌ی سنگین → MariaDB (سند pdo-factory) نه SQLite.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (فایل دیتابیس موقت در tmp پاک‌سازی می‌شود؛ بدون تزریق SQL)
- [ ] bootstrap PRAGMA پس از هر اتصال جدید اعمال می‌شود (نه فقط یک‌بار)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/book.sqlite3.php
- https://www.php.net/manual/en/sqlite3.busytimeout.php
- https://www.php.net/manual/en/function.hrtime.php
