# R-20 — Two-Factor Auth (TOTP)

## 1. هدف (Purpose)
افزودن تأیید دومرحله‌ای مبتنی بر زمان (TOTP مطابق RFC 6238): Setup با راز تصادفی، URI استاندارد otpauth:// برای اپ Authenticator، تأیید کد با hash_equals، صدور Recovery Codes و فعال‌سازی نهایی؛ اجرا با bin/php.

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/pdo-factory.php و scaffolds/totp.php (Pure\Auth\Totp با recoveryCodes)
- scaffolds/migrator.php برای ستون‌های دومرحله‌ای و جدول recovery_codes؛ کاربرِ وارد‌شده از R-17

## 3. مفهوم (Concept)
TOTP کد ۶رقمی است که از HMAC-SHA1 روی شمارندهٔ ۳۰ثانیه‌ای (floor(time/30)) با راز مشترک ساخته می‌شود؛ پنجرهٔ ±۱ برای جبران ساعتِ کج پذیرفته و مقایسه فقط با hash_equals انجام می‌شود (ضد Timing Attack). راز ۲۰بایتی با random_bytes ساخته و Base32 رمز می‌شود و تا پیش از تأیید نخستین کد، دومرحله‌ای «فعال» نمی‌شود. Recovery Codes ده کد یک‌بارمصرف است که فقط هش ذخیره می‌شود — کد بازیابی هم credential است؛ هش سریع/بدون نمک ممنوع — ARGON2ID با نمک (سند S-16) — و در گم‌شدن گوشی جایگزین کد زمانی است. تصویر QR به کتابخانهٔ بیرونی نیاز دارد که مجاز نیست؛ به‌جای آن URI استاندارد otpauth:// ارائه می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب |
| --- | --- | --- |
| TOTP (این Recipe) | آفلاین؛ بدون سرویس بیرونی | وابسته به ساعت درست |
| WebAuthn | قوی‌ترین | پیچیده؛ خارج از scope |

## 5. طراحی (Design)
- ستون‌های users: totp_secret_b32 و totp_enabled؛ جدول recovery_codes(user_id, code_hash, used_at) با ذخیرهٔ فقط هش
- کلاس TotpSetup با start/confirm/recoveryCodes/useRecoveryCode و scaffold Pure\Auth\Totp با generateSecret/code/verify(window=1, period=30) و hashRecoveryCode/verifyRecoveryCode (ARGON2ID)؛ ترتیب: start → اسکن URI → confirm → enable + Recovery Codes

## 6. پیاده‌سازی (Implementation)

### گام ۱: مهاجرت و صدور راز
```php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../scaffolds/totp.php';
require __DIR__ . '/../scaffolds/migrator.php';
$migrator->add('020_totp', 'ALTER TABLE users
    ADD COLUMN IF NOT EXISTS totp_secret_b32 VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS totp_enabled TINYINT(1) NOT NULL DEFAULT 0');
$migrator->add('021_recovery', 'CREATE TABLE IF NOT EXISTS recovery_codes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    code_hash VARCHAR(255) NOT NULL, -- هش ARGON2ID طولانی‌تر از ۶۴ کاراکتر است
    used_at DATETIME NULL
) ENGINE=InnoDB');
$migrator->run();
final class TotpSetup
{
    public function __construct(private \PDO $pdo) {}

    public function start(int $userId): array
    {
        $secret = \Pure\Auth\Totp::generateSecret(); // random_bytes(20) + Base32
        $this->pdo->prepare('UPDATE users SET totp_secret_b32 = :s, totp_enabled = 0 WHERE id = :u')
            ->execute([':s' => $secret, ':u' => $userId]);
        $uri = 'otpauth://totp/MyApp:user' . $userId . '?secret=' . $secret . '&issuer=MyApp&digits=6&period=30&algorithm=SHA1';
        return ['secret' => $secret, 'uri' => $uri]; // URI در اپ Authenticator وارد می‌شود
    }
}
```

### گام ۲: هستهٔ محاسبهٔ TOTP (درون scaffold — verify پارامتر period دارد)
```php
public static function code(string $base32Secret, ?int $at = null, int $period = 30, int $digits = 6): string
{
    $at ??= time();
    $counter = intdiv($at, $period);
    $h = hash_hmac('sha1', pack('J', $counter), self::base32Decode($base32Secret), true);
    $off = ord($h[19]) & 0x0F; // Dynamic Truncation
    $val = ((ord($h[$off]) & 0x7F) << 24) | (ord($h[$off + 1]) << 16)
         | (ord($h[$off + 2]) << 8) | ord($h[$off + 3]);
    return str_pad((string) ($val % 10 ** $digits), $digits, '0', STR_PAD_LEFT);
}
public static function verify(string $base32Secret, string $input, ?int $at = null, int $window = 1, int $period = 30): bool
{
    $at ??= time();
    if (preg_match('/^\\d{6,8}$/', $input) !== 1) { return false; }
    for ($shift = -$window; $shift <= $window; $shift++) {
        if (hash_equals(self::code($base32Secret, $at + $shift * $period, $period, strlen($input)), $input)) { return true; }
    }
    return false;
}
```

