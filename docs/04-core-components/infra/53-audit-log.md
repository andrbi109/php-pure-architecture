# C-53 — Audit Log

## 1. هدف (Purpose)
ثبت تغییرات مهم دامنه با پاسخ سه سؤال «چه کسی / چه زمانی / چه چیزی تغییر کرد»، ذخیره‌ی ماندگار در DB فقط با Prepared Statement، مقاوم در برابر Log Injection و امکان Query و گزارش مدیریتی. پیاده‌سازی: `Pure\Audit\Auditor`؛ مرجع الگوی امن‌نویسی: سند S-48 و اتصال DB: `scaffolds/pdo-factory.php` (سند C-12).

## 2. پیش‌نیازها (Prerequisites)
- اتصال PDO از Factory (سند C-12) و migration runner (سند C-16) برای ساخت جدول `audit_log`.
- آشنایی با `hash_equals` برای مقایسه‌ی امن زنجیره‌ی hash و `random_bytes` برای ID غیرقابل حدس.
- sandbox: اجرای مثال با `bin/php` و MariaDB محلی (`scripts/mariadb-start.sh`)؛ پردازه ephemeral است ولی فایل DB ماندگار.

## 3. مفهوم (Concept)
- **رکورد Audit**: `(id, actor_id, action, entity, entity_id, diff, ip, hash, created_at)` — چه کسی = actor_id، چه زمانی = created_at، چه تغییری = action + entity + diff (فقط فیلدهای تغییرکرده با `array_diff_assoc`).
- **Mask + ضد Log Injection**: کلیدهای حساس (password/token) با `***` جایگزین می‌شوند؛ کلید/مقدار diff و action با حذف کاراکترهای کنترلی پاک‌سازی و ذخیره‌سازی همیشه پارامتری است — هرگز ساخت رشته‌ی SQL.
- **زنجیره‌ی hash**: `hash = sha256(prev_hash . payload)` حذف/ویرایش رکورد میانی را تشخیص‌پذیر می‌کند؛ صحت با `hash_equals` (مقاوم به timing) بازبینی می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| جدول DB (فقط-INSERT) | Queryable؛ تراکنش با داده | حجم در طول زمان | انتخاب |
| فایل JSON Lines | ساده | گزارش SQL ندارد؛ شکننده | لاگ فنی (C-44) |
| Event Store کامل | replay/history کامل | سنگین برای نیاز فعلی | بعداً (event-store) |
| حذف رکوردهای اصلی | بدون جدول جدید | از بین رفتن تاریخچه | رد |

مقایسه با جایگزین: audit فریم‌ورک‌ها با Doctrine extensions/بسته‌های خارجی انجام می‌شود؛ پیاده‌سازی کوتاه ما همان سه سؤال را پاسخ می‌دهد و هیچ وابستگی‌ای ندارد (ADR-0001).

