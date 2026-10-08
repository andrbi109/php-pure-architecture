# R-21 — RBAC کامل

## 1. هدف (Purpose)
برپایی کنترل دسترسی نقش‌محور (RBAC) کامل و بدون وابستگی خارجی: جدول‌های نقش/مجوز/اتصال، سرویس تصمیم‌گیری، Middleware حفاظت مسیر، Policy برای منطق دامنه و یک پنل مدیریت سبک — لایه‌ای شفاف، قابل‌تست و جاسازی‌شدنی در Pipeline.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `declare(strict_types=1)` در همه‌ی فایل‌های پروژه.
- scaffoldهای `session.php` (کاربر جاری)، `pipeline.php` (Middleware)، `validator.php` و `csrf.php` (فرم‌های پنل).
- ذخیره‌گاه: افزونه‌ی بومی SQLite3 یا MariaDB روی پورت 13306 — `pdo_sqlite` در sandbox موجود نیست.

## 3. مفهوم (Concept)
سه موجودیت کاربر/نقش/مجوز با دو رابطه‌ی چند‌به‌چند (`user_roles` و `role_permissions`). تصمیم `hasPermission(userId, perm)` یعنی «مجوز در نقش‌های فعال کاربر یا wildcard `*`». Middleware فقط مسیر را به مجوز ترجمه می‌کند (`POST /users` → `users.create`)؛ Policy تصمیم‌های دامنه‌ای مثل «مالک سند بودن» را می‌گیرد. نقش‌های کاربر یک‌بار در هر درخواست بارگذاری و کش می‌شوند.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | هزینه | کاربرد |
| --- | --- | --- | --- |
| join در SQL برای هر چک | بدون کش، همیشه به‌روز | کوئری سنگین‌تر | چک‌های پراکنده |
| کش نقش‌ها در حافظه‌ی درخواست (انتخاب) | تصمیم سریع بدون I/O اضافه | منقضی پس از تغییر نقش | پیش‌فرض این Recipe |
| فایل JSON نقش‌ها | بدون DB | هم‌روندی ضعیف | ابزار کوچک داخلی |
| Middleware بدون Policy | سادگی | دسترسی شیء‌محور را پوشش نمی‌دهد | مسیرهای coarse |

## 5. طراحی (Design)
ساختار: `src/Auth/RoleRepository.php`، `PermissionChecker.php`، `RequirePermission.php` (Middleware)، `Policy.php` و `AdminController.php` (CRUD سبک). جریان: Request → `RequirePermission('users.view')` → Router → Controller → `Policy::can()` → Response. فقط نقش `admin` مجوز wildcard می‌گیرد؛ تغییر نقش‌ها فقط از پنل با فرم POST دارای توکن CSRF.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — اسکیمای جدول‌ها
```php
<?php declare(strict_types=1);
// database/migrations/005_rbac.php
$db = new SQLite3(__DIR__ . '/../../storage/app.db');
$db->exec("CREATE TABLE IF NOT EXISTS roles (id INTEGER PRIMARY KEY, name TEXT UNIQUE NOT NULL); CREATE TABLE IF NOT EXISTS permissions (id INTEGER PRIMARY KEY, name TEXT UNIQUE NOT NULL);
CREATE TABLE IF NOT EXISTS role_permissions (role_id INTEGER NOT NULL, permission_id INTEGER NOT NULL, PRIMARY KEY(role_id, permission_id)); CREATE TABLE IF NOT EXISTS user_roles (user_id INTEGER NOT NULL, role_id INTEGER NOT NULL, PRIMARY KEY(user_id, role_id));
INSERT OR IGNORE INTO roles(name) VALUES ('admin'),('editor'),('viewer'); INSERT OR IGNORE INTO permissions(name) VALUES ('users.view'),('users.create'),('posts.edit'),('admin.panel');");
```

### گام ۲ — RoleRepository: مجوزهای یک کاربر
```php
<?php declare(strict_types=1);
namespace App\Auth;
final class RoleRepository
{
    public function __construct(private readonly SQLite3 $db) {}
    public function permissionsOf(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT DISTINCT p.name FROM permissions p
            JOIN role_permissions rp ON rp.permission_id = p.id
            JOIN user_roles ur ON ur.role_id = rp.role_id WHERE ur.user_id = :uid');
        $stmt->bindValue(':uid', $userId, SQLITE3_INTEGER);
        $out = []; $res = $stmt->execute();
        while (($row = $res->fetchArray(SQLITE3_ASSOC)) !== false) { $out[] = (string) $row['name']; }
        return $out;
    }
}
```

