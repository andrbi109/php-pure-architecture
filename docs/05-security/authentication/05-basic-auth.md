# S-05 — Basic Auth

## 1. هدف (Purpose)
پیاده‌سازی صحیح HTTP Basic Auth با `header()` برای کاربردهای محدود (endpoint مدیریتی داخلی، webhook ساده)؛ مستندسازی صریح محدودیت‌های جدی؛ الزام HTTPS؛ ارائه‌ی کد کامل `BasicAuthGuard` + جدول تصمیم.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+؛ وب‌سرور یا `bin/php -S` پشت HTTPS
- scaffolds/config.php (خواندن credential از ENV)، scaffolds/rate-limiter.php، scaffolds/logger.php
- رمز با `password_hash(..., PASSWORD_ARGON2ID)` از پیش تولید و در ENV ذخیره شده باشد

## 3. مفهوم (Concept)
Basic Auth کلاینت را ملزم می‌کند در **هر** درخواست هدر `Authorization: Basic base64(user:pass)` بفرستد؛ PHP آن را در `$_SERVER['PHP_AUTH_USER'] / PHP_AUTH_PW` می‌بیند. پاسخ ۴۰۱ با هدر `WWW-Authenticate: Basic realm="…"` پنجره‌ی ورود می‌گشاید.
مشکلات ساختاری: رمز خام در هر درخواست در ترانزیت است، Logout ندارد، قفل حساب داخلی ندارد، و لاگ‌گذاری اشتباه هدر یعنی افشای credential. پس فقط روی TLS و فقط برای ماشین‌محورها معنا دارد.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | Basic Auth | Session (S-01) | Token (S-02) |
|---|---|---|---|
| پیاده‌سازی | حداقلی | متوسط | متوسط |
| ارسال در ترانزیت | رمز، هر درخواست | SID، هر درخواست | توکن (نه رمز) |
| ابطال فوری | تقریباً ناممکن | بله | بله |
| Logout | ندارد | دارد | دارد |
| MFA | ندارد | قابل افزودن (S-06) | قابل افزودن |
جدول تصمیم: ابزار داخلی/پروتوتایپ → Basic قابل قبول؛ کاربر انسانی → Session؛ API بیرونی → Token.

## 5. طراحی (Design)
- Credential فقط از ENV: `BASIC_AUTH_USER` (هش sha256 نام کاربری) و `BASIC_AUTH_HASH` (Argon2id رمز).
- مقایسه‌ی نام کاربری با `hash_equals` روی هش (ضد Timing)؛ رمز با `password_verify`.
- Rate limit per-IP پیش از verify (ضد Brute Force بدون قفل حساب).
- چک HTTPS پیش از هر چیز؛ عدم رعایت → رد.
- پس از ۴۰۱ حتماً `exit` تا اجرای ادامه‌ی اسکریپت متوقف شود.

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
if ($_SERVER['PHP_AUTH_USER'] !== 'admin' || $_SERVER['PHP_AUTH_PW'] !== 's3cret') {
    header('WWW-Authenticate: Basic realm="Sec"');
    http_response_code(401);           // بدون exit! کد زیر همچنان اجرا می‌شود
}
// credential سخت‌کد شده در مخزن؛ مقایسه‌ی !== ضعف زمانی؛ بدون rate limit؛ روی http://
```
دلیل: credential در commit لو می‌رود؛ `!==` با توقف زودهنگام قابل اندازه‌گیری است؛ نبود `exit` یعنی ۴۰۱ صرفاً نمایشی است و داده‌ی محافظت‌شده چاپ می‌شود؛ بدون HTTPS رمز هر درخواست شنود می‌شود.

✅ **کد امن — BasicAuthGuard کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Http;

use Pure\Security\FileRateLimiter;

final class BasicAuthGuard
{
    public function __construct(
        private string $userHash,   // hash('sha256', username) از ENV
        private string $passHash,   // password_hash(..., PASSWORD_ARGON2ID) از ENV
        private FileRateLimiter $limiter,
    ) {}

    public function requireAuth(string $realm = 'Admin'): void
    {
        if (($_SERVER['HTTPS'] ?? '') === ''
            && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') {
            http_response_code(426);                       // Upgrade Required
            exit("HTTPS required\n");                      // Basic روی HTTP ممنوع
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        if (!$this->limiter->allow('basic:' . $ip, 10, 300)) {
            http_response_code(429);
            exit("Too many attempts\n");
        }
        $u = $_SERVER['PHP_AUTH_USER'] ?? null;
        $p = $_SERVER['PHP_AUTH_PW'] ?? null;
        if ($u === null || $p === null || !$this->check($u, $p)) {
            header('WWW-Authenticate: Basic realm="' . $realm . '", charset="UTF-8"');
            http_response_code(401);
            exit("Unauthorized\n");                        // حیاتی: توقف کامل
        }
    }

    private function check(string $user, string $pass): bool
    {
        $userOk = hash_equals($this->userHash, hash('sha256', $user)); // زمان‌ثابت
        if (!$userOk) {
            password_verify($pass, $this->passHash);       // مصرف زمان یکنواخت
            return false;
        }
        return password_verify($pass, $this->passHash);
    }
}
```
نکته: در CGI/Apچه برخی میزبان‌ها هدر Authorization حذف می‌شود؛ بازگردانی با `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` — تنظیم سرور است نه کد.

## 7. مثال استفاده (Usage)
```php
// bin/php examples/basic-auth.php  (BASIC_AUTH_USER/BASIC_AUTH_HASH از env)
$guard = new App\Http\BasicAuthGuard(
    hash('sha256', 'admin'),
    '$argon2id$v=19$m=65536,t=4,p=1$…',   // Config::env('BASIC_AUTH_HASH')
    new Pure\Security\FileRateLimiter('/tmp/rl'),
);
$guard->requireAuth();
echo "SECRET_PAGE\n";
```
خروجی انتظاری: بدون credential → `Unauthorized` (HTTP 401)؛ با credential درست → `SECRET_PAGE`؛ تلاش یازدهم در ۵ دقیقه → HTTP 429؛ روی http:// → HTTP 426.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Logout و قفل حساب ندارد؛ چرخش رمز باید فرآیند عملیاتی جدا داشته باشد.
- بسیاری از کلاینت‌ها credential را تا پایان فرآیند cache می‌کنند؛ ابطال آنی ممکن نیست.
- برای کاربر نهایی هرگز استفاده نشود — جایگزین: S-01؛ نیاز به MFA → S-06 روی Session.
- در خوشه‌ها rate limit فایلی کافی نیست؛ محدودیت را به لایه‌ی WAF/پروکسی منتقل کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (ENV، hash_equals، rate limit، exit پس از 401، الزام HTTPS)
- [ ] هدر Authorization در هیچ لاگی نوشته نمی‌شود (logger ماسک دارد)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/features.http-auth.php
- RFC 7617 — The 'Basic' HTTP Authentication Scheme
- OWASP Authentication Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
