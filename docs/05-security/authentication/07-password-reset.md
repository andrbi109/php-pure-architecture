# S-07 — Password Reset Flow

## 1. هدف (Purpose)
جریان کامل بازنشانی رمز عبور: توکن امن `random_bytes`، هش توکن در DB، انقضا، یک‌بارمصرف و پاسخ یکسان برای جلوگیری از User Enumeration؛ ارائه‌ی کد کامل `PasswordResetService`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و pdo_sqlite
- scaffolds/rate-limiter.php، scaffolds/logger.php، scaffolds/config.php
- جدول `password_resets(user_id, token_hash, expires_at, used_at)` و ستون `password_hash` در users
- ارسال ایمیل واقعی خارج از دامنه است؛ در sandbox فقط Logger

## 3. مفهوم (Concept)
چون رمز فعلی گم شده، هویت فقط با «چیزی که کاربر دارد» (ایمیل) اثبات می‌شود؛ پس خودِ جریان باید مقاوم باشد به:
- **User Enumeration**: پاسخ برای ایمیل موجود/ناموجود باید هم‌شکل و هم‌زمانی باشد؛ `usleep(random_int(...))` زمان را یکنواخت می‌کند.
- **Token Theft/Brute Force**: توکن ۳۲ بایتی `random_bytes`، فقط `sha256` توکن در DB، عمر ≤ ۶۰ دقیقه، و Rate Limit per-IP.
- **یک‌بارمصرف**: مصرف توکن در تراکنش، باطل‌کردن **همه‌ی** توکن‌های باز همان کاربر (حداکثر یک لینک زنده).
پس از ریست موفق: ابطال همه‌ی نشست‌ها/توکن‌های فعال (پیوند S-01/S-02) و ارسال اعلان.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| توکن تصادفی در DB (انتخاب) | ابطال، یک‌بارمصرف، TTL ساده | یک رکورد DB |
| توکن امضاشده HMAC/JWT | بدون DB | ابطال و یک‌بارمصرف واقعی ناممکن |
| سؤال امنیتی | بدون ایمیل | به‌شدت قابل حدس — منسوخ |
انتخاب توکن DB؛ عذر: یک‌بارمصرف و ابطال فوری الزامات امنیتی این جریان‌اند که توکن stateless فاقد آن‌هاست.

