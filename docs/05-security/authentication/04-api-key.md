# S-04 — API Key

## 1. هدف (Purpose)
مدیریت کلیدهای API برای مصرف ماشین‌به‌ماشین: تولید امن، ذخیره‌ی هش SHA-256، Scope، چرخش (Rotation) و Rate Limit بر کلید؛ ارائه‌ی کد کامل `ApiKeyManager`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و pdo_sqlite
- scaffolds/rate-limiter.php (`Pure\Security\FileRateLimiter`)، scaffolds/pdo-factory.php
- جدول `api_keys` (طرح در بخش طراحی)

## 3. مفهوم (Concept)
API Key رازی بلندمدت است و مالک آن سرویس است نه کاربر انسانی. قواعد:
- تولید با `random_bytes(32)` و پیشوند شناسایی‌پذیر `pk_` (پیشوند راز نیست؛ برای جستجو و نمایش ماسک‌شده است).
- ذخیره فقط `hash('sha256', key)`؛ SHA-256 کافی است چون ورودی ۲۵۶ بیت تصادفی است و سطح حمله‌ی دیکشنری ندارد (برخلاف رمز عبور که KDF کند می‌خواهد).
- **Rotation**: کلید تازه با همان Scope صادر می‌شود و کلید قدیمی یک پنجره‌ی هم‌پوشانی معتبر می‌ماند سپس ابطال — بدون قطع سرویس.
- **Rate Limit per key**: کلید مسروقه را از نظر توان محصور می‌کند و نشت را در لاگ قابل‌مشاهده می‌سازد.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| SHA-256 روی کلید تصادفی (انتخاب) | جستجوی O(1)، بدون تأخیر | در برابر کلید انسانیِ ضعیف مقاوم نیست |
| Argon2id روی کلید | مقاوم به دیکشنری | کند؛ به‌ازای هر درخواست API غیرمنطقی |
| متن ساده | سریع‌ترین | نشت DB = نشت همه‌ی کلیدها |
انتخاب SHA-256؛ عذر: کلید تصادفی ۲۵۶ بیتی نیازمند KDF کند نیست و Latency هر درخواست حفظ می‌شود؛ خط مشی طول حداقل ۳۲ کاراکتر جایگزین KDF است.

