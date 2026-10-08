# R-28 — Multi-Tenant Application

## 1. هدف (Purpose)
ساخت اپلیکیشن چندمستأجری با تشخیص Tenant از روی Host، جداسازی کامل داده، اجرای Migration برای هر Tenant و تست Isolation — معماری‌ای که خطای «نشت داده بین مستأجرها» به‌صورت ساختاری غیرممکن شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `declare(strict_types=1)` در همه‌ی فایل‌ها.
- scaffoldهای `pdo-factory.php` (الگوی اتصال)، `migrator.php` و `pipeline.php` (Middleware).
- ذخیره‌گاه: افزونه‌ی بومی SQLite3 (فایل per-tenant) یا MariaDB روی پورت 13306 — `pdo_sqlite` غایب است.

## 3. مفهوم (Concept)
سه استراتژی جداسازی رایج است: DB جدا برای هر Tenant، جدول‌های جدا، یا جدول مشترک با ستون `tenant_id`. این Recipe «فایل DB برای هر Tenant» را انتخاب می‌کند: چون SQLite3 فایل‌محور است، هر Tenant فایل مستقل در `storage/tenants/` می‌گیرد و نشت داده با مرز فایل‌سیستم از بین می‌رود. Tenant از هدر `Host` با whitelist شناسایی و در یک `TenantContext` فقط‌خواندنی در طول درخواست نگه‌داری می‌شود؛ هر Repository فقط از Context اتصال می‌گیرد.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | هزینه | کاربرد |
| --- | --- | --- | --- |
| DB جدا per-tenant (انتخاب) | قوی‌ترین Isolation، بکاپ/حذف ساده | Migration برای هر Tenant | Sandbox و این Recipe |
| جدول مشترک + tenant_id | یک Migration، ساده‌تر | خطر فراموشی شرط WHERE | Tenantهای زیاد و سبک |
| Schema جدا در MariaDB | میانه‌ی خوب | مدیریت اتصال پیچیده‌تر | رشد متوسط |
| سرور DB جدا | کامل‌ترین | هزینه عملیاتی بالا | Enterprise |

## 5. طراحی (Design)
فایل‌ها: `config/tenants.php` (نگاشت Host → Tenant)، `src/Tenant/TenantContext.php`، `ResolveTenant.php` (Middleware)، `TenantDbFactory.php` و `PostRepository.php`. جریان: Request → `ResolveTenant` (Host → whitelist → Context) → Repository → `TenantDbFactory::for($ctx)` → Response. قاعده‌ی طلایی: هیچ کد دامنه‌ای مسیر DB را نمی‌سازد؛ فقط Context را می‌گیرد تا مسیر مستأجر در هیچ لایه‌ای قابل دستکاری نباشد.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — رجیستری Tenantها (whitelist)
```php
<?php declare(strict_types=1);
// config/tenants.php — فقط این فایل مسیر DB را می‌داند
return [
    'acme.app.test'   => ['id' => 'acme',   'db' => 'storage/tenants/acme.db',   'active' => true],
    'globex.app.test' => ['id' => 'globex', 'db' => 'storage/tenants/globex.db', 'active' => true],
];
```

### گام ۲ — Context و Middleware تشخیص
```php
<?php declare(strict_types=1);
// src/Tenant/TenantContext.php — شیء فقط‌خواندنی؛ شناسه و مسیر DB مستأجر
namespace App\Tenant;
final readonly class TenantContext
{
    public function __construct(public string $id, public string $dbPath) {}
}

// src/Tenant/ResolveTenant.php — Middleware تشخیص از روی Host
use Pure\Http\Request;
use Pure\Http\Response;
final class ResolveTenant
{
    /** @param array<string, array{id:string,db:string,active:bool}> $registry */
    public function __construct(private readonly array $registry) {}
    public function __invoke(Request $req, callable $next): Response
    {
        $conf = $this->registry[strtolower((string) ($req->header('Host') ?? ''))] ?? null;
        if ($conf === null || $conf['active'] !== true) { return new Response(404, [], 'Unknown tenant'); }
        $req->attributes['tenant'] = new TenantContext((string) $conf['id'], (string) $conf['db']);
        return $next($req);
    }
}
```

