# R-14 — Search سبک با SQLite FTS5

## 1. هدف (Purpose)
جستجوی تمام‌متن سبک و سریع روی محتوای فارسی/انگلیسی با FTS5؛ شامل ساخت جدول مجازی، هم‌گام‌سازی با Triggerها، رتبه‌بندی bm25 و هایلایت نتایج؛ اجرا با bin/php.

## 2. پیش‌نیازها (Prerequisites)
- پسوند بومی SQLite3 با پشتیبانی FTS5 (کلاس SQLite3، نه PDO)
- توجه sandbox: درایور pdo_sqlite غایب است؛ PDO با sqlite در دسترس نیست و از کلاس SQLite3 استفاده می‌کنیم
- دایرکتوری storage برای فایل پایگاه

## 3. مفهوم (Concept)
FTS5 یک جدول مجازی با ایندکس معکوس است. با الگوی «جدول محتوایی + جدول FTS با content= و content_rowid= + سه Trigger» ایندکس همیشه با جدول اصلی هم‌گام می‌ماند. جستجو با MATCH انجام و رتبه با bm25() تعیین می‌شود (عدد منفی‌تر = مرتبط‌تر)؛ تابع highlight() متن را با نشانگر دلخواه علامت می‌زند. عبارت کاربر باید پیش از MATCH درون گیومه امن‌سازی شود تا خطای نحوی مهار شود و خروجی HTML با htmlspecialchars ایمن شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | در sandbox |
| --- | --- | --- | --- |
| LIKE '%q%' | ساده و بدون ایندکس | کند؛ بدون رتبه‌بندی | ✅ |
| SQLite FTS5 | سریع، bm25، highlight | نیاز به هم‌گام‌سازی | ✅ (SQLite3) |
| Elasticsearch/Meili | قدرتمند | سرویس بیرونی ممنوع | ❌ |
| FULLTEXT MariaDB | یکپارچه با DB | وابسته به MariaDB 13306 | ✅ (جایگزین) |

## 5. طراحی (Design)
- جدول docs (id, title, body) و جدول مجازی docs_fts(title, body) با content="docs"
- Triggerهای AFTER INSERT/UPDATE/DELETE برای هم‌گام‌سازی کامل ایندکس
- تابع ftsSearch(\SQLite3 $db, string $q, int $limit): array با مرتب‌سازی بر rank
- امن‌سازی عبارت: بستن در گیومه دوتایی با فرار `" → ""`

## 6. پیاده‌سازی (Implementation)

### گام ۱: ساخت پایگاه و جدول محتوا
```php
declare(strict_types=1);

$db = new \SQLite3(__DIR__ . '/../storage/search.sqlite3');
$db->enableExceptions(true);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('CREATE TABLE IF NOT EXISTS docs (
    id    INTEGER PRIMARY KEY,
    title TEXT NOT NULL,
    body  TEXT NOT NULL
)');
```

### گام ۲: جدول مجازی FTS5 و Triggerهای هم‌گام‌سازی
```php
$db->exec('CREATE VIRTUAL TABLE IF NOT EXISTS docs_fts USING fts5(
    title, body, content="docs", content_rowid="id", tokenize="unicode61"
)');
$db->exec('CREATE TRIGGER IF NOT EXISTS docs_ai AFTER INSERT ON docs BEGIN
    INSERT INTO docs_fts(rowid, title, body) VALUES (new.id, new.title, new.body);
END');
$db->exec('CREATE TRIGGER IF NOT EXISTS docs_ad AFTER DELETE ON docs BEGIN
    INSERT INTO docs_fts(docs_fts, rowid, title, body)
    VALUES ("delete", old.id, old.title, old.body);
END');
$db->exec('CREATE TRIGGER IF NOT EXISTS docs_au AFTER UPDATE ON docs BEGIN
    INSERT INTO docs_fts(docs_fts, rowid, title, body)
    VALUES ("delete", old.id, old.title, old.body);
    INSERT INTO docs_fts(rowid, title, body) VALUES (new.id, new.title, new.body);
END');
```

