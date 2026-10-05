# C-14 — Query Builder سبک

## 1. هدف (Purpose)
ساخت SQL برای چهار عملیات پایه (SELECT/INSERT/UPDATE/DELETE) به‌صورت زنجیره‌ای، با Binding خودکار همه‌ی مقادیر و اعتبارسنجی whitelist برای نام جدول/ستون و عملگر — بدون ORM و بدون وابستگی. هدف نهایی: حذف concat رشته‌ای از کد اپلیکیشن و بستن مسیر SQL Injection در سطح سازنده، نه در سطح انضباط برنامه‌نویس. پیاده‌سازی مرجع: `scaffolds/query-builder.php`.

## 2. پیش‌نیازها (Prerequisites)
- سند C-12 برای اتصال PDO؛ کپی `scaffolds/query-builder.php` در `src/Pure/Db/QueryBuilder.php`.
- قواعد Prepared Statement در سند S-22 و Security Baseline در ADR-0008.
- الگوی whitelist برای ورودی‌ها مطابق سند S-30.

## 3. مفهوم (Concept)
قاعده‌ی طلایی: «مقدار» همیشه پارامتر bind می‌شود و هرگز به SQL concat نمی‌شود؛ «شناسه» (نام جدول/ستون/عملگر) قابل bind نیست چون placeholder جای شناسه را نمی‌گیرد — پس باید whitelist شود. Builder دو خط دفاعی دارد:
1. `assertCol` برای نام جدول/ستون: فقط کاراکترهای مجاز (`a-zA-Z0-9_ .*,()'"`=-`) و ممنوعیت صریح `;`, `--`, `UNION`, `SELECT`.
2. `assertOp` برای عملگر: فقط فهرست بسته‌ی `=, !=, <>, <, >, <=, >=, LIKE, NOT LIKE, IS, IS NOT`.

جهت ORDER BY هم با `strtoupper` به دو مقدار ASC/DESC محدود می‌شود. همه‌ی مقادیر در آرایه‌ی `bindings` جمع و در `run()` با `bindValue` به placeholderهای `?` متصل می‌شوند. `whereRaw` دریچه‌ی کنترل‌شده برای عبارت‌های پیچیده است: فقط ثابت‌های خودِ کد (نه ورودی کاربر) و فقط با binding برای مقادیر.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک | تصمیم |
|---|---|---|---|
| SQL خام + prepared دستی | کنترل کامل | boilerplate تکراری؛ شانس concat اشتباهی | برای کوئری‌های خاص |
| QueryBuilder سبک | زنجیره‌ای؛ binding خودکار؛ whitelist مرکزی | پوشش محدود SQL پیشرفته | انتخاب پیش‌فرض |
| ORM کامل (Doctrine/Eloquent) | relationships، eager loading | وابستگی سنگین؛ magic؛ کندی | رد (ADR-0001) |
| `whereRaw` بدون محدودیت | انعطاف حداکثری | بازگشت مسیر تزریق | فقط ثابتِ کد + binding |

مقایسه با جایگزین کل: builderهای کتابخانه‌ای join/groupBy/subquery کامل‌تری دارند ولی سیاست صفر وابستگی را می‌شکنند؛ Builder ما ~۱۸۰ خط است و ۹۰٪ کوئری‌های CRUD را می‌پوشاند؛ برای بقیه، SQL خامِ prepared مجاز است.

## 5. طراحی (Design)
```
QueryBuilder(pdo)
 ├─ table('users')               ─ assertCol → whitelist نام جدول
 ├─ select('id','email')         ─ assertCol × n
 ├─ where('active','=',1)        ─ assertCol + assertOp → bindings[]
 ├─ whereIn('id',[3,5,7])        ─ placeholderهای ?… → bindings[]
 ├─ join('orders','orders.user_id = users.id') ─ assertCol دوطرفه
 ├─ orderBy('created_at','DESC') ─ whitelist جهت
 └─ run(): prepare → bindValue → execute → PDOStatement
    └─ fetchAll() / fetch() / count() / build()   ← میان‌بُرهای مصرف
```
تصمیم‌ها: (۱) Builder stateful و یک‌بارمصرف است؛ برای کوئری جدید نمونه‌ی جدید بساز. (۲) همه‌ی متدها `self` برمی‌گردانند (fluent). (۳) `count()` موقتاً ستون‌ها را به `COUNT(*) AS c` تبدیل می‌کند و برمی‌گرداند. (۴) خطاها با `InvalidArgumentException` فوری پرتاب می‌شوند (fail-fast).

## 6. پیاده‌سازی (Implementation)
هسته‌ی امنیتی (کد کامل شامل select/join/insert/update/delete در `scaffolds/query-builder.php`):

```php
<?php
declare(strict_types=1);

namespace Pure\Db;

final class QueryBuilder
{
    private string $table = '';
    /** @var array<int,string> */ private array $wheres = [];
    /** @var array<int,mixed> */ private array $bindings = [];

    public function __construct(private readonly \PDO $pdo) {}

    public function table(string $table): self
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            throw new \InvalidArgumentException('bad table name'); // whitelist نام جدول
        }
        $this->table = $table;
        return $this;
    }

    public function where(string $col, string $op, mixed $value): self
    {
        self::assertCol($col);
        self::assertOp($op);
        $this->wheres[] = "{$col} {$op} ?";
        $this->bindings[] = $value; // مقدار همیشه bind می‌شود، هرگز concat
        return $this;
    }

    public function whereIn(string $col, array $values): self
    {
        self::assertCol($col);
        $ph = implode(', ', array_fill(0, count($values), '?'));
        $this->wheres[] = "{$col} IN ({$ph})";
        foreach ($values as $v) { $this->bindings[] = $v; }
        return $this;
    }

    /** فقط برای عبارت‌های ثابتِ خودِ کد؛ ورودی کاربر ممنوع */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        $this->wheres[] = '(' . $sql . ')';
        foreach ($bindings as $v) { $this->bindings[] = $v; }
        return $this;
    }

    private static function assertCol(string $c): void
    {
        if (!preg_match('/^[a-zA-Z0-9_ .*,()\'"`=-]+$/', $c)
            || preg_match('/--|;|\bUNION\b|\bSELECT\b/i', $c)) {
            throw new \InvalidArgumentException("unsafe column/expression: {$c}");
        }
    }

    private static function assertOp(string $op): void
    {
        if (!in_array(strtoupper($op),
            ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE', 'IS', 'IS NOT'], true)) {
            throw new \InvalidArgumentException("unsafe operator: {$op}");
        }
    }
}
```

## 7. مثال استفاده (Usage)
تست امنیتی تزریقی + کوئری عادی:

```bash
bin/php -r '
require "src/autoload.php";
use Pure\Db\PDOFactory; use Pure\Db\QueryBuilder;
$pdo = PDOFactory::mariadbViaSocket(["socket" => "run/mariadb/mariadb.sock", "database" => "app"]);
$qb = new QueryBuilder($pdo);
try { // سناریوی تزریق: رشته‌ی مخرب به‌عنوان نام ستون
    $qb->table("users")->where("1=1; DROP TABLE users", "=", "x")->run();
    echo "NOT BLOCKED (bug!)\n";
} catch (\InvalidArgumentException $e) {
    echo "blocked: ", $e->getMessage(), "\n";
}
$rows = (new QueryBuilder($pdo))->table("users")->select("id", "email")
    ->where("active", "=", 1)->orderBy("id", "DESC")->limit(5)->fetchAll();