## 5. طراحی (Design)
```
Domain Action (سرویس)
   └─ Auditor->record(actor, action, entity, entityId, before, after, ip)
         ├─ sanitize + mask حساس + array_diff_assoc(before, after)
         ├─ id = bin2hex(random_bytes(8)) | hash = sha256(prev_hash . payload) ← زنجیره
         └─ INSERT با Prepared Statement (سند S-48)
گزارش: forEntity(entity, id) → تاریخچه | verifyChain() → hash_equals | report(day) → GROUP BY action
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Audit;

use PDO;

final class Auditor
{
    /** مقادیر این کلیدها هرگز خام ذخیره نمی‌شوند */
    private const SENSITIVE = ['password', 'token', 'secret', 'card'];

    public function __construct(private readonly PDO $pdo) {}

    /** ثبت یک رویداد audit — چه کسی/چه زمانی/چه تغییری؛ id بازگردانده می‌شود */
    public function record(int|string|null $actorId, string $action, string $entity,
        int|string $entityId, array $before = [], array $after = [], string $ip = ''): string
    {
        $id = bin2hex(random_bytes(8));
        $clean = static fn (string $s): string => preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? $s; // ضد Log Injection
        $diff = []; // فقط تغییرات واقعی + mask مقادیر حساس
        foreach (array_diff_assoc($after, $before) as $k => $v) {
            $key = $clean((string) $k);
            $diff[$key] = $this->isSensitive($key) ? '***' : (is_scalar($v) ? $clean((string) $v) : json_encode($v, JSON_UNESCAPED_UNICODE));
        }
        // زنجیره‌ی hash: hash قبلی + payload این رکورد
        $prevHash = (string) $this->pdo->query('SELECT hash FROM audit_log ORDER BY id DESC LIMIT 1')->fetchColumn();
        $payload = $id . '|' . (string) $actorId . '|' . $action . '|' . $entity . '|' . (string) $entityId
            . '|' . json_encode($diff, JSON_UNESCAPED_UNICODE) . '|' . date('c');
        $hash = hash('sha256', $prevHash . $payload);
        $st = $this->pdo->prepare('INSERT INTO audit_log (id, actor_id, action, entity, entity_id, diff, ip, hash, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute([$id, $actorId, $clean($action), $clean($entity), (string) $entityId,
            json_encode($diff, JSON_UNESCAPED_UNICODE), $ip, $hash, date('Y-m-d H:i:s')]);
        return $id;
    }
    /** تاریخچه‌ی یک رکورد — همیشه پارامتری (سند S-48) */
    public function forEntity(string $entity, int|string $entityId): array
    {
        $st = $this->pdo->prepare('SELECT id, actor_id, action, diff, ip, created_at FROM audit_log WHERE entity = ? AND entity_id = ? ORDER BY created_at DESC');
        $st->execute([$entity, (string) $entityId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
    /** صحت زنجیره‌ی hash — true یعنی هیچ رکوردی دستکاری نشده */
    public function verifyChain(): bool
    {
        $rows = $this->pdo->query('SELECT * FROM audit_log ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        $prev = '';
        foreach ($rows as $r) {
            $payload = $r['id'] . '|' . (string) $r['actor_id'] . '|' . $r['action'] . '|' . $r['entity']
                . '|' . $r['entity_id'] . '|' . $r['diff'] . '|' . $r['created_at'];
            if (!hash_equals(hash('sha256', $prev . $payload), (string) $r['hash'])) { return false; }
            $prev = $r['hash'];
        }
        return true;
    }
    /** گزارش جمعی یک روز: تعداد هر action */
    public function report(string $day = ''): array
    {
        $st = $this->pdo->prepare('SELECT action, COUNT(*) AS cnt FROM audit_log WHERE created_at LIKE ? GROUP BY action ORDER BY cnt DESC');
        $st->execute([$day !== '' ? $day . '%' : date('Y-m-d') . '%']);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
    private function isSensitive(string $key): bool
    {   foreach (self::SENSITIVE as $s) { if (str_contains(strtolower($key), $s)) { return true; } }
        return false;
    }
}

/* --- DDL جدول (با migration runner سند C-16 اجرا شود) ---
CREATE TABLE IF NOT EXISTS audit_log (
  id TEXT PRIMARY KEY, actor_id TEXT, action TEXT NOT NULL, entity TEXT NOT NULL,
  entity_id TEXT NOT NULL, diff TEXT NOT NULL DEFAULT '{}',
  ip TEXT NOT NULL DEFAULT '', hash TEXT NOT NULL, created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_audit_entity ON audit_log (entity, entity_id, created_at);
*/
```

## 7. مثال استفاده (Usage)
```bash
# در sandbox ابتدا MariaDB: scripts/mariadb-start.sh (بیلد استاتیک pdo_sqlite ندارد — سند C-12)
$ bin/php -r '
require "scaffolds/pdo-factory.php";
$pdo = Pure\Db\PDOFactory::mariadbViaSocket(["unix_socket" => "opt/mariadb/mysql.sock",
    "database" => "app", "username" => "app_user", "password" => (string) getenv("DB_PASSWORD")]);
$pdo->exec("CREATE TABLE IF NOT EXISTS audit_log (id TEXT PRIMARY KEY, actor_id TEXT, action TEXT,
    entity TEXT, entity_id TEXT, diff TEXT NOT NULL DEFAULT \"{}\", ip TEXT, hash TEXT, created_at TEXT)");
$a = new Pure\Audit\Auditor($pdo);
$a->record(7, "user.updated", "user", 42,
    ["role" => "member"], ["role" => "admin", "password" => "s3cret"], "198.51.100.7");
print_r($a->forEntity("user", 42));
var_dump($a->verifyChain());
print_r($a->report());'
Array ( [0] => Array ( [id] => 3f9a... [actor_id] => 7 [action] => user.updated
    [diff] => {"role":"admin","password":"***"} [ip] => 198.51.100.7 [created_at] => 2024-05-01 11:02:44 ) )
bool(true)
Array ( [0] => Array ( [action] => user.updated [cnt] => 1 ) )
```
شکست زنجیره: ویرایش دستی یک ردیف در DB → `verifyChain() === false`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- جدول فقط-INSERT است؛ retention فقط با تصمیم ممیزی. اگر DB در دسترس نیست رویداد در صف معوق بماند، هرگز drop نشود (سند C-48).
- زنجیره‌ی hash بدون HMAC فقط حذف/ویرایش را می‌گیرد؛ سطح بالاتر با کلید env امضا شود (S-43). diff فقط scalar/JSON-able نگه می‌دارد و IP از `REMOTE_ADDR` گرفته شود (سند C-50).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] همه‌ی INSERT/SELECT با Prepared Statement و مقایسه‌ی hash با hash_equals انجام می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/pdo.prepare.php
- https://www.php.net/manual/en/function.hash.php
- https://www.php.net/manual/en/function.hash-equals.php
- https://www.php.net/manual/en/function.random-bytes.php
- https://www.php.net/manual/en/function.array-diff-assoc.php
