# S-09 — Account Lockout

## 1. هدف (Purpose)
محافظت از ورود در برابر Brute Force و Credential Stuffing: شمارش تلاش‌های ناموفق، قفل موقت با Backoff تصویری سقف‌دار، و پیام‌های غیرافشاگر. ارجاع: `scaffolds/rate-limiter.php` (`Pure\Security\RateLimiter` + `FileRateLimiter`). کد کامل `LoginThrottle`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+
- scaffolds/rate-limiter.php، scaffolds/pdo-factory.php، scaffolds/logger.php
- ستون‌های `failed_attempts`, `locked_until` در جدول users

## 3. مفهوم (Concept)
دو لایه‌ی دفاع مکمل:
- **Rate Limiter عمومی per-IP**: جلوی سرعت بالای درخواست‌ها؛ سریع و بدون DB؛ در scaffolds/rate-limiter.php پیاده شده است.
- **Lockout per-account**: چون مهاجم از هزاران IP می‌آید (Stuffing)، شمارش روی خودِ حساب الزامی است.
قفل موقت با رشد تصویری: `delay = min(base * 2^extraFails, cap)` — نه قفل دائمی، چون قفل دائمی ابزار DoS است (مهاجم با رمزهای غلط عمدی، قربانی را می‌بندد). پاسخ همه‌ی شکست‌ها یکسان: «ایمیل یا رمز نادرست»؛ افشای وجود قفل به مهاجم می‌گوید رمز درست است و فقط باید صبر کند.
`precheck` **قبل از** `password_verify` اجرا می‌شود تا CPU در برابر هش‌های کند مصرف‌زدنی نشود.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| قفل موقت + backoff سقف‌دار (انتخاب) | خودکار می‌گشاید، ضد DoS قفل‌سازی | پیچیدگی متوسط |
| قفل دائمی + پشتیبانی انسانی | ساده | DoS با اهرم قفل‌سازی؛ هزینه عملیات |
| فقط rate limit per-IP | بدون DB | در Stuffing توزیع‌شده بی‌اثر |
| CAPTCHA پس از n خطا | مقاوم به اتوماسیون | وابستگی خارجی — ممنوع در پروژه |
انتخاب backoff موقت + rate limit IP؛ عذر: پوشش دو بردار حمله بدون قفل‌سازی دائمی و بدون سرویس بیرونی.

