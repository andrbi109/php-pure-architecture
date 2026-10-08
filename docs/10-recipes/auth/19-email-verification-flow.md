# R-19 — Email Verification Flow

## 1. هدف (Purpose)
تأیید ایمیل با توکن امضاشدهٔ بدون حالت (Stateless): امضای HMAC، انقضای زمانی، ارسال مجدد نرخ‌محور و فعال‌سازی حساب؛ اجرا با bin/php.

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/pdo-factory.php، scaffolds/mailer.php و scaffolds/config.php
- scaffolds/rate-limiter.php برای محدودیت Resend
- الگوی توکن‌محور R-16 برای مقایسه (اینجا توکن در DB ذخیره نمی‌شود)

## 3. مفهوم (Concept)
به‌جای جدول توکن، Payload (ایمیل + زمان انقضا + نوع عمل) با base64_encode امن‌شدهٔ URL همراه با امضای hash_hmac('sha256', payload, key) ارسال می‌شود: لینک = payload.signature. بررسی سه‌مرحله‌ای است: باز کردن payload، کنترل انقضا و مقایسهٔ امضا با hash_equals. کلید HMAC از scaffolds/config.php می‌آید و هرگز در کد هاردکد نمی‌شود. مزیت: بدون ذخیره در DB؛ عیب: ابطال زودهنگام ممکن نیست — جبران آن این است که فعال‌سازی فقط وقتی انجام می‌شود که status کاربر هنوز pending باشد، پس توکنِ پس از تأیید عملاً بی‌اثر می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب |
| --- | --- | --- |
| توکن DB (R-16) | ابطال‌پذیر؛ یک‌بارمصرف | جدول و پاک‌سازی دوره‌ای |
| توکن امضاشدهٔ Stateless | بدون DB؛ سریع | ابطال زودهنگام ندارد (این Recipe) |
| کد OTP | UX ساده | فضای حدس کوچک‌تر |

## 5. طراحی (Design)
- کلاس EmailVerifier با sign(string $email, int $ttl = 21600): string و verify(string $token): ?array؛ claims: {"email":..., "exp":..., "act":"verify"} با TTL ۶ ساعت
- کلاس VerificationService برای send/resend با RateLimiter (۳ بار در ساعت) و activate
- پیام ثابت: «اگر حساب تأییدنشده‌ای با این ایمیل باشد، پیام جدیدی ارسال شد.»

## 6. پیاده‌سازی (Implementation)

### گام ۱: ابزار Base64URL و امضای توکن
```php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../scaffolds/mailer.php';
require __DIR__ . '/../scaffolds/config.php';

function b64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}
function b64urlDecode(string $str): string|false
{
    return base64_decode(strtr($str, '-_', '+/'), true);
}
final class EmailVerifier
{
    public function __construct(private string $key) {} // کلید از scaffolds/config.php

    public function sign(string $email, int $ttl = 21600): string
    {
        $claims  = ['email' => $email, 'exp' => time() + $ttl, 'act' => 'verify'];
        $payload = b64url((string) json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $payload . '.' . b64url(hash_hmac('sha256', $payload, $this->key, true));
    }
}
```

### گام ۲: راستی‌آزمایی امضا و انقضا
```php
public function verify(string $token): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 2) { return null; }
    [$payload, $sig] = $parts;
    $expect = hash_hmac('sha256', $payload, $this->key, true);
    $given  = b64urlDecode($sig);
    if ($given === false || !hash_equals($expect, $given)) {
        return null; // امضای نامعتبر (ضد Timing Attack)
    }
    $claims = json_decode((string) b64urlDecode($payload), true);
    if (!is_array($claims) || ($claims['act'] ?? '') !== 'verify'
        || !isset($claims['email'], $claims['exp'])
        || (int) $claims['exp'] < time()) {
        return null; // انقضا یا ساختار نامعتبر
    }
    return $claims;
}
```

### گام ۳: ارسال و Resend با نرخ محدود
```php
final class VerificationService
{
    public const REPLY = 'اگر حساب تأییدنشده‌ای با این ایمیل باشد، پیام جدیدی ارسال شد.';

    public function __construct(
        private \PDO $pdo,
        private \Pure\Mail\Mailer $mailer,
        private \Pure\Security\RateLimiter $limiter,
        private EmailVerifier $verifier,
    ) {}

    public function send(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (!$this->limiter->allow('verify:' . hash('sha256', $email), 3, 3600)) {
            return self::REPLY; // پیام یکسان در محدودیت نرخ
        }
        $st = $this->pdo->prepare('SELECT id FROM users WHERE email = :e AND status = "pending"');
        $st->execute([':e' => $email]);
        if ($st->fetchColumn() === false) {
            return self::REPLY; // ضد User Enumeration
        }
        $this->mailer->send($email, 'تأیید ایمیل', 'لینک: https://example.com/verify?t=' . $this->verifier->sign($email));
        return self::REPLY;
    }
}
```

### گام ۴: فعال‌سازی حساب
```php
public function activate(string $token): bool
{
    $claims = $this->verifier->verify($token);
    if ($claims === null) {
        return false;
    }
    $st = $this->pdo->prepare('UPDATE users SET status = "active"
         WHERE email = :e AND status = "pending"'); // پس از تأیید، توکن بی‌اثر می‌شود
    $st->execute([':e' => (string) $claims['email']]);
    return $st->rowCount() === 1;
}
```

### گام ۵: نمایش نتیجهٔ ایمن
```php
$ok  = $svc->activate($_GET['t'] ?? '');
$msg = $ok ? 'ایمیل شما تأیید شد.' : 'پیوند نامعتبر یا منقضی است.';
echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'), PHP_EOL;
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/verify-demo.php
# خروجی انتظاری:
# token=eyJlbWFpbCI6…  (payload.signature)
# activate با توکن درست → ایمیل شما تأیید شد.
# activate با دستکاری امضا یا دوبارهٔ همان توکن → پیوند نامعتبر یا منقضی است.
# درخواست چهارم Resend در یک ساعت → پیام یکسان؛ اما ایمیلی ارسال نمی‌شود
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Stateless بودن یعنی ابطال توکن پیش از انقضا ممکن نیست؛ کنترل status در گام ۴ این حفره را می‌بندد.
- Payload رمزنگاری نشده، فقط امضاشده است؛ محتوای آن (ایمیل) قابل خواندن است و نباید دادهٔ محرمانه داخل آن گذاشت.
- درایور pdo_sqlite غایب است (MariaDB پورت 13306)؛ پردازش‌ها ephemeral هستند و تست انقضا با TTL کوچک در یک اجرای bin/php انجام شود.
- کلید HMAC باید از scaffolds/config.php بیاید و از rotate شدن خارج‌شدن آن یعنی ابطال همهٔ توکن‌های باز.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (hash_equals، HMAC با کلید config، انقضا، Rate Limit، پیام یکسان)
- [ ] توکن پس از موفقیت عملاً بی‌اثر می‌شود (status دیگر pending نیست)

## 10. منابع و ارجاعات (References)
- PHP: hash_hmac — https://www.php.net/manual/function.hash-hmac.php
- PHP: hash_equals — https://www.php.net/manual/function.hash-equals.php
- PHP: JSON — https://www.php.net/manual/book.json.php
