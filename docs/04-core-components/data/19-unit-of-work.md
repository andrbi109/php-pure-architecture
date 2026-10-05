# C-19 — Unit of Work سبک

## 1. هدف (Purpose)
هماهنگ‌کردن تغییرات روی چند Entity و نوشتن‌شان «یک‌جا در پایان عملیات، داخل یک تراکنش»: ثبت Entityهای جدید/ویرایش‌شده/حذف‌شده، حفظ یک Identity Map ساده برای جلوگیری از دو نسخه شدن یک رکورد در حافظه، و `flush` اتمی با `TransactionManager` (سند C-13). پیاده‌سازی کامل در §6 — مصرف‌کننده‌ی سند C-15 و C-18.

## 2. پیش‌نیازها (Prerequisites)
- سند C-13 (TransactionManager)، سند C-15 (EntityRepository)، سند C-18 (EntityHydrator).
- کپی scaffoldهای مربوطه در `src/Pure/Db/` مطابق PS-02.
- sandbox: MariaDB کاربر-فضا با `scripts/mariadb-start.sh`.

## 3. مفهوم (Concept)
Unit of Work (UoW) حافظه‌ی کاری تراکنش در لایه‌ی اپلیکیشن است: کد دامنه فقط «می‌گوید چه اتفاقی افتاده» (`registerNew/registerDirty/registerDeleted`) و نجات‌دهنده‌ی سازگاری، `flush` است که همه‌ی تغییرات را به‌ترتیب جدید→ویرایش→حذف، درون یک `BEGIN…COMMIT` اعمال می‌کند. اگر وسط flush استثنایی رخ دهد، کل دسته rollback می‌شود.

**Identity Map ساده**: نگاشت `class:id → object` در حافظه؛ هر بار که Repository رکوردی می‌خواند، اول از Map چک می‌شود تا دو `find(3)` همان شیء را برگردانند (پایه‌ی تشخیص dirty از طریق مقایسه‌ی مرجع). این Map فقط برای طول عمر یک درخواست است و هیچ state بین درخواست‌ها ندارد.

دامنه‌ی مسئولیت در معماری سبک ما عمداً کوچک است: tracking خودکار dirty (مقایسه‌ی snapshot) را نخریده‌ایم؛ caller صریحاً `registerDirty` صدا می‌زند — سادگی به‌جای magic.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک | تصمیم |
|---|---|---|---|
| Repository ساده + چند insert جدا | ساده‌ترین | حالت نیمه‌تمام روی خطا؛ چند تراکنش | برای عملیات تک‌ردیفی |
| UoW دستی با flush تراکنشی | اتمی بودن عملیات چند‌موجودیتی | باید dirty را صریح ثبت کرد | انتخاب |
| UoW با dirty tracking خودکار | بدون یادآوریِ registerDirty | snapshot/mirror پیچیدگی | رد در این نسخه |
| ORM کامل (Doctrine UoW) | کامل‌ترین | وابستگی سنگین (ADR-0001) | رد |

مقایسه با Repository ساده: Repository عملیات CRUD را حل می‌کند اما سازگاری بین چند عملیات را نه؛ UoW همان چند فراخوانی را در یک تراکنش بسته‌بندی می‌کند — جدول تصمیم در §4 همین را می‌سنجد.

## 5. طراحی (Design)
```
Service (OrderService::place)
 ├─ uow.get(User::class, 3, loader)      ← Identity Map (hit → همان شیء)
 ├─ uow.registerNew($order)
 ├─ uow.registerDirty($user)             ← تغییر credit
 ├─ uow.registerDeleted($cart)
 └─ uow.flush($tm, $persist)             ← BEGIN
      ├─ insert × n  (new)                ─ persist[class]['insert']
      ├─ update × n  (dirty)              ─ persist[class]['update']
      ├─ delete × n  (deleted)            ─ persist[class]['delete']
      └─ COMMIT  (استثنا → ROLLBACK + rethrow)
```
تصمیم‌ها: (۱) `flush` mapای از closureها می‌گیرد تا UoW به Repository خاصی وابسته نشود (تعریف قرارداد در همان caller). (۲) ترتیب اعمال ثابت است: new → dirty → deleted. (۳) بعد از flush موفق، صف‌ها خالی می‌شوند؛ Identity Map باقی می‌ماند تا پایان درخواست. (۴) هیچ تزریق از global state؛ همه‌چیز constructor.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

namespace Pure\Db;

final class UnitOfWork
{
    /** @var array<string,object> Identity Map: class:id → entity */
    private array $identity = [];
    /** @var list<object> */
    private array $new = [];
    /** @var list<object> */
    private array $dirty = [];
    /** @var list<object> */
    private array $deleted = [];

    private static function key(string $class, int|string $id): string
    { return $class . ':' . $id; }

