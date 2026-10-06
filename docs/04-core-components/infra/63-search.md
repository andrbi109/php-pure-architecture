# C-63 — Search سبک

## 1. هدف (Purpose)
جستجوی درون‌برنامه‌ای بدون موتور خارجی با دو درایور: **LikeSearch** برای جستجوی ساده روی ستون‌های خاص با `LIKE` و Prepared Statement امن، و **Fts5Search** برای جستجوی تمام‌متن با جدول مجازی SQLite FTS5 (`CREATE VIRTUAL TABLE … USING fts5`، `MATCH`، رتبه‌بندی با `bm25()` و هایلایت با `snippet()`).
هر دو روی `SQLite3` خام اجرا می‌شوند (ADR-0005 — pdo_sqlite در بیلد استاتیک نیست) و برای MariaDB الگوی معادل در §8 گفته می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.1 با پسوند `sqlite3`؛ اجرا فقط با `bin/php`.
- چک FTS5 در بیلد: `SELECT sqlite_compileoption_used('ENABLE_FTS5')` باید 1 بدهد — در کد §6 guard شده است.
- ایندکس‌گذاری در Migration (سند C-16) یا Repository (سند C-15)؛ اتصال MariaDB با `scaffolds/pdo-factory.php` (سند C-12).

## 3. مفهوم (Concept)
`LIKE '%term%'` دو تله دارد: (۱) کاراکترهای wildcard خود کاربر (`%` و `_`) باید escape شوند وگرنه «100%_off» کل جدول را می‌خواند؛ (۲) نام جدول/ستون هرگز bindable نیست و باید از whitelist ثابت کد بیاید — مقدار جستجو bind می‌شود، ساختار پرس‌وجو هرگز.
FTS5 مشکلات را ریشه‌ای حل می‌کند: جدول مجازی با ایندکس معکوس، پرس‌وجو با `MATCH` که ورودی آن پارامتر bind است، تابع `bm25()` رتبه‌ی مرتبط‌بودن می‌دهد (عدد کوچک‌تر = مرتبط‌تر) و `snippet()` پیرامون عبارت را با برچسب دلخواه هایلایت می‌کند.
ورودی MATCH نباید نحو خام کاربر باشد؛ قبل از bind به توکن‌های quoted با پیشوند `*` تبدیل می‌شود (متد `makeSafeQuery`) تا نه خطای syntax بدهد نه پرس‌وجوی همه‌گیر.

## 4. تحلیل گزینه‌ها (Trade-offs)

| معیار | LIKE امن | FTS5 |
|---|---|---|
| ایندکس | scan جدول برای `%term%` | ایندکس معکوس اختصاصی |
| رتبه‌بندی | ندارد | `bm25()` |
| هایلایت | دستی | `snippet()` داخلی |
| هزینه نگهداری | صفر | همگام‌سازی جدول مجازی |
| حجم داده مناسب | < ده‌ها هزار ردیف | صدها هزار ردیف |

| گزینه | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| LIKE با Prepared Statement | بدون ایندکس اضافه؛ فوری | بدون رتبه؛ scan کامل با `%term%` | ✅ ستون‌های مشخص و داده کم |
| FTS5 | رتبه‌بندی، سریع، snippet | جدول مجازی + همگام‌سازی | ✅ متن آزاد و حجم متوسط |
| REGEXP در SQLite | قدرت الگو بیشتر | بدون ایندکس و رتبه؛ کند | ❌ فقط الگوهای نادر |
| موتور خارجی (Elastic/Meili) | قدرت کامل | فرایند جدا؛ نقض ADR-0001 | ❌ در این لایه |

## 5. طراحی (Design)
- هر دو درایور یک قرارداد دارند: `search(...): array` از ردیف‌های `SQLITE3_ASSOC`؛ درایور FTS5 کلیدهای `excerpt` و `score` اضافه می‌دهد.
- whitelist دو سطحی: جدول و ستون در آرایه‌ی `$schema` ثابت کد؛ هر درخواست خارج آن `InvalidArgumentException` می‌دهد.
- escape کاراکترهای LIKE با `addcslashes($term, '%_\\')` و `ESCAPE '\'` در SQL.
- `makeSafeQuery`: توکن‌یابی یونیکد با `\p{L}\p{N}`، هر توکن quoted با پیشوند `*` — «راهنمای پرداخت» به `"راهنمای"* "پرداخت"*` تبدیل می‌شود.

## 6. پیاده‌سازی (Implementation)
«src/Pure/Infra/Search.php» — کد کامل دو درایور:

