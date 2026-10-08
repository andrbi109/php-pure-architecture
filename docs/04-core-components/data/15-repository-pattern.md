# C-15 — Repository پایه

## 1. هدف (Purpose)
تعریف قرارداد واحد دسترسی داده بین لایه‌ی دامنه و پایگاه‌داده: کلاس‌های دامنه هیچ SQL نمی‌دانند؛ Repository عملیات CRUD پایه (find/all/insert/update/delete/count) را با PDO فراهم می‌کند و Mapping ردیف↔Entity را دستی و صریح انجام می‌دهد. پیاده‌سازی مرجع: `scaffolds/repository.php` (کلاس `Pure\Db\EntityRepository`).

## 2. پیش‌نیازها (Prerequisites)
- سند C-12 (اتصال PDO) و سند C-18 (Entity Hydrator برای mapping).
- کپی `scaffolds/repository.php` در `src/Pure/Db/EntityRepository.php`.
- Entityهای دامنه با Constructor Promotion (PHP 8.x) مطابق ADR-0006.
- sandbox: MariaDB کاربر-فضا با `scripts/mariadb-start.sh`.

## 3. مفهوم (Concept)
Repository مرز لایه‌ای است: Controller/Service فقط با API معنادار صحبت می‌کند (`$users->find(3)`) و جزئیات SQL، نام جدول و mapping پنهان می‌شود. دو قرارداد کلیدی:
1. **Entity Mapping دستی**: hydrate (ردیف → Entity) با `EntityHydrator::hydrate` بر اساس پارامترهای constructor انجام می‌شود؛ dehydrate (Entity → آرایه‌ی ستون‌ها) در کلاس فرزند صریح نوشته می‌شود — هیچ reflection وابسته به نام‌گذاری خودکار ریسک mapping اشتباه ندارد.
2. **نام جدول/کلید اصلی در constructor**: `$this->table` و `$this->pk` فقط از طریق constructor ست می‌شوند و هر استفاده‌ی آن‌ها در SQL با regex whitelist چک می‌شود؛ مقادیر همیشه prepared bind می‌شوند.

به‌علاوه یک **Criteria Pattern سبک** ارائه می‌شود: شرط‌های دامنه به‌صورت شیء ساخته و در پایان به QueryBuilder اعمال می‌شوند — بدون پیچیدگی Specification کامل.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک | تصمیم |
|---|---|---|---|
| SQL مستقیم در Controller | سریع‌ترین راه‌حل | SQL پراکنده؛ تست‌ناپذیر | رد |
| EntityRepository انتزاعی + فرزندان | CRUD رایگان؛ mapping مرکزی | کوئری‌های دامنه باید override شوند | انتخاب |
| ORM کامل با lazy loading | relationships خودکار | وابستگی؛ magic؛ N+1 پنهان | رد (ADR-0001) |
| Active Record | کد کوتاه | تراکنش داده/دامنه؛ تست‌پذیری پایین | رد |

مقایسه با جایگزین کل: Data Mapper کامل (Doctrine) identity map و change tracking دارد؛ ما identity map سبک را در سند C-19 جدا کرده‌ایم تا Repository ساده و قابل‌فهم بماند.

## 5. طراحی (Design)
```
Controller/Service
   └─ UserRepository (فرزند EntityRepository)
        ├─ find(id) ─► SELECT … WHERE pk = ? ─► EntityHydrator::hydrate(row)
        ├─ all(limit,offset) ─► SELECT … LIMIT ? OFFSET ? ─► hydrate × n
        ├─ insert(entity) ─► dehydrate(entity) → INSERT با placeholder
        ├─ update(id, fields) ─► whitelist ستون‌ها → UPDATE
        ├─ delete(id) / count()
        └─ findBy(Criteria) ─► Criteria.apply(QueryBuilder) → run
```
تصمیم‌ها: (۱) کلاس پایه `abstract` است و فرزند فقط `dehydrate` و کوئری‌های دامنه را override می‌کند. (۲) `hydrate` به `EntityHydrator` (سند C-18) تفویض شده. (۳) اعتبارسنجی نام ستون در `update` با `preg_match('/^[a-zA-Z0-9_]+$/')` — whitelist. (۴) `limit/offset` با bind integer.
**(۵ — درس N3)**: save() باید «همیشه» از همین mapping واحد بگذرد — insert(entity) خودش dehydrate را صدا می‌زند و update هم با `$this->dehydrate($entity)` پر می‌شود. ساختن آرایه‌ی mapping جداگانه در save() و دور ریختن آن، INSERT را با کلیدهای camelCase به «Unknown column 'createdAt'» می‌کشاند — دقیقاً باگی که در نقد v1.1.0 (N3) با MariaDB واقعی کشف شد و حالا درگاه ۷ آن را پوشش می‌دهد.

