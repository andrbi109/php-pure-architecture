# R-03 — API با JWT دستی

## 1. هدف (Purpose)
پیاده‌سازی کامل JWT با الگوریتم HS256 بدون کتابخانه خارجی: ساخت توکن امضاشده، اعتبارسنجی امن، Refresh Token چرخشی و یک Middleware احراز هویت برای API خالص PHP.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با hash و pdo؛ scaffoldها: `autoloader.php`، `request.php`، `response.php`، `router.php`، `pdo-factory.php`، `rate-limiter.php`.
- کلید امضا ≥ ۳۲ بایت تولیدشده با `random_bytes` و نگهداری در متغیر محیطی؛ جداول `refresh_tokens(user_id, token_hash, expires_at)` و کاربران با هش ARGON2ID.

## 3. مفهوم (Concept)
JWT سه بخش Base64Url جدا شده با نقطه است: Header، Payload (Claims مثل exp/iat/iss/jti) و Signature؛ امضا = `hash_hmac('sha256', "$h.$p", $key)`. مقایسه امضا فقط با `hash_equals` انجام می‌شود تا حمله زمان‌محور ناممکن شود و مقدار `alg` در Header هرگز برای تصمیم‌گیری خوانده نمی‌شود. Access Token کوتاه‌عمر (۱۵ دقیقه) و Refresh Token چرخشی (فقط هش آن در DB) جدا نگه داشته می‌شوند؛ استفاده مجدد از Refresh قدیمی آن را باطل می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | انتخاب |
| --- | --- | --- | --- |
| HS256 دستی | صفر وابستگی؛ کنترل کامل | مسئولیت امنیت با شماست | ✅ |
| RS256 دستی | کلید عمومی/خصوصی جدا | پیچیدگی کلید بدون نیاز واقعی | ❌ |
| کتابخانه firebase/jwt | تست‌شده و کامل | نقض سیاست صفر-وابستگی | ❌ |
| Session سنتی برای API | ساده | Stateful و ضد مقیاس‌پذیری | ❌ |

## 5. طراحی (Design)
جریان: `POST /login → Access(15m) + Refresh(30d)؛ GET /me + Bearer → AuthMiddleware → Action؛ POST /refresh → چرخش Refresh با رد استفاده مجدد`. ساختار: `app/auth/B64.php`، `app/auth/Jwt.php`، `app/auth/AuthMiddleware.php`، `app/auth/RefreshTokens.php`، `app/routes-auth.php` و `app/public/index.php`.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — Base64Url، ساخت توکن و اعتبارسنجی امن
```php
<?php declare(strict_types=1); // app/auth/B64.php
final class B64
{
    public static function encode(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    public static function decode(string $s): string|false
    {
        $pad = (4 - strlen($s) % 4) % 4;
        return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', $pad), true);
    }
}
```
```php
<?php declare(strict_types=1); // app/auth/Jwt.php
final class Jwt
{
    public function __construct(private string $key, private string $iss = 'pure.api') {}
    public function issue(array $claims, int $ttl = 900): string
    {
        $h   = B64::encode((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $now = time();
        $p   = B64::encode((string) json_encode(array_merge($claims, [
            'iss' => $this->iss, 'iat' => $now, 'exp' => $now + $ttl, 'jti' => B64::encode(random_bytes(12)),
        ]), JSON_UNESCAPED_UNICODE));
        return "$h.$p." . B64::encode(hash_hmac('sha256', "$h.$p", $this->key, true));
    }
    public function verify(string $token): ?array
    {
        if (count($parts = explode('.', $token)) !== 3) return null;
        [$h, $p, $s] = $parts;
        if (!hash_equals(B64::encode(hash_hmac('sha256', "$h.$p", $this->key, true)), $s)) return null;
        $claims = json_decode((string) B64::decode($p), true);
        if (!is_array($claims) || ($claims['exp'] ?? 0) < time() || ($claims['iss'] ?? '') !== $this->iss) return null;
        return $claims;
    }
}
```