    /** ثبت شیء خوانده‌شده از DB در Identity Map */
    public function track(object $entity, int|string $id): void
    { $this->identity[self::key($entity::class, $id)] = $entity; }

    /** خواندن با Identity Map؛ اگر غایب بود loader اجرا و نتیجه track می‌شود */
    public function get(string $class, int|string $id, ?callable $loader = null): ?object
    {
        if (isset($this->identity[self::key($class, $id)])) {
            return $this->identity[self::key($class, $id)]; // همان شیء قبلی
        }
        if ($loader === null) { return null; }
        $e = $loader($id);
        if ($e !== null) { $this->track($e, $id); }
        return $e;
    }

    public function registerNew(object $e): void   { $this->new[] = $e; }
    public function registerDirty(object $e): void { $this->dirty[] = $e; }
    public function registerDeleted(object $e): void { $this->deleted[] = $e; }

    /**
     * اعمال همه‌ی تغییرات در یک تراکنش. $persist ساختار:
     * [Class::class => ['insert'=>fn(object):void,'update'=>fn(object):void,'delete'=>fn(object):void]]
     */
    public function flush(TransactionManager $tm, array $persist): array
    {
        $snapshot = [$this->new, $this->dirty, $this->deleted];
        $done = ['new' => 0, 'dirty' => 0, 'deleted' => 0];
        try {
            $tm->transaction(function () use ($persist, &$done): void {
                foreach ($this->new as $e) { $persist[$e::class]['insert']($e); $done['new']++; }
                foreach ($this->dirty as $e) { $persist[$e::class]['update']($e); $done['dirty']++; }
                foreach ($this->deleted as $e) { $persist[$e::class]['delete']($e); $done['deleted']++; }
            });
        } catch (\Throwable) {
            [$this->new, $this->dirty, $this->deleted] = $snapshot; // صف‌ها باقی می‌مانند
            throw;
        }
        $this->new = $this->dirty = $this->deleted = [];
        return $done;
    }
}
```

نکته: closureهای `persist` خودشان prepared statements با whitelist ستون (سند C-15) استفاده می‌کنند؛ UoW هیچ SQL نمی‌داند.

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "src/autoload.php";
use Pure\Db\PDOFactory; use Pure\Db\TransactionManager; use Pure\Db\UnitOfWork;
$pdo = PDOFactory::mariadbViaSocket(["socket" => "run/mariadb/mariadb.sock", "database" => "app"]);
$tm = new TransactionManager($pdo); $uow = new UnitOfWork();
$user = $uow->get(App\Models\User::class, 3, fn ($id) => (new App\Repositories\UserRepository($pdo))->find($id));
echo "identity-hit=", ($uow->get(App\Models\User::class, 3) === $user) ? "true" : "false", "\n";
$uow->registerDirty($user);
$done = $uow->flush($tm, [App\Models\User::class => [
    "insert" => fn ($e) => null, "update" => fn ($e) => null, "delete" => fn ($e) => null,
]]);
echo "dirty=", $done["dirty"], "\n";
'
```
خروجی انتظاری: `identity-hit=true` (دو get، یک شیء) و سپس `dirty=1`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Dirty tracking خودکار ندارد: فراموشی `registerDirty` یعنی تغییر می‌ماند در حافظه ولی به DB نمی‌رسد.
- Identity Map بین درخواست‌ها معتبر نیست (no shared memory) و برای داده‌های تغییر یافته توسط فرآیند دیگر stale می‌شود — برای ویرایش هم‌زمان، قفل منطقی/ستون version لازم است.
- flush تراکنشی است ولی commit دیتابیس در PHP-FPM هرگز جایگزین قفل صف نمی‌شود؛ صف‌ها per-process هستند.
- در sandbox پردازش MariaDB در هر نشست دوباره استارت می‌شود (datadir ماندگار)؛ Identity Map فقط داخل یک اجرای `bin/php` معنا دارد.
- SQLite با PDO در sandbox نیست (سند C-12 §8)؛ تست را روی MariaDB کاربر-فضا انجام دهید.
- امنیت: UoW هیچ SQL مستقیمی ندارد؛ همه‌ی نوشتن‌ها از closureهای prepared عبور می‌کنند؛ توابع ممنوع استفاده نشده‌اند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (SQL فقط در closureهای prepared؛ تراکنش با rollback)
- [ ] Identity Map ساده + flush یک‌تراکنشی با حفظ صف‌ها روی خطا

## 10. منابع و ارجاعات (References)
- php.net/manual/pdo.transactions.php — تراکنش دور flush
- php.net/manual/language.oop5.magic.php — منطق مقایسه‌ی مرجع اشیاء
- php.net/manual/function.spl-object-id.php — اگر tracking با id شیء توسعه یابد
- `scaffolds/transaction-manager.php` و `scaffolds/repository.php` — اجزای هم‌گروه
- سند C-13، سند C-15، سند C-18 — پیش‌نیازهای مستقیم