### گام ۳ — کارخانه‌ی DB هر مستأجر
```php
<?php declare(strict_types=1);
namespace App\Tenant;
use RuntimeException;
final class TenantDbFactory
{
    public function __construct(private readonly string $baseDir) {}
    public function for(TenantContext $ctx): SQLite3
    {
        $path = $this->baseDir . '/' . basename($ctx->dbPath); // دفاع دوم ضد مسیرescape
        if (!is_file($path) && !touch($path)) { throw new RuntimeException('cannot create tenant db'); }
        $db = new SQLite3($path); $db->busyTimeout(2000);
        return $db;
    }
}
```

### گام ۴ — Repository همیشه از Context
```php
<?php declare(strict_types=1);
namespace App\Tenant;
final class PostRepository
{
    public function __construct(private readonly TenantDbFactory $factory) {}
    /** @return list<string> */
    public function all(TenantContext $ctx): array
    {
        $res = $this->factory->for($ctx)->query('SELECT title FROM posts ORDER BY id DESC LIMIT 100'); // هر فراخوانی مسیر مستأجر خودش
        $out = [];
        while (($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) { $out[] = (string) $r['title']; }
        return $out;
    }
}
```

### گام ۵ — Migration برای هر Tenant
```php
<?php declare(strict_types=1);
// scripts/tenant-migrate.php
declare(strict_types=1);
use App\Tenant\TenantContext;
use App\Tenant\TenantDbFactory;
require __DIR__ . '/../src/autoload.php';
$registry = require __DIR__ . '/../config/tenants.php';
$factory = new TenantDbFactory(__DIR__ . '/../storage/tenants');
foreach ($registry as $conf) {
    if ($conf['active'] !== true) { continue; }
    $db = $factory->for(new TenantContext((string) $conf['id'], (string) $conf['db']));
    $db->exec('CREATE TABLE IF NOT EXISTS posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS migrations (name TEXT PRIMARY KEY, run_at TEXT NOT NULL)');
    fwrite(STDOUT, "migrated: {$conf['id']}\n");
}
```

### گام ۶ — تست Isolation
```php
<?php declare(strict_types=1);
// tests/TenantIsolationTest.php
use App\Tenant\TenantContext; use App\Tenant\TenantDbFactory;
$factory = new TenantDbFactory(__DIR__ . '/../../storage/tenants');
$a = new TenantContext('acme', 'storage/tenants/acme.db');
$b = new TenantContext('globex', 'storage/tenants/globex.db');
$factory->for($a)->exec("INSERT OR IGNORE INTO posts(title) VALUES ('فقط acme')");
$test->case('داده‌ی acme در globex دیده نمی‌شود', function () use ($test, $factory, $b) {
    $row = $factory->for($b)->query("SELECT COUNT(*) c FROM posts WHERE title = 'فقط acme'")->fetchArray(SQLITE3_ASSOC);
    $test->assertSame(0, (int) $row['c']);
});
```

## 7. مثال استفاده (Usage)
```
bin/php scripts/tenant-migrate.php
# خروجی: migrated: acme ← و سپس migrated: globex
curl -H "Host: acme.app.test" http://127.0.0.1:8000/posts   # → فقط پست‌های acme
curl -H "Host: unknown.app.test" http://127.0.0.1:8000/     # → 404 Unknown tenant
bin/php scripts/test-runner.php tests/TenantIsolationTest.php  # → PASS
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` در sandbox غایب است؛ از افزونه‌ی بومی SQLite3 استفاده کنید و برای Tenantهای سنگین MariaDB روی پورت 13306 با Schema جدا.
- پردازش‌ها ephemeral هستند؛ هر درخواست اتصال Tenant خود را تازه می‌سازد، Connection Pool نداریم و همه‌چیز با `bin/php` اجرا می‌شود (Tenant جدید = رکورد whitelist + Migration).
- تعداد بالای فایل DB بکاپ را پراکنده می‌کند؛ اسکریپت بکاپ باید فهرست Tenantها را پیمایش کند.
- هدر Host را هرگز بدون whitelist اعتماد نکنید (خطر Host Header Injection).

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (whitelist Host، readonly Context، basename ضد مسیرescape، پارامتر بایند)
- [ ] تست Isolation دو Tenant در مجموعه‌ی تست‌های اجباری است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/book.sqlite3.php — DB فایل‌محور
- https://www.php.net/manual/en/function.basename.php — پاک‌سازی مسیر
- https://www.php.net/manual/en/language.oop5.properties.php — readonly properties