## 5. طراحی (Design)
- آستانه: پس از ۵ خطای پیاپی (`MAX_FAILS`)، تلاش‌های بعدی رد می‌شوند تا `locked_until`.
- تأخیر: `min(30 * 2^(fails-5), 900)` ثانیه — با هر خطای جدید رشد و در سقف ۱۵ دقیقه می‌ماند.
- ورود موفق → صفر شدن `failed_attempts` و پاک شدن `locked_until`.
- precheck: اول rate limit IP، سپس چک `locked_until` حساب.
- پیام شکست در متد استاتیک `denyMessage()` تا صداشو نتواند پیام متنوع/افشاگر بسازد.

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
if (!password_verify($pw, $row['hash'])) {
    echo "رمز اشتباه است";          // بدون شمارش → Brute Force آزاد
}
if ($row['failed_attempts'] > 5) {
    die("حساب شما تا 10 دقیقه قفل است"); // افشای وضعیت + die بدون کد HTTP درست
}
```
دلیل: بدون throttle هر درخواست یک حدس رایگان است؛ پیام قفل به مهاجم دو اطلاعات کلیدی می‌دهد: «رمز درست است» و «مدت انتظار»؛ `die` پس از چاپ پیام درخواست HTTP را با کد نامناسب می‌بندد.

✅ **کد امن — LoginThrottle کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Security;

use PDO;
use Pure\Security\FileRateLimiter;
use Pure\Logging\Logger;

final class LoginThrottle
{
    private const MAX_FAILS  = 5;
    private const BASE_DELAY = 30;   // ثانیه
    private const CAP        = 900;  // ۱۵ دقیقه

    public function __construct(
        private PDO $db,
        private FileRateLimiter $ipLimiter,
        private Logger $log,
    ) {}

    /** قبل از password_verify صدا زده می‌شود؛ false = رد درخواست. */
    public function precheck(string $email, string $ip): bool
    {
        if (!$this->ipLimiter->allow('login:ip:' . $ip, 20, 300)) return false;
        $st = $this->db->prepare(
            'SELECT failed_attempts, locked_until FROM users WHERE email = :e LIMIT 1'
        );
        $st->execute(['e' => $email]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return true;                 // ناموجود: تأخیر در S-07
        return (int) $row['locked_until'] <= time();
    }

    public function onFailure(string $email): void
    {
        $st = $this->db->prepare('SELECT failed_attempts FROM users WHERE email = :e');
        $st->execute(['e' => $email]);
        $fails = (int) $st->fetchColumn() + 1;
        $delay = 0;
        if ($fails >= self::MAX_FAILS) {
            $delay = min(self::CAP, self::BASE_DELAY * (2 ** min($fails - self::MAX_FAILS, 5)));
        }
        $this->db->prepare(
            'UPDATE users SET failed_attempts = :f,
             locked_until = CASE WHEN :d > 0 THEN :until ELSE locked_until END
             WHERE email = :e'
        )->execute(['f' => $fails, 'd' => $delay, 'until' => time() + $delay, 'e' => $email]);
        $this->log->warning('login.fail', ['email_hash' => sha1($email)]); // ایمیل خام لاگ نمی‌شود
    }

    public function onSuccess(int $userId): void
    {
        $this->db->prepare(
            'UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = :u'
        )->execute(['u' => $userId]);
    }

    /** تنها پیام مجاز برای همه‌ی شکست‌ها — بدون اشاره به قفل/شمارش. */
    public static function denyMessage(): string
    {
        return 'ایمیل یا رمز عبور نادرست است.';
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/throttle.php
$th = new App\Security\LoginThrottle($pdo, new Pure\Security\FileRateLimiter('/tmp/rl'), $logger);
for ($i = 1; $i <= 7; $i++) {
    if (!$th->precheck('ali@example.com', '127.0.0.1')) { $i = 99; break; }
    $th->onFailure('ali@example.com');   // شبیه‌سازی رمز غلط
}
var_dump($th->precheck('ali@example.com', '127.0.0.1')); // bool(false) — قفل موقت فعال
echo App\Security\LoginThrottle::denyMessage(), PHP_EOL;
// ورود موفق نهایی: $th->onSuccess(1) → قفل صفر می‌شود
```
خروجی انتظاری: پس از ۶ تلاش غلط، تلاش هفتم با `bool(false)` رد و پیام `ایمیل یا رمز عبور نادرست است.` چاپ می‌شود — با HTTP 401 یکسان، بدون ذکر قفل.

## 8. محدودیت‌ها و هشدارها (Limitations)
- مهاجم می‌تواند با رمزهای غلط عمدی، ورود قربانی را تا سقف ۱۵ دقیقه به‌تأخیر بیندازد؛ پیام یکسان این واقعیت را مخفی ولی حذف نمی‌کند.
- FileRateLimiter برای تک‌سرور است؛ خوشه به store مشترک نیاز دارد.
- شمارش فقط per-account کافی نیست و per-IP هم لازم است؛ ترکیب هر دو در precheck انجام شده.
- cleanup ردیف‌ها/کوکی‌های قدیمی throttle باید job دوره‌ای داشته باشد؛ لاگ با ایمیل هش‌شده (PII کمتر).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (پیام غیرافشاگر، backoff سقف‌دار، rate limit IP، Prepared Statement، precheck قبل از verify)
- [ ] لاگ‌ها بدون رمز و بدون ایمیل خام هستند (sha1 برای همبستگی)

## 10. منابع و ارجاعات (References)
- OWASP Authentication Cheat Sheet (Lockout): https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
- OWASP Credential Stuffing Prevention: https://cheatsheetseries.owasp.org/cheatsheets/Credential_Stuffing_Prevention_Cheat_Sheet.html
