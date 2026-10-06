# S-15 — Multi-tenancy Isolation

## 1. هدف (Purpose)
تفکیک کامل داده‌ی Tenantها در یک دیتابیس مشترک: اعمال خودکار شرط `tenant_id` روی تمام Queryها با TenantScope/Repository، جلوگیری از نشت داده بین Tenantها و ارائه تست Isolation قابل اجرا با bin/php.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و PDO با درایور sqlite/mysql (scaffolds/pdo-factory.php)
- scaffolds/query-builder.php با `assertCol/assertOp` و binding خودکار
- هویت کاربر در Session شامل شناسه Tenant (نه از ورودی کاربر!)
- آشنایی با سند Query Builder (C-14) و Repository (C-15)

## 3. مفهوم (Concept)
در مدل Shared Database / Shared Schema، هر رکورد با ستون `tenant_id` برچسب‌گذاری می‌شود. ایزوله‌سازی یعنی: (۱) شناسه Tenant فقط از Session کاربر احرازشده خوانده شود، (۲) هر SELECT/UPDATE/DELETE به‌صورت خودکار `WHERE tenant_id = ?` بگیرد، (۳) در INSERT مقدار tenant از سرور تزریق شود نه کلاینت. TenantScope این قانون را در یک نقطه اعمال می‌کند تا فراموشی شرط در یک Query منفرد ممکن نباشد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | وضعیت |
|---|---|---|---|
| Row-level با tenant_id + Scope (این سند) | ساده، یک دیتابیس، backup واحد | خطای انسانی اگر Scope دور زده شود | ✅ انتخاب‌شده |
| Schema per Tenant | ایزوله‌سازی قوی | migration و نگهداشت N برابر | ⚠️ تعداد کم Tenant |
| Database per Tenant | قوی‌ترین جداسازی | هزینه زیرساخت و اتصالات | ⚠️ سازمانی |
| چک دستی tenant در هر query | بدون کد اضافه | یک فراموشی = نشت داده | ❌ ممنوع |

مقایسه با جایگزین: برخلاف چک دستی، Scope فراموشی را از ساختار ناممکن می‌کند؛ در برابر DB per Tenant ارزان‌تر و ساده‌تر است اما ایزوله‌سازی منطقی (نه فیزیکی) است.

## 5. طراحی (Design)
- `TenantScope` با شناسه Tenant از Session و متد `apply()` روی QueryBuilder
- `TenantRepository` تنها نقطه ساخت Query برای مدل‌های چنداجاره‌ای؛ سازنده فقط `PDO` و `tenantProvider` می‌گیرد
- تزریق شناسه Tenant از طریق `Closure` به‌صورت lazy از Session
- لایه دوم دفاع: constraint/trigger در DB برای رکوردهای بدون tenant_id
- تست Isolation: دو Tenant، رکورد مشترک، تلاش برای خواندن خارج از محدوده باید null برگرداند

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Security;

use Pure\Db\QueryBuilder;

final class TenantScope {
    public function __construct(private readonly \Closure $tenantProvider) {} // () => string
    public function id(): string { return ($this->tenantProvider)(); }
    /** افزودن شرط اجباری tenant به هر QueryBuilder */
    public function apply(QueryBuilder $qb, string $col = 'tenant_id'): QueryBuilder {
        return $qb->where($col, '=', $this->id()); // مقدار bind می‌شود، هرگز concat
    }
}

final class TenantRepository {
    public function __construct(
        private readonly \PDO $pdo,
        private readonly TenantScope $scope,
        private readonly string $table = 'invoices',
    ) {}
    private function qb(): QueryBuilder {
        $qb = (new QueryBuilder($this->pdo))->table($this->table);
        return $this->scope->apply($qb); // Scope همیشه قبل از شرط‌های دیگر
    }
    public function all(): array { return $this->qb()->select('*')->fetchAll(); }
    public function find(string $id): ?array {
        return $this->qb()->select('*')->where('id', '=', $id)->fetch(); // حتی find هم scoped!
    }
    public function create(array $row): bool {
        $row['tenant_id'] = $this->scope->id(); // از سرور تزریق، نه کلاینت
        return (new QueryBuilder($this->pdo))->table($this->table)->insert($row)->run()->rowCount() === 1;
    }
    public function delete(string $id): int {
        return $this->qb()->where('id', '=', $id)->delete()->run()->rowCount();
    }
}
```

❌ **ناامن:** `->where('tenant_id', '=', $_GET['tenant'])` — مهاجم با تغییر پارامتر به Tenant دیگر سوئیچ می‌کند (IDOR در سطح Tenant).
✅ **امن:** `new TenantScope(fn() => $session->get('tenant_id'))` — دلیل: شناسه Tenant فقط از سرور (Session احرازشده) می‌آید و در همه queryها bind می‌شود.

## 7. مثال استفاده (Usage)
کد بخش ۶ را در `src/Pure/Security/TenantScope.php` ذخیره کنید، سپس تست ایزوله:

```bash
bin/php -r '
require "src/Pure/Security/TenantScope.php"; require "scaffolds/query-builder.php";
$pdo = new \PDO("sqlite::memory:");
$pdo->exec("CREATE TABLE invoices (id TEXT, tenant_id TEXT, amount INT)");
$mk = fn(string $t) => new \Pure\Security\TenantRepository($pdo,
    new \Pure\Security\TenantScope(fn() => $t), "invoices");
$a = $mk("t-a"); $b = $mk("t-b");
$a->create(["id" => "i1", "amount" => 100]);
$b->create(["id" => "i1", "amount" => 200]);
var_dump(count($a->all()));            // فقط ۱ رکورد خودش
var_dump($a->find("i1")["amount"]);    // ۱۰۰ — نه ۲۰۰
var_dump($a->delete("i1"));            // ۱ — رکورد Tenant B دست‌نخورده
var_dump($b->find("i1") !== null);     // true — داده B سالم است
'
```

خروجی انتظاری:
```
int(1)
int(100)
int(1)
bool(true)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Query خام (raw SQL) خارج از Repository از Scope عبور می‌کند؛ دسترسی به DB را به Repository محدود کنید.
- JOINها به جداول دیگر tenant-دار باید هر جدول را scope کنند؛ Scope فقط جدول اصلی را پوشش می‌دهد.
- اگر شناسه Tenant در کش/لاگ بدون prefix ذخیره شود، خطر تداخل کلید وجود دارد؛ کلید کش را با tenant بسازید.
- Index ترکیبی `(tenant_id, id)` برای کارایی در حجم بالا الزامی است.
- Super-user/Job پس‌زمینه بدون Tenant: از provider صریح استفاده کنید نه null.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] شناسه Tenant فقط از Session و هرگز از ورودی کاربر خوانده نمی‌شود
- [ ] تست Isolation دو-Tenantه در CI اجرا می‌شود و نشت داده صفر است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/book.pdo.php
- https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html
- https://owasp.org/www-project-application-security-verification-standard/ (V4.1: General Access Control)