## 5. طراحی (Design)
```sql
CREATE TABLE api_keys (
  id INTEGER PRIMARY KEY,
  owner_id INTEGER NOT NULL,
  prefix TEXT NOT NULL,           -- ۱۱ کاراکتر اول کلید برای نمایش ماسک‌شده
  key_hash TEXT NOT NULL UNIQUE,  -- sha256 کامل
  scopes TEXT NOT NULL DEFAULT 'read',
  status TEXT NOT NULL DEFAULT 'active',   -- active|rotating|revoked
  created_at INTEGER NOT NULL,
  rotate_after INTEGER,           -- سقف اعتبار وضعیت rotating
  expires_at INTEGER
);
```
جریان: `create()` → نمایش یک‌بار | `authenticate(key, ip)` → هش و جستجو + rate limit | `rotate(id)` → status=rotating + کلید تازه | `revoke(id)`.

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
$key = md5($ownerId . time());   // قابل حدس: ورودی معلوم
$db->exec("INSERT INTO api_keys (key_plain) VALUES ('$key')"); // متن ساده + SQLi
// بدون Scope، بدون انقضا، بدون rate limit، بدون چرخش
```
دلیل: md5+timestamp فضای جستجوی کوچکی دارد و با چند حدس یافتنی است؛ کلید خام در DB یعنی یک نشت SQL همه‌ی کلاینت‌ها را می‌سوزاند؛ کلید بی‌محدودیت مسروقه تا همیشه معتبر می‌ماند.

✅ **کد امن — ApiKeyManager کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Security;
use PDO;
use Pure\Security\FileRateLimiter;
final class ApiKeyManager
{
    public function __construct(
        private PDO $db,
        private FileRateLimiter $limiter,
        private int $maxPerMinute = 120,
    ) {}
    public function create(int $ownerId, array $scopes, ?int $ttl = null): string
    {
        $key = 'pk_' . bin2hex(random_bytes(32));      // ۲۵۶ بیت تصادفی
        $this->db->prepare(
            'INSERT INTO api_keys (owner_id, prefix, key_hash, scopes, created_at, expires_at)
             VALUES (:o,:p,:h,:s,:c,:e)'
        )->execute(['o' => $ownerId, 'p' => substr($key, 0, 11),
            'h' => hash('sha256', $key), 's' => implode(',', $scopes),
            'c' => time(), 'e' => $ttl ? time() + $ttl : null]);
        return $key; // فقط همین‌جا و فقط یک‌بار
    }
    public function authenticate(string $key, string $ip): ?array
    {
        if (strlen($key) < 32 || !str_starts_with($key, 'pk_')) return null;
        // rate limit بر کلید (با هش، نه خود کلید — کلید در فایل limit نوشته نمی‌شود)
        if (!$this->limiter->allow('apikey:' . substr(sha1($key), 0, 16), $this->maxPerMinute, 60)) {
            return null;
        }
        $st = $this->db->prepare(
            "SELECT * FROM api_keys WHERE key_hash = :h
             AND status IN ('active','rotating')
             AND (expires_at IS NULL OR expires_at > :now) LIMIT 1"
        );
        $st->execute(['h' => hash('sha256', $key), 'now' => time()]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $row['scopes'] = explode(',', (string) $row['scopes']);
        return $row;
    }
    public function rotate(int $keyId, int $overlap = 86400 * 7): ?string
    {
        $st = $this->db->prepare(
            "SELECT owner_id, scopes FROM api_keys WHERE id = :id AND status = 'active'"
        );
        $st->execute(['id' => $keyId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $this->db->prepare(
            "UPDATE api_keys SET status='rotating', rotate_after=:t WHERE id=:id"
        )->execute(['t' => time() + $overlap, 'id' => $keyId]);
        return $this->create((int) $row['owner_id'],
                             explode(',', (string) $row['scopes']));
    }
    public function revokeExpiredRotations(): void   // job دوره‌ای
    {
        $this->db->prepare(
            "UPDATE api_keys SET status='revoked'
             WHERE status='rotating' AND rotate_after IS NOT NULL AND rotate_after < :now"
        )->execute(['now' => time()]);
    }
    public function revoke(int $keyId): void
    {
        $this->db->prepare("UPDATE api_keys SET status='revoked' WHERE id=:id")
                 ->execute(['id' => $keyId]);
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/api-key.php
$mgr = new App\Security\ApiKeyManager($pdo, new Pure\Security\FileRateLimiter('/tmp/rl'));
$key = $mgr->create(1, ['read', 'write']);
var_dump($mgr->authenticate($key, '127.0.0.1') !== null);              // bool(true)
var_dump($mgr->authenticate('pk_' . str_repeat('0', 64), '127.0.0.1') === null); // bool(true)
$new = $mgr->rotate(1);
var_dump($mgr->authenticate($key, '127.0.0.1') !== null);              // bool(true) هم‌پوشانی
```
خروجی انتظاری: `bool(true)`، `bool(false)`، `bool(true)` — کلید معتبر پذیرفته، جعلی رد، پس از چرخش کلید قدیمی در پنجره‌ی هم‌پوشانی هنوز کار می‌کند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- کلید فقط در هدر (`X-API-Key` یا Authorization) ارسال شود؛ هرگز در query string یا کوکی.
- Rotation قدیمی را بلافاصله ابطال نمی‌کند؛ `revokeExpiredRotations()` باید job دوره‌ای باشد.
- FileRateLimiter برای تک‌سرور است؛ در خوشه به store مشترک نیاز دارد (خارج از دامنه‌ی بدون وابستگی).
- تفاوت با S-02: API Key مالکِ سرویس است نه کاربر انسانی؛ برای Login کاربر استفاده نشود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes، hash sha256، rate limit per key، Scope، Prepared Statement)
- [ ] کلید کامل فقط یک‌بار در پاسخ create نمایش داده و پس از آن فقط prefix ماسک‌شده استفاده می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash.php
- OWASP API Security Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/API_Security_Cheat_Sheet.html
