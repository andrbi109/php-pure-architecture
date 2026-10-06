# S-13 — ACL (Access Control List)

## 1. هدف (Purpose)
کنترل دسترسی per-resource: مالکیت پیش‌فرض + Grant مستقیم به User یا Group؛ سطح‌بندی ترتیبی و ارث‌بری از والد؛ ارائه‌ی کد کامل `AclService` + جدول سطح‌ها و مقایسه با RBAC.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و pdo_sqlite؛ scaffolds/pdo-factory.php، scaffolds/session.php، scaffolds/cache.php
- جداول `resources(id, type, parent_id, owner_id)`، `acl_entries`، `user_groups`

## 3. مفهوم (Concept)
ACL برای هر رکورد فهرست Grant نگه می‌دارد: چه گیرنده‌ای (user/group) چه سطحی روی چه رکوردی دارد؛ مالک همیشه `manage` دارد.
- **سطح‌های ترتیبی**: `view=1, edit=2, manage=3`؛ سطح بالاتر سطح پایین‌تر را می‌پوشاند.
- **سطح مؤثر** = `max(مالکیت، grant user، grant گروه‌های کاربر، بهترین grant در زنجیره‌ی والد)`؛ Grant گروهی برای اشتراک تیمی، فردی برای اشتراک دقیق؛ Grant دادن فقط توسط holder با `manage`.

## 4. تحلیل گزینه‌ها (Trade-offs)
| مدل | عمق | هزینه هر check |
|---|---|---|
| مالکیت ساده | فقط owner | یک SELECT |
| ACL این سند (انتخاب) | user/group + ارث‌بری | یک SELECT entries + کش گروه‌ها |
| RBAC (S-11) | نقش سراسری | per-resource پاسخ نمی‌دهد |

| پرسش | RBAC | ACL |
|---|---|---|
| «ادیتورها می‌توانند پست بسازند؟» | ✅ مناسب | ناکارا |
| «علی روی سند ۷ دیدن دارد؟» | ناکارا | ✅ مناسب |
انتخاب ACL به‌عنوان مکمل RBAC؛ عذر: نیاز per-resource است و در RBAC بیان‌پذیر نیست؛ RBAC سراسری پیش از ACL چک می‌شود.

