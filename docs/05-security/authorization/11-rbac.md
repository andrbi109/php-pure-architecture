# S-11 — RBAC (Role-Based Access Control)

## 1. هدف (Purpose)
مدل نقش‌محور: Role → Permission → User؛ بررسی دسترسی در Middleware و Policy؛ کش Permissionها با ابطال صریح؛ ارائه‌ی کد کامل `Rbac` + جدول نقش‌ها و ترکیب با Policy مالکیت.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و pdo_sqlite
- scaffolds/pdo-factory.php، scaffolds/session.php، scaffolds/cache.php
- جداول: `users`، `roles`، `permissions`، `role_permission`، `user_role` (طرح در طراحی)

## 3. مفهوم (Concept)
در RBAC دسترسی‌ها به «نقش» چسبیده‌اند نه به فرد: کاربر نقش می‌گیرد و نقش Permission دارد. قواعد طراحی:
- بررسی همیشه با Permission (`post.delete`) نه نام نقش (`admin`) — نقش‌ها متغیرند، Permissionها قرارداد پایدار API هستند؛ **Deny پیش‌فرض** (fail closed): نبود Permission یعنی رد.
- کش: `permissionsOf` per-process در scaffolds/cache.php با TTL ۳۰۰s؛ هر تغییر نقش/Permission باید `invalidate` صریح صدا بزند.
- Middleware پاسخ ۴۰۳ بدون جزئیات می‌دهد (عدم افشای منطق تصمیم).

## 4. تحلیل گزینه‌ها (Trade-offs)
| مدل | بیان دسترسی | پیچیدگی | مناسب برای |
|---|---|---|---|
| RBAC (انتخاب) | «نقش X اجازه‌ی P دارد» | کم–متوسط | سازمان با نقش‌های مشخص |
| ABAC (S-12) | ویژگی‌های User/Resource/Context | متوسط | قواعد زمینه‌ای و مالکیت |
| ACL (S-13) | per-resource | زیاد در مقیاس | اشتراک فایل/سند |
انتخاب RBAC به‌عنوان ستون فقرات + Policy مالکیت برای موارد per-resource؛ عذر: سادگی ممیزی و پوشش اکثر نیازها؛ ترکیب سه مدل در این مجموعه طراحی شده است.

## 5. طراحی (Design)
```sql
CREATE TABLE roles(id INTEGER PRIMARY KEY, name TEXT UNIQUE);            -- editor
CREATE TABLE permissions(id INTEGER PRIMARY KEY, name TEXT UNIQUE);      -- post.create
CREATE TABLE role_permission(role_id INTEGER, permission_id INTEGER);
CREATE TABLE user_role(user_id INTEGER, role_id INTEGER, PRIMARY KEY(user_id, role_id));
```
API: `can(userId, permission): bool` — `permissionsOf(userId): array` — `assignRole/revokeRole` — `invalidate(userId)` — `require(userId, permission)` (Middleware، fail closed).

