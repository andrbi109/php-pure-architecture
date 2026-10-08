# R-46 — Query Builder سبک

## 1. هدف (Purpose)
ساخت یک Query Builder زنجیره‌ای سبک برای SELECT با شرط WHERE، با Binding کامل پارامتری از طریق PDO، اجرای امن و لاگ کوئری‌ها برای اشکال‌زدایی — بدون ساختن هیچ بخشی از SQL با مقدار ورودی کاربر.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای همه‌چیز با `bin/php` و افزونه‌ی pdo_mysql
- scaffoldها: `scaffolds/query-builder.php`، `scaffolds/pdo-factory.php`، `scaffolds/logger.php`
- پایگاه‌داده: MariaDB پورت 13306 (توجه: `pdo_sqlite` در sandbox غایب است؛ درایور `SQLite3` بومی جایگزین است)
- تمام فایل‌ها با `declare(strict_types=1);`
- امنیت خط پایه: بدون `eval/exec/shell_exec/system/passthru/proc_open/popen`

## 3. مفهوم (Concept)
Builder سه بخش دارد:
- **Compiler**: ستون‌ها و شرط‌ها را به SQL الگودار (placeholder) تبدیل می‌کند.
- **Binder**: مقادیر فقط به‌صورت پارامتر bound می‌شوند؛ SQL هرگز با مقدار کاربر ساخته نمی‌شود.
- **Logger**: SQL اجراشده + تعداد پارامترها (نه مقدار حساس) در `Pure\Logging\Logger` ثبت می‌شود — رفع M2-class: FQCN واقعی Pure\Logging است.
نام جدول/ستون با whitelist الگوی `[A-Za-z0-9_.]` اعتبارسنجی می‌شود تا identifier injection مسدود شود؛ عملگرهای شرط هم whitelist دارند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| Builder خودنویس + Binding | امن، سبک، قابل تدریس | پوشش کامل SQL ندارد | ✅ انتخاب این Recipe |
| SQL خام در Repository | شفافیت کامل | ریسک تزریق و تکرار کد | ⚠️ فقط با بازبینی |
| ORM کامل | امکانات بالا | وابستگی و پیچیدگی | ❌ |
| رشته‌سازی مستقیم ورودی | — | SQL Injection | ❌ ممنوع مطلق |

## 5. طراحی (Design)
- API زنجیره‌ای: `(new Qb($pdo))->table('users')->select(['id','name'])->where('id','=',$id)->first()`.
- عملگرهای مجاز فقط: `=, <>, <, >, <=, >=, LIKE, IN`؛ `where('col','IN',array)` به چند placeholder بسط می‌یابد؛ اجرا فقط با `prepare()` + `execute(params)`.

## 6. پیاده‌سازی (Implementation)

### گام ۱: کلاس Builder — `src/Db/Qb.php`
```php
<?php
declare(strict_types=1);

namespace App\Db;

final class Qb
{
    private string $table = '';
    /** @var array<int, array{0:string,1:string,2:mixed}> */
    private array $wheres = [];
    /** @var string[] */
    private array $cols = ['*'];

    public function __construct(private \PDO $pdo, private ?object $logger = null) {}

    public function table(string $t): self
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $t) !== 1) throw new \InvalidArgumentException('نام جدول نامعتبر');
        $this->table = $t;
        return $this;
    }

    public function select(array $cols): self
    {
        foreach ($cols as $c) {
            if (preg_match('/^[A-Za-z0-9_.\*]+$/', (string) $c) !== 1) {
                throw new \InvalidArgumentException('نام ستون نامعتبر');
            }
        }
        $this->cols = $cols;
        return $this;
    }

    public function where(string $col, string $op, mixed $val): self
    {
        $allowed = ['=', '<>', '<', '>', '<=', '>=', 'LIKE', 'IN'];
        if (!in_array($op, $allowed, true) || preg_match('/^[A-Za-z0-9_.]+$/', $col) !== 1) {
            throw new \InvalidArgumentException('عملگر یا ستون نامعتبر');
        }
        $this->wheres[] = [$col, $op, $val];
        return $this;
    }

    /** @return array{0:string,1:array<int,mixed>} [sql, params] */
    public function toSql(): array
    {
        if ($this->table === '') throw new \LogicException('جدول انتخاب نشده');
        $params = [];
        $sql = 'SELECT ' . implode(', ', $this->cols) . ' FROM ' . $this->table;
        if ($this->wheres !== []) {
            $parts = [];
            foreach ($this->wheres as [$c, $op, $v]) {
                if ($op === 'IN' && is_array($v)) {
                    $ph = [];
                    foreach ($v as $item) { $ph[] = '?'; $params[] = $item; }
                    $parts[] = $c . ' IN (' . implode(', ', $ph) . ')';
                } else {
                    $parts[] = $c . ' ' . $op . ' ?';
                    $params[] = $v;
                }
            }
            $sql .= ' WHERE ' . implode(' AND ', $parts);
        }
        return [$sql, $params];
    }

    public function first(): ?array
    {
        [$sql, $params] = $this->toSql();
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $this->logger?->info('qb.select', ['sql' => $sql, 'param_count' => count($params)]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }
}
```

### گام ۲: اتصال DB و اجرا — `bin/devtools/qb-demo.php`
```php
<?php
declare(strict_types=1);

require __DIR__ . '/../../scaffolds/pdo-factory.php';
require __DIR__ . '/../../scaffolds/logger.php';
require __DIR__ . '/../../src/Db/Qb.php';

use App\Db\Qb;
use Pure\Db\PDOFactory;
use Pure\Logging\Logger;

$pdo = PDOFactory::fromConfig(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306, 'database' => 'app', 'username' => 'app', 'password' => getenv('DB_PASS') ?: '', 'charset' => 'utf8mb4']);
$row = (new Qb($pdo, new Logger(__DIR__ . '/../../var/app.log')))
    ->table('users')->select(['id', 'name'])->where('id', '=', 7)->first();
var_dump($row);
```

## 7. مثال استفاده (Usage)
```bash
export DB_PASS='...'
bin/php bin/devtools/qb-demo.php
```
خروجی انتظاری:
```
array(2) { ["id"]=> string(1) "7" ["name"]=> string(5) "Zahra" }
```
(در لاگ `var/app.log`: `qb.select ... sql: SELECT id, name FROM users WHERE id = ?` — بدون مقدار پارامتر)

## 8. محدودیت‌ها و هشدارها (Limitations)
- پشتیبانی محدود: فقط SELECT با WHERE ساده‌ی AND؛ JOIN/ORDER BY/GROUP BY در این Recipe نیست.
- `pdo_sqlite` غایب است؛ تست با MariaDB پورت 13306 یا درایور `SQLite3` بومی انجام شود.
- پردازش‌ها ephemeral هستند؛ لاگ‌ها به فایل/DB فرستاده شود نه حافظه‌ی فرایند؛ مقدار پارامترها هرگز لاگ نشود (داده‌ی حساس/PHI) و توابع ممنوع استفاده نشده‌اند.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Binding کامل، whitelist شناسه‌ها و عملگرها، بدون لاگ مقدار حساس)
- [ ] هر اجرا در logger ثبت می‌شود

## 10. منابع و ارجاعات (References)
- php.net — `PDO::prepare`: https://www.php.net/manual/en/pdo.prepare.php
- php.net — `PDOStatement::execute`: https://www.php.net/manual/en/pdostatement.execute.php
- php.net — `preg_match`: https://www.php.net/manual/en/function.preg-match.php
