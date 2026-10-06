# S-06 — احراز دو مرحله‌ای (2FA) با TOTP

## 1. هدف (Purpose)
پیاده‌سازی TOTP سازگار با Google Authenticator طبق RFC 6238 با HMAC-SHA1: تولید Secret، otpauth URL، کدهای Recovery و رد Replay. پیاده‌سازی مرجع: `scaffolds/totp.php` (کلاس `Pure\Auth\Totp`). کد کامل سرویس `TwoFactorService`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ (`hash_hmac` با 'sha1')؛ GD فقط برای رندر مفهومی QR اختیاری است
- scaffolds/totp.php، scaffolds/session.php، scaffolds/pdo-factory.php
- جدول‌های `user_2fa(user_id, secret, status, last_counter)` و `recovery_codes(user_id, code_hash, used_at)`

## 3. مفهوم (Concept)
TOTP = HOTP با شمارنده‌ی زمانی: `code = truncate(HMAC-SHA1(secret, floor(unixtime/30))) mod 10^6`. کاربر و سرور با Secret مشترک ۲۰ بایتی (Base32) و همان شمارنده، کد ۶ رقمی یکسان می‌سازند.
- Secret از طریق otpauth URL منتقل می‌شود: `otpauth://totp/Label?secret=…&issuer=PureApp&algorithm=SHA1&digits=6&period=30`؛ QR مفهومی با GD یا رندر سمت کلاینت.
- به‌دلیل drift ساعت، پنجره‌ی `window=±1` (سه شمارنده) پذیرفته می‌شود؛ اما هر شمارنده فقط یک‌بار مصرف می‌شود (`last_counter`) — دفاع Replay.
- Recovery Codes: ۸ کد `random_bytes(5)`؛ فقط هش ذخیره — کد بازیابی هم credential است؛ هش سریع/بدون نمک ممنوع — ARGON2ID با نمک (سند S-16)؛ مصرف → used_at. پشتیبانِ از‌دست‌رفتن گوشی.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| TOTP (انتخاب) | آفلاین، استاندارد باز، بدون سرویس خارجی | وابسته به ساعت دقیق، Setup با QR |
| SMS OTP | ساده برای کاربر | SIM-swap، هزینه، امنیت پایین |
| WebAuthn/Passkey | مقاوم‌ترین، ضد فیشینگ | پیچیدگی بالا؛ خارج از PHP خالص |
انتخاب TOTP + Recovery؛ عذر: تنها گزینه‌ی بدون وابستگی خارجی که از‌دست‌رفتن دستگاه را پوشش می‌دهد.

