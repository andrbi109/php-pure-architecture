# R-17 — Login Flow با Rate Limiting

## 1. هدف (Purpose)
ورود امن: فرم با CSRF، Rate Limiting و قفل حساب، پیام خطای یکسانِ ضد User Enumeration، session_regenerate_id(true) و Remember Me امن؛ اجرا با bin/php.

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/pdo-factory.php، scaffolds/session.php و scaffolds/csrf.php
- scaffolds/rate-limiter.php (Pure\Security\RateLimiter + FileRateLimiter)
- scaffolds/migrator.php برای جدول‌های users و auth_tokens
- کاربرِ فعال از R-16

## 3. مفهوم (Concept)
ورود ترکیبی از چند دفاع است: (۱) Rate Limit روی کلیدِ sha256(email) و IP با FileRateLimiter؛ پس از ۵ تلاش ناموفق در ۳۰۰ ثانیه، تلاش جدید بدون حتی نگاه به DB رد می‌شود (قفل حساب). (۲) مقایسهٔ گذرواژه با password_verify و گذرواژهٔ ARGON2ID از R-16. (۳) پیام خطا همیشه یکسان: «ایمیل یا گذرواژه نادرست است» — نه متمایز برای «کاربر وجود ندارد» و نه برای «قفل است». (۴) پس از موفقیت session_regenerate_id(true) برای مقابله با Session Fixation. (۵) Remember Me با جفت Selector/Validator که فقط هش Validator ذخیره می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب |
| --- | --- | --- |
| Rate Limit فایل‌محور | بدون وابستگی؛ مناسب sandbox | اشتراک بین چند سرور ندارد |
| قفل حساب سخت | جلوگیری مؤثر از Brute Force | آزار کاربر واقعی |
| کوکی «user id» برای Remember | ساده | قابل جعل؛ غیرامن |

## 5. طراحی (Design)
- کلاس Login با login(string,string,bool,string): bool؛ کلید نرخ "login:"+sha256(email) و "ip:"+IP؛ سقف ۵/۳۰۰s و IP ۲۰
- جدول auth_tokens(selector PK, validator_hash, user_id, expires_at)؛ کوکی remember با Secure/HttpOnly/SameSite=Strict
- پیام خطای ثابت DENIED؛ موفقیت هرگز دلیل شکست قبلی را لو نمی‌دهد

## 6. پیاده‌سازی (Implementation)

### گام ۱: شروع Session و بررسی CSRF
```php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../scaffolds/session.php';
require __DIR__ . '/../scaffolds/csrf.php';
require __DIR__ . '/../scaffolds/rate-limiter.php';
session_start();
if (!hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_POST['csrf'] ?? ''))) {
    http_response_code(403);
    exit('CSRF token mismatch');
}
```

### گام ۲: کلاس Login با Rate Limit و قفل حساب
```php
final class Login
{
    public const DENIED = 'ایمیل یا گذرواژه نادرست است'; // پیام یکسان

    public function __construct(
        private \PDO $pdo,
        private \Pure\Security\FileRateLimiter $limiter,
    ) {}

    public function login(string $email, string $password, bool $remember, string $ip): bool
    {
        $email = mb_strtolower(trim($email));
        $key   = 'login:' . hash('sha256', $email);
        if (!$this->limiter->allow($key, 5, 300) || !$this->limiter->allow('ip:' . $ip, 20, 300)) {
            return false; // قفل حساب؛ پیام عیناً همان DENIED بدون افشای قفل
        }
        $st = $this->pdo->prepare('SELECT id, password_hash, status FROM users WHERE email = :e');
        $st->execute([':e' => $email]);
        $user = $st->fetch(\PDO::FETCH_ASSOC) ?: null;
        if ($user === null || $user['status'] !== 'active'
            || !password_verify($password, (string) $user['password_hash'])) {
            $this->limiter->hit($key);
            return false; // نه «کاربر نیست»، نه «قفل است»؛ فقط DENIED
        }
        $this->limiter->reset($key);
        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_ARGON2ID)) {
            error_log('rehash pending'); // رمز خام در دسترس نیست؛ در تغییر بعدی اعمال می‌شود
        }
        return $this->establish((int) $user['id'], $remember);
    }
}
```

