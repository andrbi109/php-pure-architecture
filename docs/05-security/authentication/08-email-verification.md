# S-08 — Email Verification Flow

## 1. هدف (Purpose)
تأیید ایمیل با توکن امضاشده‌ی HMAC بدون رکورد DB؛ انقضای توکن؛ ارسال دوباره (Resend) با Rate Limit؛ ابطال گروهی با نسخه (`ver`)؛ ارائه‌ی کد کامل `EmailVerificationService`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+
- scaffolds/config.php (secret HMAC از ENV)، scaffolds/logger.php، scaffolds/rate-limiter.php
- جدول users با ستون‌های `verified_at` و `email_ver`

## 3. مفهوم (Concept)
برخلاف S-07، توکن تأیید ایمیل stateless است: `payload = base64url(json{uid, email, exp, ver})` و امضا = `HMAC-SHA256(APP_SECRET, payload)`؛ اعتبارسنجی فقط با secret سرور و بدون کوئری توکن.
- مزیت: بدون جدول توکن؛ عیب: ابطال منفرد ممکن نیست — جبران با `exp` کوتاه (۲۴ ساعت) و `ver` برای ابطال گروهی (بعد از هر تغییر ایمیل، `email_ver++` می‌شود و توکن‌های قبلی می‌میرند).
- امضا با `hash_hmac` و مقایسه‌ی حتمی با `hash_equals` (ضد Timing).
- **Confused Deputy**: `email` داخل payload با رکورد واقعی کاربر مقایسه می‌شود تا توکن کاربر A برای تأیید ایمیل B استفاده نشود.
- Resend: rate limit per-user (یک در ۵ دقیقه) و per-IP (۱۰ در ساعت) — ضد بمباران ایمیل.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| توکن امضاشده HMAC (انتخاب) | بدون DB، سادگی، سریع | ابطال منفرد ندارد؛ چرخش secret = ابطال سراسری |
| توکن تصادفی DB (مثل S-07) | ابطال کامل و یک‌بارمصرف دقیق | رکورد + کوئری برای عملیتی سبک |
| JWT کامل | استاندارد و توسعه‌پذیر | وزن بیشتر برای یک کار ساده |
انتخاب HMAC-signed؛ عذر: عملیات یک‌مرحله‌ای با exp کوتاه و ver کافی است و پیچیدگی S-07 این‌جا نیاز ندارد.

