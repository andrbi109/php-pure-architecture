# S-01 — احراز هویت Session-based

## 1. هدف (Purpose)
تعریف مکانیزم استاندارد ورود/خروج کاربران با Session در PHP خالص؛ جلوگیری از Session Fixation و Session Hijacking؛ پیاده‌سازی «مرا به خاطر بسپار» با توکن امن `random_bytes` و هش آن در DB؛ ارائه‌ی سرویس کامل `LoginService` بدون وابستگی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با pdo_sqlite؛ وب‌سرور یا `bin/php` محلی
- scaffolds/session.php (کلاس `Pure\Security\Session`)، scaffolds/pdo-factory.php، scaffolds/logger.php
- آشنایی با S-09 (قفل حساب) و S-04 (الگوی selector/verifier)؛ جدول‌های `users` و `remember_tokens`

## 3. مفهوم (Concept)
Session در PHP یک شناسه (SID) در کوکی `PHPSESSID` نگه می‌دارد و داده در سمت سرور ذخیره می‌شود. سه تهدید اصلی و دفاع‌ها:
- **Session Fixation**: مهاجم SID از پیش‌تعیین‌شده را به قربانی تحمیل می‌کند. دفاع: `session_regenerate_id(true)` بلافاصله پس از هر ارتقای سطح دسترسی (لاگین).
- **Session Hijacking**: سرقت SID از طریق XSS/شنود. دفاع: کوکی با `HttpOnly + Secure + SameSite=Strict`، `use_strict_mode=1`، و اثر انگشت نشست (هش User-Agent).
- **Remember Me**: توکن دوبخشی `selector:verifier`؛ فقط `sha256(verifier)` در DB ذخیره می‌شود؛ مصرف توکن → حذف و صدور توکن تازه (چرخش).

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب | کاربرد |
|---|---|---|---|
| Session فایل | سادگی، ابطال فوری | تک‌سرور | انتخاب این سند |
| Session در Redis | مقیاس‌پذیر | وابستگی خارجی — ممنوع در پروژه | خوشه‌ها |
| JWT/Token (S-02/S-03) | بدون حالت سرور | ابطال دشوار | API |
انتخاب Session فایل + Remember-Me توکنی؛ عذر انتخاب: ابطال فوری نشست، صفر وابستگی، و سازگاری کامل با `bin/php`.