## 5. طراحی (Design)
```sql
CREATE TABLE acl_entries(
  resource_type TEXT NOT NULL, resource_id INTEGER NOT NULL,
  grantee_type  TEXT NOT NULL, grantee_id  INTEGER NOT NULL, level TEXT NOT NULL,  -- user|group, view|edit|manage
  PRIMARY KEY(resource_type, resource_id, grantee_type, grantee_id)
);
```
API: `grant()` — `revoke()` — `effectiveLevel(): ?string` — `can(userId, type, resId, need): bool`. کش: entries رکورد با کلید `acl:type:id` و گروه‌ها با `acl:g{uid}`؛ هر تغییر grant کش رکورد را باطل می‌کند.

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
$doc = $db->query("SELECT * FROM docs WHERE id = {$_GET['id']}")->fetch(); // SQLi
if ($doc['owner_id'] == $_SESSION['uid'] || str_contains($doc['shared_with'], $_SESSION['uid'])) echo $doc['content']; // CSV در ستون!
// grant با: INSERT ... VALUES ('{$_GET['rid']}', '{$_GET['uid']}', 'edit')  ← SQLi و خود-ترفیع
```
دلیل: لیست CSV با `str_contains` خطای شبه‌جعبده دارد (uid=12 با «112» match می‌شود)؛ رشته‌سازی SQL؛ گیرنده‌ی grant از ورودی یعنی هر کس به خودش دسترسی می‌دهد؛ سطح‌بندی وجود ندارد.

✅ **کد امن — AclService کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Authz;
use PDO;
use Pure\Core\Cache;
final class AclService
{
    private const LEVELS = ['view' => 1, 'edit' => 2, 'manage' => 3]; private const MAX_DEPTH = 8;
    public function __construct(private PDO $db, private Cache $cache) {}
    public function grant(int $grantorId, string $type, int $resId, string $gType, int $gId, string $level): void
    {
        if (!isset(self::LEVELS[$level]) || ($gType !== 'user' && $gType !== 'group'))
            throw new \InvalidArgumentException('bad level or grantee');
        if (!$this->can($grantorId, $type, $resId, 'manage')) { http_response_code(403); exit("Forbidden\n"); } // فقط manage-holder
        $this->db->prepare(
            'INSERT INTO acl_entries (resource_type, resource_id, grantee_type, grantee_id, level)
             VALUES (:t,:r,:gt,:gi,:l)
             ON CONFLICT(resource_type, resource_id, grantee_type, grantee_id) DO UPDATE SET level = :l2'
        )->execute(['t' => $type, 'r' => $resId, 'gt' => $gType, 'gi' => $gId, 'l' => $level, 'l2' => $level]);
        $this->cache->delete("acl:$type:$resId");   // ابطال کش رکورد
    }
    public function revoke(int $grantorId, string $type, int $resId, string $gType, int $gId): void
    {
        if (!$this->can($grantorId, $type, $resId, 'manage')) { http_response_code(403); exit("Forbidden\n"); }
        $this->db->prepare(
            'DELETE FROM acl_entries
             WHERE resource_type=:t AND resource_id=:r AND grantee_type=:gt AND grantee_id=:gi'
        )->execute(['t' => $type, 'r' => $resId, 'gt' => $gType, 'gi' => $gId]);
        $this->cache->delete("acl:$type:$resId");
    }
    public function can(int $userId, string $type, int $resId, string $need): bool
    {
        $have = self::LEVELS[$this->effectiveLevel($userId, $type, $resId) ?? ''] ?? 0;
        return $have >= (self::LEVELS[$need] ?? 99);
    }
    public function effectiveLevel(int $userId, string $type, int $resId): ?string // null = deny پیش‌فرض
    {
        for ($cur = $resId, $best = 0, $depth = 0; $cur !== null && $depth < self::MAX_DEPTH; $depth++) {
            if (($res = $this->fetchResource($type, $cur)) === null) break;
            if ((int) $res['owner_id'] === $userId) return 'manage';   // مالک = همه‌چیز
            $best = max($best, $this->entryLevel($userId, $type, $cur));
            $cur = $res['parent_id'] !== null ? (int) $res['parent_id'] : null;
        }
        foreach (self::LEVELS as $name => $n) if ($n === $best) return $name;
        return null;
    }
    private function entryLevel(int $userId, string $type, int $resId): int
    {
        $cached = $this->cache->get("acl:$type:$resId"); $entries = is_array($cached) ? $cached : null;
        if ($entries === null) {
            $st = $this->db->prepare('SELECT grantee_type, grantee_id, level FROM acl_entries WHERE resource_type = :t AND resource_id = :r');
            $st->execute(['t' => $type, 'r' => $resId]); $entries = $st->fetchAll(PDO::FETCH_ASSOC);
            $this->cache->set("acl:$type:$resId", $entries, 300);
        }
        $groups = $this->groupsOf($userId); $best = 0;
        foreach ($entries as $e) {
            $hit = $e['grantee_type'] === 'user' ? (int) $e['grantee_id'] === $userId
                 : in_array((int) $e['grantee_id'], $groups, true);
            if ($hit) $best = max($best, self::LEVELS[$e['level']] ?? 0);
        }
        return $best;
    }
    private function fetchResource(string $type, int $id): ?array
    {
        $st = $this->db->prepare('SELECT id, owner_id, parent_id FROM resources WHERE type = :t AND id = :i'); $st->execute(['t' => $type, 'i' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    private function groupsOf(int $userId): array
    {
        $key = "acl:g$userId"; $c = $this->cache->get($key); if (is_array($c)) return $c;
        $st = $this->db->prepare('SELECT group_id FROM user_groups WHERE user_id = :u'); $st->execute(['u' => $userId]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $this->cache->set($key, $ids, 60); return $ids;
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/acl.php
$acl = new App\Authz\AclService($pdo, $cache); $acl->grant(1, 'doc', 7, 'user', 42, 'view'); // کاربر 1 مالک/manage رکورد 7
var_dump($acl->can(42, 'doc', 7, 'view'));      // bool(true)
var_dump($acl->can(42, 'doc', 7, 'edit'));      // bool(false) — سطح کافی نیست
$acl->grant(1, 'doc', 7, 'user', 42, 'edit'); var_dump($acl->can(42, 'doc', 7, 'edit')); // bool(true) — ارتقای grant
var_dump($acl->can(99, 'doc', 7, 'view'));      // bool(false) — deny پیش‌فرض
```
خروجی انتظاری: `bool(true)`، `bool(false)`، `bool(true)`، `bool(false)` — grant view پذیرفته، edit رد، ارتقا پذیرفته، غریبه رد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- هر check حداقل یک کوئری entries + گروه‌ها (با کش کمتر)؛ در API پرترافیک RBAC را پیش از ACL چک کنید؛ گروه‌ها flat و سلسله‌مراتب گروه خارج از دامنه است؛ cycle در `parent_id` باید در لایه‌ی resources جلوگیری شود و `MAX_DEPTH` محافظ دوم است.
- حذف کاربر باید `acl_entries` او را پاک کند (job پاک‌سازی) وگرنه orphan grant باقی می‌ماند؛ TTL کش ۳۰۰s یعنی revoke تا ابطال صریح با تأخیر اعمال می‌شود — `grant/revoke` همیشه کش را باطل می‌کنند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (deny پیش‌فرض، Prepared Statement، چک manage برای grant/revoke، کش با ابطال، سطح‌بندی ترتیبی)
- [ ] حذف کاربر/رکورد با پاک‌سازی grants مرتبط همراه است

## 10. منابع و ارجاعات (References)
- OWASP Authorization Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html
- NIST SP 800-162 — مقایسه‌ی ACL/RBAC/ABAC (مرجع مفهومی)