### گام ۳: درج داده و ایندکس‌سازی موجودی
```php
$st = $db->prepare('INSERT INTO docs (title, body) VALUES (:t, :b)');
foreach ([
    ['قرارداد فروش', 'متن کامل قرارداد فروش کالا با شرایط پرداخت'],
    ['راهنمای مرجوعی', 'شرایط مرجوعی کالا تا هفت روز پس از خرید'],
] as [$t, $b]) {
    $st->bindValue(':t', $t, \SQLITE3_TEXT);
    $st->bindValue(':b', $b, \SQLITE3_TEXT);
    $st->execute();
}
// اگر جدول از قبل پر بود، ایندکس اولیه یک‌باره:
// $db->exec('INSERT INTO docs_fts(rowid, title, body) SELECT id, title, body FROM docs');
```

### گام ۴: جستجو با MATCH و رتبه‌بندی bm25
```php
function ftsSearch(\SQLite3 $db, string $q, int $limit = 10): array
{
    $safe = '"' . str_replace('"', '""', $q) . '"'; // امن‌سازی نحوی FTS5
    $st = $db->prepare(
        'SELECT id, title,
                highlight(docs_fts, 1, "«", "»") AS snippet,
                bm25(docs_fts) AS rank
         FROM docs_fts
         WHERE docs_fts MATCH :q
         ORDER BY rank
         LIMIT :lim'
    );
    $st->bindValue(':q', $safe, \SQLITE3_TEXT);
    $st->bindValue(':lim', $limit, \SQLITE3_INTEGER);
    $res  = $st->execute();
    $rows = [];
    while (($row = $res->fetchArray(\SQLITE3_ASSOC)) !== false) {
        $rows[] = $row;
    }
    return $rows;
}
```

### گام ۵: نمایش ایمن نتایج (Highlight)
```php
foreach (ftsSearch($db, 'مرجوعی') as $r) {
    echo htmlspecialchars((string) $r['title'], ENT_QUOTES, 'UTF-8'), PHP_EOL;
    echo htmlspecialchars((string) $r['snippet'], ENT_QUOTES, 'UTF-8'), PHP_EOL;
    echo 'rank=', $r['rank'], PHP_EOL;
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/search.php "مرجوعی"
# خروجی انتظاری:
# راهنمای مرجوعی
# شرایط «مرجوعی» کالا تا هفت روز پس از خرید
# rank=-1.37
# (عبارت چندکلمه‌ای و بی‌نتیجه هم بدون خطا اجرا می‌شود؛ خروجی خالی)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- درایور pdo_sqlite غایب است؛ فقط کلاس بومی SQLite3؛ اگر FTS5 در بیلد SQLite موجود نباشد، از FULLTEXT روی MariaDB پورت 13306 استفاده کنید.
- توکن‌ساز unicode61 فارسی را با فاصله می‌شکند؛ «نیم‌فاصله» و اعراب نیاز به نرمال‌سازی پیش از ایندکس دارند.
- پردازش‌ها ephemeral هستند؛ فایل پایگاه را در storage پروژه نگه دارید.
- MATCH روی عبارت خام کاربر خطای نحوی می‌دهد؛ گیومه‌گذاری گام ۴ الزامی است.
- bm25 عدد منفی‌تر یعنی بهتر؛ ترتیب ORDER BY rank باید صعودی بماند.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (امن‌سازی MATCH، bindValue، htmlspecialchars با ENT_QUOTES و UTF-8)
- [ ] هم‌گام‌سازی ایندکس با Triggerهای INSERT/UPDATE/DELETE کامل است

## 10. منابع و ارجاعات (References)
- PHP: SQLite3 — https://www.php.net/manual/book.sqlite3.php
- PHP: SQLite3::exec — https://www.php.net/manual/sqlite3.exec.php
- PHP: SQLite3Stmt::bindValue — https://www.php.net/manual/sqlite3stmt.bindvalue.php
- PHP: htmlspecialchars — https://www.php.net/manual/function.htmlspecialchars.php