جدول نقش‌های پیش‌فرض:
| نقش | Permissionها |
|---|---|
| editor | post.create, post.edit.own, post.publish |
| moderator | post.delete.any, comment.moderate |
| admin | همه به‌جز user.delete (توسط مالک سیستم) |

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
if ($_SESSION['role'] === 'admin') {          // اعتماد به داده‌ی سمت کلاینت/نشست خام
    deletePost($_GET['id']);                  // بدون Prepared Statement؛ بدون مالکیت
}
// یا: if ($user['is_admin'] == 1)  // flag بولی: غیرقابل‌توسعه، ممیزی‌ناپذیر، == loose
```
دلیل: تصمیم امنیتی بر داده‌ای که کلاینت می‌بیند/می‌نویسد؛ چک نام نقش به‌جای Permission یعنی هر تغییر نقش‌بندی کد را دست می‌زند؛ `==` جuggling دارد.

✅ **کد امن — Rbac کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Authz;
use PDO;
use Pure\Core\Cache;
final class Rbac
{
    public function __construct(private PDO $db, private Cache $cache) {}
    public function can(int $userId, string $permission): bool
    {
        $map = $this->permissionsOf($userId);
        return isset($map[$permission]) || isset($map['*']);
    }
    /** @return array<string, true> */
    public function permissionsOf(int $userId): array
    {
        $key = "rbac:u$userId";
        $cached = $this->cache->get($key);
        if (is_array($cached)) return $cached;
        $st = $this->db->prepare(
            'SELECT p.name FROM permissions p
             JOIN role_permission rp ON rp.permission_id = p.id
             JOIN user_role ur ON ur.role_id = rp.role_id
             WHERE ur.user_id = :u'
        );
        $st->execute(['u' => $userId]);
        $map = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $name) $map[(string) $name] = true;
        $this->cache->set($key, $map, 300); return $map;
    }
    public function assignRole(int $userId, string $role): void
    {
        $this->db->prepare(
            'INSERT INTO user_role (user_id, role_id)
             SELECT :u, id FROM roles WHERE name = :r ON CONFLICT DO NOTHING'
        )->execute(['u' => $userId, 'r' => $role]);
        $this->invalidate($userId);
    }
    public function revokeRole(int $userId, string $role): void
    {
        $this->db->prepare(
            'DELETE FROM user_role WHERE user_id = :u
               AND role_id = (SELECT id FROM roles WHERE name = :r)'
        )->execute(['u' => $userId, 'r' => $role]);
        $this->invalidate($userId);
    }
    public function invalidate(int $userId): void { $this->cache->delete("rbac:u$userId"); }
    /** Middleware-guard: fail closed و بدون افشای دلیل */
    public function require(int $userId, string $permission): void
    {
        if (!$this->can($userId, $permission)) {
            http_response_code(403); header('Content-Type: text/plain; charset=UTF-8');
            exit("Forbidden\n");
        }
    }
}
```
✅ **Policy مالکیت (پیوند با S-12):**
```php
final class PostPolicy
{
    public function __construct(private Rbac $rbac, private PDO $db) {}
    public function canEdit(int $userId, int $postId): bool
    {
        if ($this->rbac->can($userId, 'post.edit.any')) return true;
        $st = $this->db->prepare('SELECT author_id FROM posts WHERE id = :p'); $st->execute(['p' => $postId]);
        return (int) $st->fetchColumn() === $userId;    // مالکیت = edit.own
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/rbac.php
$rbac = new App\Authz\Rbac($pdo, $cache); $rbac->assignRole(1, 'editor');
var_dump($rbac->can(1, 'post.create'));    // bool(true)
var_dump($rbac->can(1, 'user.delete'));    // bool(false) — deny پیش‌فرض
$rbac->revokeRole(1, 'editor');
var_dump($rbac->can(1, 'post.create'));    // bool(false) — کش باطل شد
```
خروجی انتظاری: `bool(true)`، `bool(false)`، `bool(false)` — Permission پذیرفته، Permission ناموجود رد، پس از حذف نقش حتی با کش رد می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- RBAC زمینه را نمی‌بیند (زمان، IP، مالکیت) — لایه‌ی S-12/S-13 برای این‌ها لازم است.
- TTL کش ۳۰۰s یعنی ابطال نقش بدون `invalidate` تا TTL تأخیر می‌خورد؛ هر نقطه‌ی تغییر باید invalidate کند.
- سلسله‌مراتب نقش (ارث‌بری role) پیاده نشده؛ در مقیاس بزرگ لازم می‌شود.
- wildcard `*` فقط برای super-admin؛ هرگز به نقش‌های عادی داده نشود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (deny پیش‌فرض، Prepared Statement، چک Permission-granular، ۴۰۳ بدون جزئیات)
- [ ] هر تغییر نقش/Permission همراه invalidate کش انجام می‌شود

## 10. منابع و ارجاعات (References)
- NIST RBAC Model — مرجع مفهومی
- OWASP Authorization Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html