## 5. طراحی (Design)
قالب توکن: `payload.signature` (هر دو base64url بدون padding).
- `issue(userId, email)` → توکن + لینک `/verify?token=…` با host ثابت از Config.
- `verify(token)` → چک امضا → چک exp → بارگذاری کاربر → چک برابری email → چک ver → UPDATE `verified_at` (idempotent).
- `resend(userId, ip)` → دو rate limit → صدور و ارسال دوباره؛ `bumpVer(userId)` → پس از تغییر ایمیل، ابطال همه‌ی توکن‌های قبلی.

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
$token = base64_encode($userId);   // بدون امضا — هر کسی uid را عوض می‌کند!
$uid = json_decode(base64_decode($_GET['t']), true)['uid'];
$db->exec("UPDATE users SET verified=1 WHERE id=$uid"); // SQLi + جعل کامل
```
دلیل: توکن قابل جعل یعنی هر کس هر حسابی را تأیید می‌کند؛ identity از ورودی کاربر؛ بی‌انقضا؛ Resend نامحدود ابزار spam است.

✅ **کد امن — EmailVerificationService کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Security;
use PDO;
use Pure\Core\Config;
use Pure\Logging\Logger;
use Pure\Security\FileRateLimiter;
final class EmailVerificationService
{
    private const TTL = 86400;
    public function __construct(
        private PDO $db, private Config $config, private Logger $log, private FileRateLimiter $limiter,
    ) {}
    private function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }
    private function b64d(string $s): string
    {
        $s = strtr($s, '-_', '+/');
        return base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4), true) ?: '';
    }
    private function sign(string $data): string
    {
        return $this->b64(hash_hmac('sha256', $data, $this->config->env('APP_SECRET'), true));
    }
    public function issue(int $userId, string $email): string
    {
        $payload = json_encode([
            'uid' => $userId, 'email' => $email,
            'exp' => time() + self::TTL,
            'ver' => $this->fetchUser($userId)['email_ver'] ?? 0,
        ], JSON_THROW_ON_ERROR);
        $body = $this->b64($payload);
        return $body . '.' . $this->sign($body);
    }
    public function verify(string $token): bool
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') return false;
        [$body, $sig] = $parts;
        if (!hash_equals($this->sign($body), $sig)) return false;   // ضد جعل/تامپرینگ
        $data = json_decode($this->b64d($body), true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($data)
            || !isset($data['uid'], $data['email'], $data['exp'], $data['ver'])) return false;
        if (time() >= $data['exp']) return false;                   // انقضا
        $row = $this->fetchUser((int) $data['uid']);
        if (!$row) return false;
        if (!hash_equals((string) $row['email'], (string) $data['email'])) return false;
        if ((int) $row['email_ver'] !== (int) $data['ver']) return false; // ابطال گروهی
        if ($row['verified_at'] !== null) return true;              // idempotent
        $this->db->prepare('UPDATE users SET verified_at = :t WHERE id = :u')
                 ->execute(['t' => time(), 'u' => (int) $data['uid']]);
        $this->log->info('email.verified', ['uid' => (int) $data['uid']]);
        return true;
    }
    public function resend(int $userId, string $ip): bool
    {
        if (!$this->limiter->allow("ev:u$userId", 1, 300)) return false;
        if (!$this->limiter->allow("ev:ip$ip", 10, 3600)) return false;
        $row = $this->fetchUser($userId);
        if (!$row || $row['verified_at'] !== null) return false;
        $this->issue($userId, (string) $row['email']); // ارسال واقعی خارج از دامنه
        $this->log->info('email.resend', ['uid' => $userId]);
        return true;
    }
    public function bumpVer(int $userId): void   // پس از تغییر ایمیل
    {
        $this->db->prepare('UPDATE users SET email_ver = email_ver + 1 WHERE id = :u')
                 ->execute(['u' => $userId]);
    }
    private function fetchUser(int $id): ?array
    {
        $st = $this->db->prepare('SELECT id, email, verified_at, email_ver FROM users WHERE id = :i');
        $st->execute(['i' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/email-verify.php
$svc = new App\Security\EmailVerificationService($pdo, $config, $logger, new Pure\Security\FileRateLimiter('/tmp/rl'));
$tok = $svc->issue(1, 'ali@example.com');
var_dump($svc->verify($tok));                 // bool(true)
var_dump($svc->verify($tok . 'tampered'));    // bool(false) امضا رد
$svc->bumpVer(1);                             // تغییر ایمیل شبیه‌سازی می‌شود
var_dump($svc->verify($tok) === false);       // bool(true) توکن قدیمی با ver رد
```
خروجی انتظاری: `bool(true)`، `bool(false)`، `bool(true)` — تأیید موفق، دستکاری رد، توکن قدیمی بعد از تغییر ایمیل رد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- ابطال توکن منفرد وجود ندارد؛ لو رفتن APP_SECRET همه‌ی توکن‌ها را جعلی می‌کند — چرخش secret = ابطال سراسری.
- ارسال ایمیل واقعی (SMTP) خارج از دامنه؛ فقط Logger. `email_ver` باید در هر تغییر ایمیل bump شود وگرنه توکن قدیمیِ ایمیل قبلی تأیید می‌دهد.
- لینک تأیید نباید خودکار نشست بسازد (Login-on-verify فقط با re-auth) تا توکن اشتراکی به نشست تبدیل نشود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (HMAC + hash_equals، انقضا، ver، rate limit، host ثابت)
- [ ] secret از ENV خوانده می‌شود و توکن فقط payload عمومی (بدون داده‌ی محرمانه) دارد

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-hmac.php
- OWASP Authentication Cheat Sheet (Email Enumeration): https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