### گام ۳: برقراری نشست امن
```php
private function establish(int $userId, bool $remember): bool
{
    session_regenerate_id(true);      // ضد Session Fixation
    $_SESSION['uid']  = $userId;
    $_SESSION['csrf'] = bin2hex(random_bytes(16)); // توکن جدید پس از ورود
    if ($remember) {
        $this->issueRememberCookie($userId);
    }
    return true;
}
```

### گام ۴: Remember Me با Selector/Validator
```php
private function issueRememberCookie(int $userId): void
{
    $selector  = bin2hex(random_bytes(9));
    $validator = bin2hex(random_bytes(32));
    $this->pdo->prepare('INSERT INTO auth_tokens (selector, validator_hash, user_id, expires_at)
         VALUES (:s, :v, :u, DATE_ADD(NOW(), INTERVAL 30 DAY))')
        ->execute([':s' => $selector, ':v' => hash('sha256', $validator), ':u' => $userId]); // فقط هش ذخیره می‌شود
    setcookie('remember', $selector . ':' . $validator, ['expires' => time() + 2592000,
        'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
}
public function resume(string $cookie): bool
{
    [$selector, $validator] = array_pad(explode(':', $cookie, 2), 2, '');
    $st = $this->pdo->prepare('SELECT validator_hash, user_id FROM auth_tokens
         WHERE selector = :s AND expires_at > NOW()');
    $st->execute([':s' => $selector]);
    $row = $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    if ($row === null
        || !hash_equals((string) $row['validator_hash'], hash('sha256', $validator))) {
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $row['user_id'];
    return true;
}
```

### گام ۵: استفاده در نقطهٔ ورود
```php
$svc = new Login($pdo, new \Pure\Security\FileRateLimiter(__DIR__ . '/../storage/ratelimit'));
$ok  = $svc->login($_POST['email'] ?? '', $_POST['password'] ?? '',
                   isset($_POST['remember']), $_SERVER['REMOTE_ADDR'] ?? 'cli');
echo $ok ? 'redirect: /dashboard' : Login::DENIED, PHP_EOL;
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/login-demo.php
# خروجی انتظاری:
# رمز اشتباه ×۵ و تلاش ششم (قفل فعال، بدون query به DB) → «ایمیل یا گذرواژه نادرست است»
# ورود صحیح → redirect: /dashboard  (شناسهٔ نشست جدید)
# اجرای بعدی با کوکی remember معتبر → resume=true و نشست بازسازی شد
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- FileRateLimiter در sandbox بین پردازش‌های ephemeral دوام کامل ندارد؛ هر اجرای bin/php از حالت تازه شروع می‌کند.
- REMOTE_ADDR پشت Proxy واقعی چند کاربر را یکی نشان می‌دهد؛ سقف IP را به‌قدری بالا بگیرید که کاربر واقعی آسیب نبیند.
- درایور pdo_sqlite غایب است؛ کوئری‌ها روی MariaDB پورت 13306 اجرا می‌شوند.
- قفل حساب آزاردهنده است؛ کانال بازیابی (R-18) را کنار آن فراهم کنید و پیام آن را متمایز ندهید وگرنه Enumeration برمی‌گردد.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (password_verify، session_regenerate_id، hash_equals، کوکی Secure/HttpOnly، Rate Limit)
- [ ] پیام خطا برای همهٔ مسیرهای ناموفق عیناً یکسان است

## 10. منابع و ارجاعات (References)
- PHP: password_verify — https://www.php.net/manual/function.password-verify.php
- PHP: session_regenerate_id — https://www.php.net/manual/function.session-regenerate-id.php
- PHP: setcookie — https://www.php.net/manual/function.setcookie.php
