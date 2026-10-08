# R-18 — Password Reset Flow

## 1. هدف (Purpose)
جریان بازنشانی گذرواژه: درخواست با پیام یکسان، صدور توکن امن یک‌بارمصرف با انقضای کوتاه، ایمیل، فرم Reset، تغییر رمز با ARGON2ID و ابطال همهٔ نشست‌های فعال؛ اجرا با bin/php.

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/pdo-factory.php، scaffolds/mailer.php، scaffolds/csrf.php و scaffolds/rate-limiter.php
- scaffolds/migrator.php برای جدول‌های users، password_resets و auth_tokens؛ الگوهای R-16 و R-17

## 3. مفهوم (Concept)
درخواست Reset هرگز وجود یا عدم وجود ایمیل را افشا نمی‌کند؛ پاسخ همیشه: «اگر حسابی با این ایمیل باشد، پیوند بازنشانی ارسال شد.» توکن با random_bytes(32) ساخته، فقط hash('sha256') آن با expires_at کوتاه (۳۰ دقیقه) ذخیره و با hash_equals بررسی می‌شود؛ مصرف یک‌بارمصرف با علامت‌گذاری used_at تضمین می‌شود. پس از تغییر موفق، همهٔ نشست‌ها با افزایش session_epoch و حذف auth_tokens باطل می‌شوند تا کوکی‌ها و نشست‌های مسروقه بی‌اثر شوند.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب |
| --- | --- | --- |
| توکن URL با انقضا | استاندارد؛ بدون نصب اضافه | نشت از طریق Referer/لاگ |
| ذخیرهٔ توکن خام | پیاده‌سازی سریع | نشت DB ⇒ نشت توکن |
| ذخیرهٔ هش توکن | مقاوم به نشت DB | یک فیلد و یک محاسبهٔ بیشتر |

## 5. طراحی (Design)
- جدول password_resets(user_id, token_hash UNIQUE, expires_at, used_at NULL)؛ کلاس PasswordReset با request(string): string و reset(string,string): string و نرخ ۳/ساعت با RateLimiter
- ابطال نشست: UPDATE users SET session_epoch = session_epoch + 1 و DELETE auth_tokens کاربر

## 6. پیاده‌سازی (Implementation)

### گام ۱: مهاجرت جدول‌ها
```php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../scaffolds/mailer.php';
require __DIR__ . '/../scaffolds/rate-limiter.php';
require __DIR__ . '/../scaffolds/migrator.php';
$migrator->add('010_password_resets', 'CREATE TABLE IF NOT EXISTS password_resets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL
) ENGINE=InnoDB');
$migrator->add('011_users_epoch', 'ALTER TABLE users
    ADD COLUMN IF NOT EXISTS session_epoch INT UNSIGNED NOT NULL DEFAULT 1');
$migrator->run();
```

### گام ۲: درخواست Reset با پیام یکسان
```php
final class PasswordReset
{
    public const REPLY = 'اگر حسابی با این ایمیل باشد، پیوند بازنشانی ارسال شد.';

    public function __construct(
        private \PDO $pdo,
        private \Pure\Mail\Mailer $mailer,
        private \Pure\Security\RateLimiter $limiter,
    ) {}

    public function request(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (!$this->limiter->allow('pwreset:' . hash('sha256', $email), 3, 3600)) {
            return self::REPLY; // حتی در محدودیت نرخ، پیام یکسان
        }
        $st = $this->pdo->prepare('SELECT id FROM users WHERE email = :e AND status = "active"');
        $st->execute([':e' => $email]);
        $userId = $st->fetchColumn();
        if ($userId === false) {
            return self::REPLY; // ضد User Enumeration
        }
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at)
             VALUES (:u, :t, DATE_ADD(NOW(), INTERVAL 30 MINUTE))')
            ->execute([':u' => $userId, ':t' => hash('sha256', $token)]);
        $this->mailer->send($email, 'بازنشانی گذرواژه', 'لینک: https://example.com/reset?token=' . $token . ' (۳۰ دقیقه اعتبار دارد)');
        return self::REPLY;
    }
}
```