```php
<?php
declare(strict_types=1);
namespace Pure\Infra\Search;

/** درایور ۱: LIKE امن — مقدار bind می‌شود، ساختار از whitelist می‌آید. */
final class LikeSearch
{
    /** @param array<string, string[]> $schema جدول => ستون‌های مجاز */
    public function __construct(private \SQLite3 $db, private array $schema) {}

    public function search(string $table, string $column, string $term, int $limit = 20): array
    {
        // whitelist: نام جدول/ستون هرگز از ورودی کاربر قابل ساخت نیست
        if (!isset($this->schema[$table]) || !in_array($column, $this->schema[$table], true)) {
            throw new \InvalidArgumentException('جدول/ستون خارج از whitelist');
        }
        // خنثی‌سازی wildcard کاربر: % و _ و \
        $like = '%' . addcslashes($term, '%_\\') . '%';
        $stmt = $this->db->prepare(
            "SELECT id, title, body FROM {$table} WHERE {$column} LIKE :term ESCAPE '\\' LIMIT :lim"
        );
        $stmt->bindValue(':term', $like, SQLITE3_TEXT); $stmt->bindValue(':lim', $limit, SQLITE3_INTEGER);
        $rows = []; $res = $stmt->execute();
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) { $rows[] = $r; }
        return $rows;
    }
}

/** درایور ۲: FTS5 — MATCH امن، رتبه‌بندی bm25 و هایلایت snippet. */
final class Fts5Search
{
    public function __construct(private \SQLite3 $db, private string $table = 'pages_fts') {}

    /** ساخت جدول مجازی — یک‌بار در Migration */
    public function createTable(): void
    {
        if (!$this->db->querySingle("SELECT sqlite_compileoption_used('ENABLE_FTS5')")) {
            throw new \RuntimeException('FTS5 در این بیلد SQLite فعال نیست');
        }
        $this->db->exec("CREATE VIRTUAL TABLE IF NOT EXISTS {$this->table} USING fts5(title, body)");
    }

    /** @return array ردیف‌ها با excerpt هایلایت‌شده و score (bm25: کوچک‌تر = مرتبط‌تر) */
    public function search(string $term, int $limit = 20): array
    {
        $q = $this->makeSafeQuery($term); // خنثی‌سازی نحو FTS قبل از bind
        $t = $this->table;
        $stmt = $this->db->prepare(
            "SELECT rowid, title,
                snippet({$t}, 1, '<mark>', '</mark>', '…', 12) AS excerpt,
                bm25({$t}) AS score
             FROM {$t} WHERE {$t} MATCH :q ORDER BY score LIMIT :lim"
        );
        $stmt->bindValue(':q', $q, SQLITE3_TEXT); $stmt->bindValue(':lim', $limit, SQLITE3_INTEGER);
        $rows = []; $res = $stmt->execute();
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) { $rows[] = $r; }
        return $rows;
    }

    /** توکن‌یابی یونیکد + quote + prefix — بدون نحو خام کاربر */
    private function makeSafeQuery(string $term): string
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $term, -1, PREG_SPLIT_NO_EMPTY);
        if ($tokens === false || $tokens === []) { throw new \InvalidArgumentException('عبارت جستجو خالی است'); }
        $safe = [];
        foreach ($tokens as $tok) { $safe[] = '"' . str_replace('"', '', $tok) . '"*'; } // quoted + prefix
        return implode(' ', $safe);
    }
}
```

## 7. مثال استفاده (Usage)

```php
<?php
// bin/php examples/search-demo.php
require __DIR__ . '/../src/Pure/Infra/Search.php';
use Pure\Infra\Search\{LikeSearch, Fts5Search};

$db = new \SQLite3(__DIR__ . '/../storage/app.sqlite');
$db->exec('CREATE TABLE IF NOT EXISTS pages (id INTEGER PRIMARY KEY, title TEXT, body TEXT)');
$fts = new Fts5Search($db); $fts->createTable();
$db->exec("INSERT INTO pages_fts (rowid, title, body) VALUES (1, 'راهنمای پرداخت', 'برای پرداخت سفارش از درگاه بانکی استفاده کنید')");
$like = new LikeSearch($db, ['pages' => ['title', 'body']]);
var_dump($like->search('pages', 'body', 'درگاه')); // LIKE امن با escape
foreach ($fts->search('پرداخت درگاه') as $r) { // MATCH + bm25 + snippet
    echo $r['title'], ' | ', $r['excerpt'], ' | score=', $r['score'], PHP_EOL;
}
```

خروجی انتظاری:
```text
array(1) { [0]=> array(3) { ["id"]=> int(1) ["title"]=> string(24) "…" ["body"]=> string(…) "…" } }
راهنمای پرداخت | برای پرداخت سفارش از درگاه بانکی … | score=-1.2…
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- توکنایز پیش‌فرض FTS5 («unicode61») فارسی را فضا-محور توکن می‌کند؛ نیم‌فاصله (ZWNJ) و اعراب توکن‌ها را تغییر می‌دهند — متن را قبل از ایندکس نرمال‌سازی کنید.
- در نسخه‌ی ساده، همگام‌سازی `pages_fts` با جدول اصلی دستی است؛ نسخه‌ی `content=` با trigger را در Migration پیاده کنید.
- `LIKE` با wildcard ابتدایی (`%term%`) ایندکس معمولی را بی‌اثر می‌کند — برای داده‌ی بزرگ حتماً FTS5؛ معادل MariaDB، `FULLTEXT` با `MATCH … AGAINST` است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، whitelist ستون/جدول، escape wildcard)
- [ ] ورودی MATCH قبل از bind از نحو خام کاربر پاک‌سازی می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/book.sqlite3.php
- https://www.php.net/manual/en/sqlite3stmt.bindvalue.php
- https://www.php.net/manual/en/function.addcslashes.php