### گام ۳ — PermissionChecker با کش درون‌درخواستی
```php
<?php declare(strict_types=1);
namespace App\Auth;
final class PermissionChecker
{
    private array $cache = [];
    public function __construct(private readonly RoleRepository $roles) {}
    public function has(int $userId, string $permission): bool
    {
        if (!array_key_exists($userId . '|' . $permission, $this->cache)) {
            $perms = $this->roles->permissionsOf($userId);
            $this->cache[$userId . '|' . $permission] = in_array('*', $perms, true) || in_array($permission, $perms, true);
        }
        return $this->cache[$userId . '|' . $permission];
    }
}
```

### گام ۴ — Middleware حفاظت مسیر
```php
<?php declare(strict_types=1);
namespace App\Auth;
use Pure\Http\Request;
use Pure\Http\Response;
final class RequirePermission
{
    public function __construct(private readonly PermissionChecker $checker, private readonly string $permission) {}
    public function __invoke(Request $req, callable $next): Response
    {
        $userId = (int) ($_SESSION['user_id'] ?? 0); // از scaffold session.php
        if ($userId === 0) { return new Response(302, ['Location' => '/login'], ''); }
        if (!$this->checker->has($userId, $this->permission)) { return new Response(403, [], 'Forbidden'); }
        return $next($req);
    }
}
```

### گام ۵ — Policy دامنه‌ای
```php
<?php declare(strict_types=1);
namespace App\Auth;
final class Policy
{
    private array $rules = [];
    public function define(string $ability, callable $rule): void { $this->rules[$ability] = $rule; }
    public function can(array $user, string $ability, mixed $subject): bool
    {
        return (bool) ($this->rules[$ability] ?? static fn () => false)($user, $subject);
    }
}
// نمونه: $policy->define('post.edit', fn(array $u, array $p) => $u['id'] === (int) $p['author_id']);
```

### گام ۶ — پنل مدیریت سبک
```php
<?php declare(strict_types=1);
namespace App\Auth;
use Pure\Http\Response;
final class AdminController
{
    public function __construct(private readonly SQLite3 $db) {}
    public function index(): Response
    {
        $res = $this->db->query('SELECT r.name AS role, p.name AS perm FROM role_permissions rp
            JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id');
        $html = '<h1>نقش‌ها و مجوزها</h1><ul>';
        while (($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
            $html .= '<li>' . htmlspecialchars((string) $r['role'], ENT_QUOTES) . ' → ' . htmlspecialchars((string) $r['perm'], ENT_QUOTES) . '</li>';
        }
        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], $html . '</ul>');
    }
}
// تغییر نقش‌ها فقط با فرم POST دارای توکن CSRF (scaffold csrf.php) و اعتبارسنجی validator.php.
```

## 7. مثال استفاده (Usage)
```php
$rbac = new App\Auth\PermissionChecker(new App\Auth\RoleRepository($db));
$pipeline->use(new App\Auth\RequirePermission($rbac, 'users.view'));
```
اجرا: `bin/php scripts/migrate.php && bin/php scripts/serve.php &` سپس `curl -i http://127.0.0.1:8000/admin/roles`.
خروجی انتظاری: بدون نشست → HTTP 302 به `/login`؛ نقش `viewer` → HTTP 403؛ کاربر `admin` → HTTP 200 و فهرست «نقش → مجوز».

## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` در sandbox غایب است؛ از افزونه‌ی بومی SQLite3 یا MariaDB روی پورت 13306 استفاده کنید.
- پردازش‌ها ephemeral هستند (در هر نشست استارت می‌شوند)؛ کش نقش‌ها بین نشست‌ها باقی نمی‌ماند.
- همه‌ی اجراها با `bin/php` انجام می‌شود؛ daemon ماندگار وجود ندارد.
- wildcard `*` فقط برای نقش admin؛ در غیر این صورت خطر افزایش سطح دسترسی (privilege creep).
- پنل مدیریت سبک است: تاریخچه‌ی تغییرات و Audit Log در این Recipe نیست.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (پارامتر بایند، escape خروجی، CSRF روی فرم‌ها)
- [ ] برای هر عملیات حساس یک Policy دامنه‌ای تعریف و تست شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/book.sqlite3.php
- https://www.php.net/manual/en/function.htmlspecialchars.php
- https://www.php.net/manual/en/ref.session.php