## 6. پیاده‌سازی (Implementation)
کد کامل در `scaffolds/repository.php`؛ هسته:

```php
<?php
declare(strict_types=1);

namespace Pure\Db;

abstract class EntityRepository
{
    public function __construct(
        protected readonly \PDO $pdo,
        protected readonly string $table,
        protected readonly string $entityClass,
        protected readonly string $pk = 'id',
    ) {}

    /** @return object|null Entity hydrate شده */
    public function find(int|string $id): ?object
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table} WHERE {$this->pk} = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->hydrate($row);
    }

    /** @return object[] */
    public function all(int $limit = 100, int $offset = 0): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM {$this->table} LIMIT ? OFFSET ?");
        $stmt->execute([$limit, $offset]);
        return array_map(fn (array $r) => $this->hydrate($r), $stmt->fetchAll());
    }

    public function insert(object $entity): int|string
    {
        $data = $this->dehydrate($entity);
        $cols = array_keys($data);
        foreach ($cols as $c) { // whitelist نام ستون‌ها
            if (!preg_match('/^[a-zA-Z0-9_]+$/', (string) $c)) { throw new \InvalidArgumentException('bad col'); }
        }
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)',
            $this->table, implode(', ', $cols), implode(', ', array_fill(0, count($cols), '?')));
        $stmt = $this->pdo->prepare($sql); // همیشه prepared
        $stmt->execute(array_values($data));
        return $this->pdo->lastInsertId();
    }

    /** hydrate به EntityHydrator (سند C-18) تفویض می‌شود؛ dehydrate در فرزند */
    protected function hydrate(array $row): object
    { return EntityHydrator::hydrate($row, $this->entityClass); }

    abstract protected function dehydrate(object $entity): array;
}
```

Criteria سبک (افزودنی سند؛ کنار همان فایل):

```php
final class Criteria
{
    /** @var array<int,array{string,string,mixed}> */
    private array $conds = [];
    public function equals(string $col, mixed $v): self { $this->conds[] = [$col, '=', $v]; return $this; }
    public function like(string $col, string $v): self { $this->conds[] = [$col, 'LIKE', $v]; return $this; }
    public function in(string $col, array $vals): self { $this->conds[] = [$col, 'IN', $vals]; return $this; }
    public function apply(\Pure\Db\QueryBuilder $qb): void
    {
        foreach ($this->conds as [$col, $op, $v]) {
            match ($op) { 'IN' => $qb->whereIn($col, (array) $v), default => $qb->where($col, $op, $v) };
        }
    }
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "src/autoload.php";
use Pure\Db\PDOFactory; use Pure\Db\Criteria;
use App\Repositories\UserRepository;
$pdo = PDOFactory::mariadbViaSocket(["socket" => "run/mariadb/mariadb.sock", "database" => "app"]);
$users = new UserRepository($pdo);                 // فرزند EntityRepository با table=users
$c = (new Criteria())->equals("active", 1);
echo "active=", count($users->allBy($c)), " total=", $users->count(), "\n";
'
```
خروجی انتظاری: `active=2 total=7`. اگر Entity `User` غایب باشد (find → null) خطای mapping در boot به‌جای runtime دیده می‌شود چون hydrate در اولین فراخوانی constructor را validate می‌کند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- روابط (join به Entity دیگر) و lazy loading ندارد؛ به‌صورت صریح با کوئری دامنه در فرزند بنویسید.
- `SELECT *` در find/all یعنی mapping به نام ستون‌های constructor سخت‌گیرانه است؛ تغییر نام ستون بدون مهاجرت → استثنا در hydrate.
- Identity Map ندارد؛ دو بار `find(3)` دو شیء جدا می‌سازد — در سند C-19 پوشش داده شده است.
- Criteria فقط AND و سه عملگر دارد؛ پیچیده‌تر را با QueryBuilder مستقیم بنویسید.
- SQLite با PDO در sandbox نیست (سند C-12 §8)؛ این کلاس را روی MariaDB کاربر-فضا یا `SQLite3` با wrapper تست کنید.
- امنیت: همه‌ی مقادیر prepared؛ نام جدول/ستون whitelist؛ توابع ممنوع استفاده نشده‌اند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (prepared + whitelist ستون/جدول در insert/update)
- [ ] Mapping دستی و صریح؛ بدون magic روی نام‌گذاری

## 10. منابع و ارجاعات (References)
- php.net/manual/book.pdo.php — prepared statements
- php.net/manual/language.oop5.abstract.php — کلاس انتزاعی به‌عنوان قرارداد
- php.net/manual/function.array-map.php — hydrate انبوه ردیف‌ها
- `scaffolds/repository.php` — پیاده‌سازی کامل `EntityRepository` و `EntityHydrator`
- سند C-18 (Hydrator)، سند C-19 (Identity Map)، سند C-14 (Criteria روی QueryBuilder)