### گام ۳: تأیید نخستین کد و فعال‌سازی
```php
public function confirm(int $userId, string $code): bool
{
    $st = $this->pdo->prepare('SELECT totp_secret_b32 FROM users WHERE id = :u');
    $st->execute([':u' => $userId]);
    $secret = (string) $st->fetchColumn();
    if ($secret !== '' && \Pure\Auth\Totp::verify($secret, $code)) {
        $this->pdo->prepare('UPDATE users SET totp_enabled = 1 WHERE id = :u')->execute([':u' => $userId]);
        return true;
    }
    return false;
}
```

### گام ۴: صدور و مصرف Recovery Codes
```php
/** @return string[] کدها فقط یک بار نمایش داده می‌شوند */
public function recoveryCodes(int $userId): array
{
    $codes = [];
    $this->pdo->beginTransaction();
    try {
        $this->pdo->prepare('DELETE FROM recovery_codes WHERE user_id = :u')->execute([':u' => $userId]);
        $st = $this->pdo->prepare('INSERT INTO recovery_codes (user_id, code_hash) VALUES (:u, :h)');
        for ($i = 0; $i < 10; $i++) {
            $codes[] = $code = bin2hex(random_bytes(5));
            $st->execute([':u' => $userId, ':h' => \Pure\Auth\Totp::hashRecoveryCode($code)]); // ARGON2ID با نمک — هش سریع/بدون نمک ممنوع (سند S-16)
        }
        $this->pdo->commit();
    } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
    return $codes;
}
public function useRecoveryCode(int $userId, string $code): bool
{
    $st = $this->pdo->prepare('SELECT id, code_hash FROM recovery_codes WHERE user_id = :u AND used_at IS NULL');
    $st->execute([':u' => $userId]);
    foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        if (\Pure\Auth\Totp::verifyRecoveryCode($code, (string) $row['code_hash'])) { // password_verify (ARGON2ID) — مقایسهٔ زمان‌ثابت
            $this->pdo->prepare('UPDATE recovery_codes SET used_at = NOW() WHERE id = :i')->execute([':i' => $row['id']]);
            return true; // یک‌بارمصرف
        }
    }
    return false;
}
```

### گام ۵: جریان ورود دومرحله‌ای
```php
// پس از موفقیت مرحلهٔ رمز (R-17) اگر totp_enabled=1؛ نشست هنوز کامل نیست:
$_SESSION['pre_2fa_uid'] = $userId;
// در گام بعدی با کد کاربر:
if (\Pure\Auth\Totp::verify($secret, $code) || $setup->useRecoveryCode((int) $_SESSION['pre_2fa_uid'], $code)) {
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $_SESSION['pre_2fa_uid']; unset($_SESSION['pre_2fa_uid']);
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/totp-demo.php
# خروجی انتظاری:
# secret=JBSWY3DPEHPK3PXP  uri=otpauth://totp/MyApp:user1?secret=…
# کدِ همین لحظه: 482901 → verify=true ؛ کد اشتباه → verify=false
# recovery codes: 10 کد صادر شد (فقط همین یک بار نمایش داده می‌شود)؛ مصرف یک کد → true و مصرف دوباره → false
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- تصویر QR به کتابخانهٔ بیرونی نیاز دارد که ممنوع است؛ خروجی «URI استاندارد otpauth://» است که اپ‌های Authenticator به‌صورت دستی نیز می‌پذیرند.
- ساعت سرور و گوشی باید صحیح باشند؛ drift بیشتر از پنجرهٔ ±۱ رد می‌شود.
- درایور pdo_sqlite غایب است؛ کوئری‌ها روی MariaDB پورت 13306 اجرا می‌شوند و پردازش‌ها ephemeral هستند.
- راز TOTP مانند گذرواژه محرمانه است؛ لاگ نکنید و فقط در Setup نمایش دهید.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes، hash_equals، هش Recovery Codes با ARGON2ID، بدون eval/exec و خانوادهٔ آن)
- [ ] فعال‌سازی فقط پس از تأیید یک کد معتبر انجام می‌شود

## 10. منابع و ارجاعات (References)
- PHP: hash_hmac — https://www.php.net/manual/function.hash-hmac.php
- PHP: hash_equals — https://www.php.net/manual/function.hash-equals.php
- PHP: random_bytes — https://www.php.net/manual/function.random-bytes.php
