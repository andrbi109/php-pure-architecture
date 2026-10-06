# S-22 — SQL Injection

## 1. هدف (Purpose)
حذف کامل SQL Injection از کدبیس: Prepared Statement با binding تایپ‌دار به‌عنوان تنها مسیر اجرای Query، و مدیریت امن ستون/جدول/ترتیب با whitelist — با ارجاع به scaffolds/query-builder.php.

## 2. پیش‌نیازها (Prerequisites)
- PDO با `ATTR_EMULATE_PREPARES => false` (scaffolds/pdo-factory.php)
- scaffolds/query-builder.php با `assertCol/assertOp` و binding خودکار
- آشنایی با نسخه‌بندی PDO::PARAM_* برای binding تایپ‌دار
- فهرست whitelist ستون‌های قابل sort در هر ماژول

## 3. مفهوم (Concept)
SQLi یعنی تزریق ساختار (کلیدواژه، ستون، عملگر) به Query از طریق داده. راه‌حل: جدا کردن «ساختار» از «داده» — ساختار ثابتِ کد، داده به‌صورت placeholder bind می‌شود تا موتور DB هرگز داده را SQL تفسیر نکند. استثنای ممنوعه‌ها: نام ستون/جدول و جهت ORDER BY قابل bind نیستند؛ این‌ها باید با whitelist (مثل `in_array($col, $allowed, true)`) تایید شوند. QueryBuilder همین قاعده را متمرکز می‌کند: مقدارها bind، ساختار با `assertCol/assertOp` و جهت ASC/DESC نرمال‌سازی.

## 4. تحلیل گزینه‌ها (Trade-offs)

| روش | محافظت | هزینه | وضعیت |
|---|---|---|---|
| Prepared Statement + bindValue تایپ‌دار | کامل روی داده | کمی verbosity | ✅ انتخاب‌شده |
| Query Builder با assert whitelist | کامل روی داده + ساختار | قالببندی کد | ✅ استاندارد پروژه |
| escaping دستی با addslashes/str_replace | ناقص و خطاخیز | — | ❌ ممنوع |
| ORM سنگین | کامل | وابستگی خارجی | ❌ نقض zero-dependency |
| stored procedure برای همه | متوسط | نگهداشت سخت | ⚠️ موارد خاص |

مقایسه با جایگزین: escaping دستی («جداسازی کوتیشن») در encodingهای ثانویه/UTF-7 و multi-byte شکست می‌خورد؛ Prepared Statement ساختار را از داده جدا می‌کند و مستقل از نوع حمله‌ی رشته‌ای امن است.

## 5. طراحی (Design)
- لایه‌ی واحد: همه‌ی Queryها از QueryBuilder/Repository عبور کنند؛ `new PDO` خام در کنترلر ممنوع
- `assertCol`: regex `[a-zA-Z0-9_ .*,()'"=-]` + رد `--`، `;`، `UNION`، `SELECT`
- `assertOp`: whitelist عملگرها (`=,!=,<>,<,>,<=,>=,LIKE,IS...`)
- `orderBy`: whitelist ستون مجاز per-endpoint + نرمال‌سازی ASC/DESC
- لاگ SQL با پارامترهای interpolate‌شده هرگز — فقط query بدون bind یا در سطح لاگ کست‌شده

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Db;

final class SafeSearch {
    /** ستون‌های مجاز مرتب‌سازی — whitelist سخت */
    private const SORTABLE = ['id', 'created_at', 'title'];

    public function __construct(private readonly \PDO $pdo) {}