### گام ۳: راستی‌آزمایی توکن
```php
private function resolve(string $token): ?array
{
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return null;
    }
    $st = $this->pdo->prepare('SELECT id, user_id, token_hash FROM password_resets
         WHERE token_hash = :t AND expires_at > NOW() AND used_at IS NULL');
    $st->execute([':t' => hash('sha256', $token)]);
    $row = $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    if ($row === null
        || !hash_equals((string) $row['token_hash'], hash('sha256', $token))) {
        return null;
    }
    return ['user_id' => (int) $row['user_id'], 'reset_id' => (int) $row['id']];
}
```

### گام ۴: تغییر گذرواژه و ابطال نشست‌ها
```php
public function reset(string $token, string $newPassword): string
{
    $ctx = $this->resolve($token);
    if ($ctx === null || strlen($newPassword) < 8 || strlen($newPassword) > 200) {
        return 'پیوند نامعتبر است یا گذرواژه کوتاه است.';
    }
    $hash = password_hash($newPassword, PASSWORD_ARGON2ID);
    $this->pdo->beginTransaction();
    try {
        $this->pdo->prepare('UPDATE users SET password_hash = :p, session_epoch = session_epoch + 1
             WHERE id = :u')
            ->execute([':p' => $hash, ':u' => $ctx['user_id']]);
        $this->pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = :i')
            ->execute([':i' => $ctx['reset_id']]);                    // یک‌بارمصرف
        $this->pdo->prepare('DELETE FROM auth_tokens WHERE user_id = :u')->execute([':u' => $ctx['user_id']]);
        $this->pdo->commit();
    } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
    return 'گذرواژه تغییر کرد؛ لطفاً دوباره وارد شوید.';
}
```

### گام ۵: کنترل نشست با epoch
```php
// در هر درخواست پس از ورود (الگوی R-17):
$st = $pdo->prepare('SELECT session_epoch FROM users WHERE id = :u');
$st->execute([':u' => $_SESSION['uid']]);
if ((int) $st->fetchColumn() !== (int) ($_SESSION['epoch'] ?? -1)) {
    session_destroy(); exit('session revoked'); // نشست قدیمی پس از Reset بی‌اعتبار است
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/reset-demo.php
# خروجی انتظاری:
# ایمیل ناشناس / موجود (هر دو): اگر حسابی با این ایمیل باشد، پیوند بازنشانی ارسال شد.
# reset با توکن درست + رمز جدید → گذرواژه تغییر کرد؛ لطفاً دوباره وارد شوید.
# همان توکن دوباره → پیوند نامعتبر است (یک‌بارمصرف)؛ نشست قدیمی کاربر → session revoked
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- ایمیل واقعی در sandbox ارسال نمی‌شود؛ Mailer شبیه‌سازی‌شده است و لینک در فایل/خروجی ثبت می‌شود.
- درایور pdo_sqlite غایب است (MariaDB پورت 13306)؛ پردازش‌ها ephemeral هستند و تست انقضای ۳۰ دقیقه‌ای با TTL کوچک در یک اجرای bin/php شبیه‌سازی شود.
- «ALTER TABLE … ADD COLUMN IF NOT EXISTS» به نسخهٔ نسبتاً جدید MariaDB نیاز دارد.
- پیوند بازنشانی را هرگز لاگ نکنید و با Referrer-Policy نشت از Referer را ببندید.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (هش توکن، hash_equals، انقضا، یک‌بارمصرف، ARGON2ID، ابطال نشست، پیام یکسان)
- [ ] پس از Reset همهٔ نشست‌ها و کوکی‌های Remember Me کاربر باطل می‌شوند

## 10. منابع و ارجاعات (References)
- PHP: password_hash — https://www.php.net/manual/function.password-hash.php
- PHP: random_bytes — https://www.php.net/manual/function.random-bytes.php
- PHP: hash_equals — https://www.php.net/manual/function.hash-equals.php