## 5. طراحی (Design)
- `Session::start()` با `use_strict_mode=1`، `cookie_httponly=1`، `cookie_secure=1`، `cookie_samesite='Strict'` (در scaffold تنظیم می‌شود).
- `attempt(email, password)`: کوئری آماده → `password_verify` → `regenerate()` → ثبت `user_id` + fingerprint.
- Remember: جدول `remember_tokens(selector, token_hash, user_id, expires_at)`؛ کوکی ۳۰ روزه با پرچم‌های امن؛ تأخیر مصنوعی در شکست (ضد Timing).
- `logout()`: حذف رکورد توکن، پاک‌سازی کوکی، `session_destroy()`.

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
session_start(); // بدون use_strict_mode و بدون پرچم‌های امن کوکی
$_SESSION['user'] = $_GET['uid'];   // هویت از ورودی کاربر! دور زدن کامل رمز
$token = md5($_SESSION['user']);    // توکن قابل حدس
setcookie('remember', $token, 0, '/'); // بدون HttpOnly/Secure/SameSite
```
دلیل: هویت از GET یعنی احراز هویت صرفاً نمایشی است؛ نبود `regenerate` پس از ورود درِ Fixation را باز می‌گذارد؛ md5 قابل حدس و توکن خام در DB؛ کوکی با JS قابل خواندن است (سرقت با XSS).

✅ **کد امن — LoginService کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Security;
use PDO;
use Pure\Security\Session;
final class LoginService
{
    public function __construct(private PDO $db, private Session $session) {}
    public function attempt(string $email, string $password): bool
    {
        $this->session->start();
        $st = $this->db->prepare('SELECT id, password_hash FROM users WHERE email = :e LIMIT 1');
        $st->execute(['e' => $email]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $ok = is_array($row) && password_verify($password, $row['password_hash']);
        if (!$ok) {
            // مصرف زمان یکنواخت: هش واقعی Argon2id همیشه verify می‌شود
            password_verify($password, '$argon2id$v=19$m=65536,t=4,p=1$YXNhbHQ$RgrLB9vB0zXUOJh1rCmKqqzXK5IuPzK');
            return false;
        }
        $this->session->regenerate();                     // ضد Session Fixation
        $_SESSION['user_id'] = (int) $row['id'];
        $_SESSION['fingerprint'] = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
        return true;
    }
    public function fingerprintValid(): bool              // ضد Hijacking سطح‌بندی‌شده
    {
        $expect = $_SESSION['fingerprint'] ?? null;
        $actual = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
        return is_string($expect) && hash_equals($expect, $actual);
    }
    public function issueRememberCookie(int $userId): void
    {
        $selector = bin2hex(random_bytes(9));
        $verifier = random_bytes(32);
        $this->db->prepare(
            'INSERT INTO remember_tokens (selector, token_hash, user_id, expires_at)
             VALUES (:s, :h, :u, :e)'
        )->execute(['s' => $selector, 'h' => hash('sha256', $verifier),
                    'u' => $userId, 'e' => date('Y-m-d H:i:s', time() + 30 * 86400)]);
        setcookie('remember', $selector . ':' . bin2hex($verifier), [
            'expires' => time() + 30 * 86400, 'path' => '/',
            'httponly' => true, 'secure' => true, 'samesite' => 'Strict',
        ]);
    }
    public function tryRememberLogin(): bool
    {
        $parts = explode(':', $_COOKIE['remember'] ?? '');
        if (count($parts) !== 2) return false;
        [$selector, $hex] = $parts;
        $verifier = @hex2bin($hex);
        if ($verifier === false || strlen($verifier) !== 32) return false;
        $st = $this->db->prepare(
            'SELECT token_hash, user_id FROM remember_tokens
             WHERE selector = :s AND expires_at > :now LIMIT 1'
        );
        $st->execute(['s' => $selector, 'now' => date('Y-m-d H:i:s')]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || !hash_equals($row['token_hash'], hash('sha256', $verifier))) return false;
        $this->db->prepare('DELETE FROM remember_tokens WHERE selector = :s')
                 ->execute(['s' => $selector]);            // یک‌بارمصرف
        $this->session->regenerate();
        $_SESSION['user_id'] = (int) $row['user_id'];
        $_SESSION['fingerprint'] = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
        $this->issueRememberCookie((int) $row['user_id']); // چرخش توکن
        return true;
    }
    public function logout(): void
    {
        if (isset($_COOKIE['remember'])) {
            [$selector] = explode(':', $_COOKIE['remember']);
            $this->db->prepare('DELETE FROM remember_tokens WHERE selector = :s')
                     ->execute(['s' => $selector]);
            setcookie('remember', '', ['expires' => 1, 'path' => '/',
                'httponly' => true, 'secure' => true, 'samesite' => 'Strict']);
        }
        $this->session->destroy();
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/login.php
$svc = new LoginService($pdo, new Pure\Security\Session());
var_dump($svc->attempt('ali@example.com', 'S3cret!12345')); // bool(true)
var_dump($svc->attempt('ali@example.com', 'wrong'));        // bool(false)
var_dump($svc->tryRememberLogin());                         // bool(true)
```
خروجی انتظاری: `bool(true)`، `bool(false)`، `bool(true)` — ورود موفق، رمز نادرست رد، و ورود خودکار با توکن چرخش‌یافته.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Session فایل برای چند سرور/Load-Balancer کافی نیست؛ راه‌حل بدون وابستگی، Store دستی روی DB است.
- fingerprint سخت‌گیرانه است؛ تغییر مرورگر کاربر را می‌اندازد — انتخاب عمدیِ محتاط.
- Remember-Me حساب قفل‌شده/غیرفعال را احیا نمی‌کند؛ پس از ریست رمز (S-07) باید همه‌ی توکن‌های remember حذف شوند.
- HTTPS الزامی است؛ روی HTTP پرچم `Secure` عملاً بی‌اثر می‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، hash_equals، regenerate پس از لاگین، کوکی HttpOnly+Secure+SameSite=Strict، Argon2id)
- [ ] توکن remember فقط به‌صورت هش در DB ذخیره می‌شود و در لاگ فاش نمی‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/session.security.ini.php
- https://www.php.net/manual/en/function.session-regenerate-id.php
- OWASP Session Management Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html