## 5. طراحی (Design)
- `startEnrollment()`: Secret تازه با وضعیت `pending`؛ تا اولین verify موفق فعال نمی‌شود (جلوگیری از قفل‌سازی با اسکن جعلی).
- `confirm(code)`: تأیید برای فعال‌سازی؛ `challenge(code)`: مرحله‌ی دوم ورود با window و رد Replay.
- مقایسه‌ی کدها فقط با `hash_equals` (زمان‌ثابت)؛ در جریان ورود، پس از password موفق نشست در حالت `2fa_pending` می‌ماند تا challenge/recovery پاس شود.
- `newRecoveryCodes()`: حذف قبلی‌ها و صدور تازه؛ هش کد بازیابی با `Totp::hashRecoveryCode()` (ARGON2ID)؛ `useRecoveryCode()`: یک‌بارمصرف با `Totp::verifyRecoveryCode()`.
- در جریان ورود: پس از password موفق، نشست در حالت `2fa_pending` می‌ماند تا challenge/recovery پاس شود.

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
$secret = 'abcdefghijklmnop';            // ثابت، کوتاه، قابل حدس
if ($code == $this->totp($secret, time())) {  // بدون window و بدون یک‌بارمصرف
    $_SESSION['2fa_ok'] = true;          // Replay بلافاصله موفق است
}
```
دلیل: secret ثابت یعنی همه‌ی کاربران یک کلید مشترک دارند؛ بدون window با کوچک‌ترین drift ورود می‌شکند یا بدون رد Replay، کد ربوده‌شده تا ۳۰ ثانیه قابل استفاده مجدد است؛ `==` در PHP مقایسه‌ی عددی رشته‌ها را هم انجام می‌دهد.

✅ **کد امن — TwoFactorService کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Security;
use PDO;
use Pure\Auth\Totp;
final class TwoFactorService
{
    public function __construct(private PDO $db) {}
    public function startEnrollment(int $userId, string $label): array
    {
        $secret = Totp::generateSecret();               // ۲۰ بایت، Base32
        $this->db->prepare(
            'INSERT INTO user_2fa (user_id, secret, status, last_counter)
             VALUES (:u,:s,"pending",0)
             ON CONFLICT(user_id) DO UPDATE SET secret=:s2, status="pending", last_counter=0'
        )->execute(['u' => $userId, 's' => $secret, 's2' => $secret]);
        return ['secret' => $secret, 'uri' => Totp::otpauthUrl($secret, $label, 'PureApp')]; // (secret, label, issuer)
    }
    public function confirm(int $userId, string $code): bool   // فعال‌سازی
    {
        $row = $this->fetch($userId);
        if (!$row || $row['status'] !== 'pending') return false;
        if (!Totp::verify($row['secret'], $code, window: 1)) return false;
        $this->db->prepare('UPDATE user_2fa SET status="active", last_counter=:c WHERE user_id=:u')
                 ->execute(['c' => intdiv(time(), 30), 'u' => $userId]); // شمارنده‌ی فعلی = intdiv(time, period)
        return true;
    }
    public function challenge(int $userId, string $code): bool // مرحله‌ی دوم ورود
    {
        $row = $this->fetch($userId);
        if (!$row || $row['status'] !== 'active') return false;
        $at = time();
        for ($i = 1; $i >= -1; $i--) {                  // window = ±1 شمارنده (±۳۰ ثانیه)
            $ts = $at + $i * 30;
            $c = intdiv($ts, 30);                       // شمارنده‌ی زمانی (RFC 6238)
            if ($c <= (int) $row['last_counter']) continue;   // رد Replay
            if (hash_equals(Totp::code($row['secret'], $ts), $code)) {
                $this->db->prepare('UPDATE user_2fa SET last_counter=:c WHERE user_id=:u')
                         ->execute(['c' => $c, 'u' => $userId]);
                return true;
            }
        }
        return false;
    }
    public function newRecoveryCodes(int $userId, int $n = 8): array
    {
        $this->db->prepare('DELETE FROM recovery_codes WHERE user_id=:u')->execute(['u' => $userId]);
        $codes = [];
        for ($i = 0; $i < $n; $i++) {
            $code = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = $code;
            $this->db->prepare('INSERT INTO recovery_codes (user_id, code_hash) VALUES (:u,:h)')
                     ->execute(['u' => $userId, 'h' => Totp::hashRecoveryCode($code)]); // ARGON2ID با نمک — هش سریع/بدون نمک ممنوع (سند S-16)
        }
        return $codes;                                  // فقط یک‌بار نمایش داده می‌شود
    }
    public function useRecoveryCode(int $userId, string $code): bool
    {
        $st = $this->db->prepare('SELECT id, code_hash FROM recovery_codes WHERE user_id=:u AND used_at IS NULL');
        $st->execute(['u' => $userId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (Totp::verifyRecoveryCode($code, (string) $r['code_hash'])) { // password_verify (ARGON2ID) — مقایسه‌ی زمان‌ثابت
                $this->db->prepare('UPDATE recovery_codes SET used_at=:t WHERE id=:id')
                         ->execute(['t' => time(), 'id' => $r['id']]);
                return true;
            }
        }
        return false;
    }
    private function fetch(int $userId): ?array
    {
        $st = $this->db->prepare('SELECT * FROM user_2fa WHERE user_id=:u');
        $st->execute(['u' => $userId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/totp.php
$svc = new App\Security\TwoFactorService($pdo);
$en = $svc->startEnrollment(1, 'ali@example.com');  // uri: otpauth://totp/…
$code = Pure\Auth\Totp::code($en['secret']);        // کد ۶ رقمی زمانِ فعلی
var_dump($svc->confirm(1, $code));                  // bool(true)
var_dump($svc->challenge(1, $code));                // bool(false) — Replay رد شد!
$codes = $svc->newRecoveryCodes(1); var_dump($svc->useRecoveryCode(1, $codes[0])); // bool(true)
var_dump($svc->useRecoveryCode(1, $codes[0]));      // bool(false) — یک‌بارمصرف
```
خروجی انتظاری: `bool(true)`، `bool(false)` (کد مصرف‌شده)، `bool(true)`، `bool(false)`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- window بزرگ‌تر از 1 ریسک Replay را بالا می‌برد؛ ساعت سرور باید NTP-sync باشد وگرنه drift بزرگ همه را قفل می‌کند.
- تولید QR کامل با PHP خالص خارج از دامنه است؛ otpauth URL به کلاینت داده می‌شود (رندر QR سمت کلاینت یا GD مفهومی).
- Secret در DB متن است؛ در threat model فعلی پذیرفته، در خوشه Envelope-encrypt توصیه می‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes، hash_equals، رد Replay با last_counter، هش recovery codes با ARGON2ID)
- [ ] پارامترهای RFC (SHA1/6رقمی/30ثانیه) بدون هشدار سازگاری تغییر نمی‌کنند

## 10. منابع و ارجاعات (References)
- RFC 6238 (TOTP) و RFC 4226 (HOTP) — مرجع مشخصات
- https://www.php.net/manual/en/function.hash-hmac.php
- https://www.php.net/manual/en/function.password-hash.php — ARGON2ID برای هش کد بازیابی
- OWASP Multifactor Authentication Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Multifactor_Authentication_Cheat_Sheet.html