    /** جستجوی امن: مقدار bind، ستون whitelist، جهت نرمال */
    public function search(string $q, string $sortCol = 'created_at', string $dir = 'DESC'): array {
        if (!in_array($sortCol, self::SORTABLE, true)) { $sortCol = 'created_at'; } // fallback امن
        $stmt = $this->pdo->prepare(
            'SELECT id, title FROM articles WHERE title LIKE :q ORDER BY ' . $sortCol . ' ' . $dir
        );
        $stmt->bindValue(':q', '%' . $q . '%', \PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** pagination امن: فقط int وارد SQL می‌شود (تایپ‌دار در PHP) */
    public function page(int $page, int $per = 20): array {
        $per = max(1, min(100, $per));
        $stmt = $this->pdo->prepare('SELECT * FROM articles LIMIT :n OFFSET :o');
        $stmt->bindValue(':n', $per, \PDO::PARAM_INT);
        $stmt->bindValue(':o', max(0, ($page - 1) * $per), \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
```

❌ **ناامن (concat):**
```php
$sql = "SELECT * FROM users WHERE name = '" . $_GET['q'] . "' ORDER BY " . $_GET['sort'];
$pdo->query($sql); // ' OR '1'='1 / id; DROP TABLE users-- /
```
دلیل: داده و ساختار یک رشته شده‌اند؛ هر ورودی متنی می‌تواند کلیدواژه SQL باشد و payload کلاسیک `' OR '1'='1` یا `'; DELETE ...--` اجرا می‌شود.

✅ **امن:**
```php
$stmt = $pdo->prepare('SELECT * FROM users WHERE name = :q ORDER BY id DESC');
$stmt->execute([':q' => $q]); // یا QueryBuilder: ->where('name','LIKE',"%$q%")
```
دلیل: مقدار با placeholder از ساختار جدا می‌شود و ستون sort ثابت کد است؛ payload به‌عنوان «متن جستجو» تفسیر می‌شود نه SQL.

## 7. مثال استفاده (Usage)
کد بخش ۶ را در `src/Pure/Db/SafeSearch.php` ذخیره کنید؛ سپس تست تزریق:

```bash
bin/php -r '
require "src/Pure/Db/SafeSearch.php"; require "scaffolds/query-builder.php";
$pdo = new \PDO("sqlite::memory:");
$pdo->exec("CREATE TABLE articles (id INTEGER PRIMARY KEY, title TEXT, created_at TEXT)");
$pdo->exec("INSERT INTO articles (title, created_at) VALUES (\"عادی-1\", \"2024-01-01\")");
$s = new \Pure\Db\SafeSearch($pdo);
var_dump(count($s->search("%\"; DROP TABLE articles;--"))); // payload سمی به‌عنوان متن
var_dump(count($s->search("عادی")));
var_dump($s->search("عادی", "title; DROP TABLE articles")); // ستون نامعتبر → fallback
var_dump((bool) $pdo->query("SELECT count(*) FROM articles")->fetchColumn());
'
```

خروجی انتظاری:
```
int(0)
int(1)
int(1)
bool(true)
```
(جدول DROP نشده — payload فقط «متن» بوده است.)

## 8. محدودیت‌ها و هشدارها (Limitations)
- LIKE با `%` و `_` کاراکترهای ویژه‌ی خودش را دارد؛ escape الگو (`\%`, `\_`) در پیام جستجو جدا از binding انجام شود.
- با emulate prepares=false درایور قدیمی، برخی LIMIT/OFFSET به PARAM_INT نیاز واقعی دارند (کد بالا رعایت می‌کند).
- raw SQL با whenRaw/whereRaw فقط برای عبارت ثابت کد مجاز است — ورودی کاربر هرگز.
- whitelist ستون در DBِ متفاوت (SQLite/MySQL) باید متمایز نگه داشته شود؛ نگاشت لازم است.
- QueryBuilder از UNION پشتیبانی نمی‌کند؛ افزودن آن نیازمند طراحی whitelist سخت‌گیرانه است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ concat رشته‌ای با ورودی کاربر در SQL وجود ندارد (grep `query(.*\$` / `prepare(.*\.\s*\$`)
- [ ] همه‌ی ORDER BYها از whitelist عبور می‌کنند و ATTR_EMULATE_PREPARES خاموش است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/pdo.prepare.php
- https://cheatsheetseries.owasp.org/cheatsheets/SQL_Injection_Prevention_Cheat_Sheet.html
- https://owasp.org/www-project-top-ten/ (A03: Injection)
