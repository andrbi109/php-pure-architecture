# S-02 — احراز هویت Token-based

## 1. هدف (Purpose)
احراز هویت توکن‌محور برای API: توکن تصادفی در DB، ذخیره‌ی هش توکن (نه متن ساده)، انقضا، Scope و ابطال (Revocation) فوری؛ ارائه‌ی کد کامل `TokenAuth` به‌همراه جدول Scope.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و pdo_sqlite
- scaffolds/pdo-factory.php، scaffolds/request.php، scaffolds/rate-limiter.php
- جدول `api_tokens` (طرح در بخش طراحی)

## 3. مفهوم (Concept)
برخلاف Session، توکن در هر درخواست از هدر `Authorization: Bearer …` ارسال می‌شود و سرور باید آن را اعتبارسنجی کند. طراحی توکن به‌صورت دوبخشی (الگوی GitHub):
- `selector` عمومی: جستجوی ایندکسی سریع در DB؛ خودش راز نیست.
- `verifier` تصادفی ۲۵۶ بیتی: فقط `hash('sha256', verifier)` در DB ذخیره می‌شود؛ نشت DB به معنی نشت توکن‌ها نیست.
- **Scope**: فهرست مجوزهای توکن (`repo:read`)؛ چک صریح پیش از هر عملیات حساس.
- **Revocation**: با `revoked_at`؛ حذف/علامت‌گذاری رکورد توکن را بلافاصله بی‌اعتبار می‌کند (مزیت کلیدی نسبت به JWT).

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| توکن تصادفی در DB (انتخاب) | ابطال فوری، Scope ساده، هش امن | یک SELECT در هر درخواست |
| JWT امضاشده (S-03) | بدون DB | ابطال دشوار؛ باید بلک‌لیست jti داشت |
| HMAC درخواستی | توکن در ترانزیت نیست | پیچیدگی امضا و پنجره‌ی زمانی |
انتخاب توکن DB؛ عذر: ابطال فوری و سادگی ممیزی؛ هزینه‌ی یک کوئری ایندکس‌شده بهای منطقی امنیت است.

## 5. طراحی (Design)
```sql
CREATE TABLE api_tokens (
  id INTEGER PRIMARY KEY,
  user_id INTEGER NOT NULL,
  selector TEXT UNIQUE NOT NULL,
  token_hash TEXT NOT NULL,         -- sha256(verifier)
  scopes TEXT NOT NULL DEFAULT '',  -- جمع با کاما
  created_at INTEGER NOT NULL,
  expires_at INTEGER NOT NULL,
  last_used_at INTEGER,
  revoked_at INTEGER
);
```
قالب توکن صادرشده: `ptr_<selector:32hex>_<verifier:64hex>`؛ احراز فقط از هدر؛ هیچ‌گاه از URL یا کوکی.

جدول Scopeها:
| Scope | معنی | مجاز |
|---|---|---|
| repo:read | خواندن | GET |
| repo:write | نوشتن | POST/PUT/DELETE |
| * | همه‌چیز | فقط توکن داخلی/ادمین |

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
$t = $_GET['token'];                                  // توکن در URL → لاگ، Referer، تاریخچه مرورگر
$row = $db->query("SELECT * FROM users WHERE api_token = '$t'")->fetch(); // SQLi + توکن خام
if ($row) { /* دسترسی کامل بدون scope و بدون انقضا */ }
```
دلیل: توکن در URL در لاگ سرور و Referer می‌ماند؛ رشته‌سازی SQL؛ ذخیره‌ی متن ساده یعنی نشت DB = نشت همه‌ی حساب‌ها؛ بدون انقضا و Scope توکن مسروقه قدرت ابدی دارد.

✅ **کد امن — TokenAuth کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Security;
use PDO;
final class TokenAuth
{
    private const PREFIX = 'ptr_';
    public function __construct(private PDO $db) {}
    public function issue(int $userId, array $scopes, int $ttl = 86400 * 30): string
    {
        $selector = bin2hex(random_bytes(16));
        $verifier = bin2hex(random_bytes(32));
        $this->db->prepare(
            'INSERT INTO api_tokens (user_id, selector, token_hash, scopes, created_at, expires_at)
             VALUES (:u,:s,:h,:sc,:c,:e)'
        )->execute(['u' => $userId, 's' => $selector,
            'h' => hash('sha256', $verifier), 'sc' => implode(',', $scopes),
            'c' => time(), 'e' => time() + $ttl]);
        return self::PREFIX . $selector . '_' . $verifier; // فقط این‌جا نمایش داده می‌شود
    }
    public function authenticate(string $header): ?array
    {
        if (!str_starts_with($header, 'Bearer ')) return null;
        $parts = explode('_', substr($header, 7));
        if (count($parts) !== 3 || $parts[0] !== self::PREFIX) return null;
        [, $selector, $verifier] = $parts;
        if (!ctype_alnum($selector) || !ctype_alnum($verifier)) return null;
        $st = $this->db->prepare(
            'SELECT * FROM api_tokens
             WHERE selector = :s AND revoked_at IS NULL AND expires_at > :now LIMIT 1'
        );
        $st->execute(['s' => $selector, 'now' => time()]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || !hash_equals($row['token_hash'], hash('sha256', $verifier))) {
            return null;
        }
        $this->db->prepare('UPDATE api_tokens SET last_used_at = :t WHERE id = :id')
                 ->execute(['t' => time(), 'id' => $row['id']]);
        $row['scopes'] = array_values(array_filter(explode(',', (string) $row['scopes'])));
        return $row;
    }
    public function revoke(int $tokenId): void
    {
        $this->db->prepare('UPDATE api_tokens SET revoked_at = :t WHERE id = :id')
                 ->execute(['t' => time(), 'id' => $tokenId]);
    }
    public function authorize(array $token, string $needed): bool
    {
        return in_array($needed, $token['scopes'], true) || in_array('*', $token['scopes'], true);
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/token-auth.php
$auth = new App\Security\TokenAuth($pdo);
$plain = $auth->issue(1, ['repo:read', 'repo:write']);
// در درخواست بعدی: $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $plain;
$tk = $auth->authenticate($_SERVER['HTTP_AUTHORIZATION'] ?? 'Bearer ' . $plain);
var_dump($tk !== null && $auth->authorize($tk, 'repo:read'));  // bool(true)
var_dump($tk !== null && $auth->authorize($tk, 'user:delete')); // bool(false)
$auth->revoke((int) $tk['id']);
var_dump($auth->authenticate('Bearer ' . $plain) === null);     // bool(true) ابطال فوری
```
خروجی انتظاری: `bool(true)`، `bool(false)`، `bool(true)` — Scope پذیرفته، Scope ناموجود رد، توکن باطل‌شده رد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- توکن هرگز در URL/کوکی/فیلد فرم قرار نگیرد؛ فقط هدر Authorization.
- هر درخواست یک SELECT دارد؛ کش ۳۰ ثانیه‌ای با کلید selector ممکن است ولی ابطال را تا TTL کش کند می‌کند — بهای امنیت را نپردازید.
- توکن در لاگ‌ها ماسک شود (فقط ۴ کاراکتر اول selector برای پشتیبانی).
- Scope فاقد سلسله‌مراتب است؛ برای مدل نقش کامل به S-11 مراجعه کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، random_bytes، hash_equals، sha256-verifier، انقضا و Revocation)
- [ ] توکن کامل فقط یک‌بار و فقط در پاسخ issue به کاربر نشان داده می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-equals.php
- OWASP Authentication Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
- OWASP API Security Top 10: https://owasp.org/API-Security/