echo "rows=", count($rows), "\n";
'
```
خروجی انتظاری: `blocked: unsafe column/expression: 1=1; DROP TABLE users` سپس `rows=N`. SQL تولیدشده برای کوئری دوم: `SELECT id, email FROM users WHERE active = ? ORDER BY id DESC LIMIT 5`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- ترکیب شرط‌ها فقط با AND است؛ OR با `whereRaw('col = ? OR col2 = ?', [...])`.
- Subquery ندارد؛ aggregateها با `select('COUNT(*) AS c')` دستی نوشته می‌شوند.
- `whereRaw` تنها نقطه‌ی خطر است: ورودی کاربر را هرگز به پارامتر `$sql` نفرست — فقط مقادیر از طریق bindings.
- SQLite در sandbox با PDO در دسترس نیست (سند C-12 §8)؛ اگر از `SQLite3` خام استفاده می‌کنید این Builder را مستقیم به آن وصل نکنید — Dialect placeholderها باید PDO باشد.
- توابع ممنوع (`eval/exec/shell_exec/system/passthru/proc_open/popen`) هیچ‌جا استفاده نشده‌اند و «دور زدن محدودیت» با آن‌ها ممنوع است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (whitelist جدول/ستون/عملگر + binding خودکار همه‌ی مقادیر)
- [ ] تست تزریقی منفی دارد (assertCol/assertOp ورودی مخرب را رد می‌کنند)

## 10. منابع و ارجاعات (References)
- php.net/manual/pdo.prepared-statements.php — prepared و binding
- php.net/manual/function.pdo.prepare.php — placeholder و bindValue
- php.net/manual/function.preg-match.php — whitelist با regex
- php.net/manual/function.in-array.php — فهرست بسته‌ی عملگرها
- `scaffolds/query-builder.php` — پیاده‌سازی کامل (join/orderBy/limit/insert/update/delete/count)
- سند S-22، سند C-15 (مصرف Builder در Repository)