## 5. طراحی (Design)
- `request(email, ip)`: همیشه رفتار ظاهری یکسان؛ در صورت وجود کاربر: حذف توکن‌های قبلی، صدور توکن ۶۴ hex، ذخیره‌ی sha256، ارسال لینک (در sandbox: لاگ).
- `reset(token, newPassword, ip)`: حداقل طول ۱۲؛ جستجو با هش؛ بررسی `expires_at > now` و `used_at IS NULL`؛ تراکنش: به‌روزرسانی رمز با `PASSWORD_ARGON2ID` + مصرف همه‌ی توکن‌های کاربر.
- لینک با host ثابت از Config ساخته می‌شود (ضد Host-Header Injection).

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
if ($user) { echo "لینک ارسال شد"; } else { echo "کاربر یافت نشد"; } // Enumeration!
$token = md5($email . time());   // قابل حدس
$db->exec("INSERT INTO resets VALUES ('$email', '$token')"); // متن ساده + SQLi + بی‌انقضا
if ($row['token'] == $token) { /* ریست */ }   // بدون یک‌بارمصرف؛ == زمان‌متغیر
```
دلیل: تفاوت پیام‌ها فهرست کاربران را لو می‌دهد؛ md5(email+time) فضای کوچکی دارد و با دانستن ایمیل و زمان تقریبی حدس‌زدنی است؛ توکن همیشه معتبر و چندبارمصرف است.

✅ **کد امن — PasswordResetService کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Security;
use PDO;
use Pure\Logging\Logger;
use Pure\Security\FileRateLimiter;
final class PasswordResetService
{
    private const TTL = 3600;
    public function __construct(
        private PDO $db,
        private Logger $log,
        private FileRateLimiter $limiter,
    ) {}
    /** پاسخ HTTP همیشه یکسان است؛ مقدار بازگشتی فقط برای لاگ داخلی. */
    public function request(string $email, string $ip): bool
    {
        if (!$this->limiter->allow('pwreset:' . $ip, 5, 900)) return true; // رفتار ظاهری ثابت
        $st = $this->db->prepare('SELECT id FROM users WHERE email = :e LIMIT 1');
        $st->execute(['e' => $email]);
        $userId = $st->fetchColumn();
        if ($userId === false) {
            usleep(random_int(30000, 80000));   // شبیه‌سازی زمان کوئری+هش
            $this->log->info('pwreset.miss', ['ip' => $ip]);
            return false;
        }
        $verifier = bin2hex(random_bytes(32));  // ۲۵۶ بیت
        $this->db->prepare('DELETE FROM password_resets WHERE user_id = :u')
                 ->execute(['u' => $userId]);   // فقط یک لینک زنده
        $this->db->prepare(
            'INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (:u,:h,:e)'
        )->execute(['u' => $userId, 'h' => hash('sha256', $verifier),
                    'e' => time() + self::TTL]);
        $this->sendEmail($email, $verifier);
        return true;
    }
    public function reset(string $token, string $newPassword, string $ip): bool
    {
        if (strlen($newPassword) < 12) return false;
        if (!$this->limiter->allow('pwset:' . $ip, 10, 900)) return false;
        $st = $this->db->prepare(
            'SELECT id, user_id FROM password_resets
             WHERE token_hash = :h AND expires_at > :now AND used_at IS NULL LIMIT 1'
        );
        $st->execute(['h' => hash('sha256', $token), 'now' => time()]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return false;
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE users SET password_hash = :p WHERE id = :u')
                     ->execute(['p' => password_hash($newPassword, PASSWORD_ARGON2ID),
                                'u' => $row['user_id']]);
            $this->db->prepare(                       // مصرف همه‌ی توکن‌های کاربر
                'UPDATE password_resets SET used_at = :t WHERE user_id = :u'
            )->execute(['t' => time(), 'u' => $row['user_id']]);
            $this->db->commit();
        } catch (\Throwable) {
            $this->db->rollBack();
            return false;
        }
        // TODO عملیاتی: ابطال نشست‌ها/توکن‌های کاربر (S-01/S-02) + ایمیل اعلان
        $this->log->info('pwreset.done', ['user' => (int) $row['user_id']]);
        return true;
    }
    private function sendEmail(string $to, string $token): void
    {
        // host از Config ثابت؛ هرگز از HTTP_HOST که تحت کنترل هدر است
        $link = 'https://app.example.com/reset?token=' . urlencode($token);
        $this->log->info('pwreset.mail', ['to' => $to, 'link' => $link]);
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/pw-reset.php
$svc = new App\Security\PasswordResetService($pdo, $logger, new Pure\Security\FileRateLimiter('/tmp/rl'));
var_dump($svc->request('nobody@example.com', '127.0.0.1')); // bool(false) اما پاسخ HTTP همان 200
$tok = '…'; // از لاگ pwreset.mail خوانده می‌شود
var_dump($svc->reset($tok, 'NewStrongPass!23x', '127.0.0.1')); // bool(true)
var_dump($svc->reset($tok, 'Again!2345678xx', '127.0.0.1'));   // bool(false) یک‌بارمصرف
```
خروجی انتظاری: `bool(false)`، `bool(true)`، `bool(false)` — در هر دو حالتِ کاربر موجود/ناموجود، پاسخ HTTP برای کلاینت یکسان است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Enumeration با اندازه‌گیری دقیق زمان پاسخ به‌طور کامل ناممکن نیست؛ usleep ریسک را می‌کاهد نه حذف.
- توکن در URL ایمیل می‌آید؛ لینک فقط HTTPS؛ Logger سطح debug برای لینک‌ها خاموش نگه داشته شود.
- ارسال ایمیل واقعی (SMTP) خارج از دامنه‌ی این سند است.
- پس از ریست، حتماً حذف `remember_tokens` و ابطال توکن‌های API کاربر به‌عنوان قدم عملیاتی الزامی است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes، هش توکن، یک‌بارمصرف، انقضا، پاسخ یکسان، Argon2id، Prepared Statement)
- [ ] پس از ریست همه‌ی نشست‌ها و توکن‌های فعال کاربر باطل می‌شوند

## 10. منابع و ارجاعات (References)
- OWASP Forgot Password Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html
- https://www.php.net/manual/en/function.password-hash.php