### گام ۲ — Middleware احراز هویت و Refresh Token چرخشی
```php
<?php declare(strict_types=1); // app/auth/AuthMiddleware.php
final class AuthMiddleware
{
    public function __construct(private Jwt $jwt, private Pure\Http\Request $req) {}
    public function handle(callable $next): Pure\Http\Response
    {
        $auth = $this->req->header('Authorization');
        if ($auth === null || !str_starts_with($auth, 'Bearer ')) return Pure\Http\Response::json(['error' => 'unauthorized', 'code' => 'R03-401'], 401);
        $claims = $this->jwt->verify(substr($auth, 7));
        if ($claims === null) return Pure\Http\Response::json(['error' => 'invalid_token', 'code' => 'R03-401T'], 401);
        return $next($claims);
    }
}
```
```php
<?php declare(strict_types=1); // app/auth/RefreshTokens.php
final class RefreshTokens
{
    public function __construct(private \PDO $pdo) {}
    public function issue(int $userId): string
    {
        $raw = bin2hex(random_bytes(32));                 // فقط هش ذخیره می‌شود
        $this->pdo->prepare('INSERT INTO refresh_tokens (user_id, token_hash, expires_at)
             VALUES (:u, :h, DATE_ADD(NOW(), INTERVAL 30 DAY))')->execute(['u' => $userId, 'h' => hash('sha256', $raw)]);
        return $raw;
    }
    public function rotate(int $userId, string $raw): ?string
    {
        $st = $this->pdo->prepare('DELETE FROM refresh_tokens WHERE user_id = :u AND token_hash = :h');
        $st->execute(['u' => $userId, 'h' => hash('sha256', $raw)]);
        return $st->rowCount() === 1 ? $this->issue($userId) : null; // ضد استفاده مجدد
    }
}
```

### گام ۳ — Endpointهای ورود، نوسازی و محافظت‌شده
```php
<?php declare(strict_types=1); // app/routes-auth.php
$router->post('/api/v1/login', function () use ($req, $pdo, $jwt, $refresh): Pure\Http\Response {
    $b  = $req->json();
    $st = $pdo->prepare('SELECT id, password_hash FROM users WHERE email = :e LIMIT 1');
    $st->execute(['e' => (string) ($b['email'] ?? '')]);
    $u = $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    if ($u === null || !password_verify((string) ($b['password'] ?? ''), $u['password_hash'])) {
        return Pure\Http\Response::json(['error' => 'bad_credentials'], 401);
    }
    return Pure\Http\Response::json(['access_token' => $jwt->issue(['sub' => (string) $u['id']]), 'refresh_token' => $refresh->issue((int) $u['id'])]);
});
$router->post('/api/v1/refresh', function () use ($req, $jwt, $refresh): Pure\Http\Response {
    $b   = $req->json();
    $new = $refresh->rotate((int) ($b['user_id'] ?? 0), (string) ($b['refresh_token'] ?? ''));
    return $new === null
        ? Pure\Http\Response::json(['error' => 'refresh_reused_or_invalid'], 401)
        : Pure\Http\Response::json(['access_token' => $jwt->issue(['sub' => (string) $b['user_id']]), 'refresh_token' => $new]);
});
```
```php
<?php declare(strict_types=1); // app/public/index.php
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../routes-auth.php';
$req = Pure\Http\Request::fromGlobals(); // ساخت از سوپرگلوبال‌ها
$router->get('/api/v1/me', fn(): Pure\Http\Response => (new AuthMiddleware($jwt, $req))->handle(
    fn(array $c): Pure\Http\Response => Pure\Http\Response::json(['data' => ['id' => $c['sub']]])));
try { $router->dispatch($req)->send(); }
catch (Throwable) { Pure\Http\Response::json(['error' => 'internal_error'], 500)->send(); }
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t app/public
curl -X POST localhost:8080/api/v1/login -d '{"email":"a@b.c","password":"secret123"}'
curl localhost:8080/api/v1/me -H "Authorization: Bearer <توکن>"
```
خروجی انتظاری ورود: `{"access_token":"eyJhbGciOiJIUzI1NiJ9.…","refresh_token":"8f3c…"}`؛ توکن دستکاری‌شده یا منقضی → 401 با `invalid_token`؛ استفاده مجدد از Refresh → `refresh_reused_or_invalid`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- فقط HS256؛ انتخاب الگوریتم توسط مهاجم (حمله `alg:none`) حذف شده چون امضا همیشه HMAC ثابت است.
- `pdo_sqlite` غایب است؛ از کلاس SQLite3 یا MariaDB کاربر-فضا روی پورت 13306 استفاده کنید.
- `php -S` تک‌نخی است؛ محدودیت نرخ روی /login با RateLimiter فعال شود.
- پردازش‌ها ephemeral هستند؛ کلید امضا از محیط خوانده شود نه فایل موقت.
- تست بیرونی فقط با تونل موقت؛ Refresh فقط در Body ارسال شود نه URL؛ اجرا فقط با bin/php.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (hash_equals، random_bytes، password_verify روی ARGON2ID، exp/iss/jti)
- [ ] چرخش Refresh با رد استفاده مجدد و هیچ Secretی در URL/لاگ نیست

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-hmac.php
- https://www.php.net/manual/en/function.hash-equals.php
- https://www.php.net/manual/en/function.base64-encode.php
