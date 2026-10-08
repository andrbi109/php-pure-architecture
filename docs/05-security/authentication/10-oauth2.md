# S-10 — OAuth2 سبک (Client و Server حداقلی)

## 1. هدف (Purpose)
پیاده‌سازی Authorization Code Flow با PKCE از دو سو بدون کتابخانه: کلاینت (درخواست مجوز و توکن) و سرور مجوز حداقلی (صدور کد و access token)؛ دفاع‌های State و PKCE S256 و exact-match روی redirect_uri.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ (`hash_hmac`، `random_bytes`)؛ نشست فعال (S-01) در هر دو نقش
- scaffolds/jwt.php برای access token، scaffolds/http-client.php برای تبادل کد، scaffolds/pdo-factory.php؛ جدول‌های `oauth_clients` و `oauth_codes`

## 3. مفهوم (Concept)
جریان: کلاینت کاربر را به `/authorize?response_type=code&client_id=…&redirect_uri=…&state=…&code_challenge=…&code_challenge_method=S256` می‌فرستد؛ پس از لاگین و موافقت، سرور با `code` به redirect_uri برمی‌گرداند؛ کلاینت در پس‌زمینه با `code_verifier` توکن می‌گیرد (`POST /token`).
- **State**: تصادفی per-request، ذخیره در نشست و مقایسه با `hash_equals` در callback → دفاع CSRF؛ redirect_uri باید **exact-match** با مقدار ثبت‌شده باشد (ضد open redirect).

## 4. تحلیل گزینه‌ها (Trade-offs)
| Flow | کاربرد | ارزیابی |
|---|---|---|
| Authorization Code + PKCE (انتخاب) | وب/موبایل | تنها flow توصیه‌شده در OAuth 2.1 |
| Implicit | منسوخ | توکن در fragment — ممنوع |
| Resource Owner Password | کلاینت کاملاً مورد‌اعتماد | ذخیره رمز کاربر در کلاینت — ممنوع |
| Client Credentials | ماشین‌به‌ماشین | بدون کاربر؛ جایگزین: S-04 |

جدول حملات و دفاع‌ها:
| حمله | بردار | دفاع در این سند |
|---|---|---|
| CSRF در callback | state جعلی | state تصادفی در نشست + hash_equals |
| سرقت authorization code | Referer/لاگ/history | TTL ۶۰s، یک‌بارمصرف، PKCE |
| Open redirect | redirect_uri دستکاری‌شده | exact-match با رکورد ثبت‌شده |
| جعل access token | دستکاری JWT | HS256 + hash_equals (S-03)، چک iss/aud |
| Clickjacking صفحه‌ی موافقت | iframe مخرب | X-Frame-Options: DENY |

## 5. طراحی (Design)
- **سرور**: `authorize()` (چک client + exact-match redirect + الزام S256 → صدور کد ۶۰ ثانیه‌ای با هش sha256) و `token()` (احراز client_secret با Argon2id، مقایسه‌ی PKCE، مصرف کد، صدور JWT با `iss=auth-server`, `aud=client_id`). **کلاینت**: `buildAuthorizeUrl()` (state و verifier در نشست) و `handleCallback()` (چک state با hash_equals، سپس تبادل کد با verifier).

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
$redirect = $_GET['redirect_uri'];                       // باز — هر مقصدی!
header('Location: ' . $redirect . '?code=' . $code);     // کد به مهاجم می‌رود؛ بدون state/PKCE و کد ابدی
```
دلیل: redirect آزاد یعنی کد به دامنه‌ی مهاجم تحویل می‌شود؛ بدون state، اتصال حساب CSRF-پذیر است؛ بدون PKCE سرقت کد (لاگ/Referer) کافی است؛ کد ابدی ارزش سرقت را بیشینه می‌کند.

✅ **کد امن — سرور مجوز:**
```php
<?php
declare(strict_types=1);
namespace App\OAuth;
use PDO;
use Pure\Auth\Jwt;
final class OAuthServer
{
    private const CODE_TTL = 60;
    public function __construct(private PDO $db, private string $jwtSecret) {}
    public function authorize(int $userId, string $clientId, string $redirectUri,
                              string $state, string $codeChallenge, string $method): string
    {
        $st = $this->db->prepare('SELECT redirect_uri FROM oauth_clients WHERE client_id = :c');
        $st->execute(['c' => $clientId]); $registered = $st->fetchColumn();
        if ($registered === false || !hash_equals($registered, $redirectUri))
            throw new \DomainException('redirect_uri mismatch');     // exact-match
        if ($method !== 'S256') throw new \DomainException('PKCE S256 required');
        $code = bin2hex(random_bytes(32));
        $this->db->prepare(
            'INSERT INTO oauth_codes (client_id, user_id, code_hash, code_challenge, expires_at, used)
             VALUES (:c,:u,:h,:cc,:e,0)'
        )->execute(['c' => $clientId, 'u' => $userId, 'h' => hash('sha256', $code),
            'cc' => $codeChallenge, 'e' => time() + self::CODE_TTL]);
        return $redirectUri . (str_contains($redirectUri, '?') ? '&' : '?')
             . 'code=' . urlencode($code) . '&state=' . urlencode($state);
    }
    public function token(string $clientId, string $clientSecret, string $code, string $verifier): array
    {
        $st = $this->db->prepare('SELECT secret_hash FROM oauth_clients WHERE client_id = :c');
        $st->execute(['c' => $clientId]); $secretHash = $st->fetchColumn();
        if ($secretHash === false || !password_verify($clientSecret, $secretHash))
            throw new \DomainException('invalid_client');
        $st = $this->db->prepare(
            'SELECT user_id, code_challenge FROM oauth_codes
             WHERE code_hash = :h AND client_id = :c AND used = 0 AND expires_at > :now'
        );
        $st->execute(['h' => hash('sha256', $code), 'c' => $clientId, 'now' => time()]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (!$row || !hash_equals($row['code_challenge'], $challenge)) {
            throw new \DomainException('invalid_grant');   // PKCE ناموفق
        }
        $this->db->prepare('UPDATE oauth_codes SET used = 1 WHERE code_hash = :h')
                 ->execute(['h' => hash('sha256', $code)]);
        // رفع M2 (نقد v1.2.0): Jwt نمونه‌ای است (encode/decode) — متد استاتیک issue وجود ندارد؛
        // این فراخوانی با API واقعی scaffolds/jwt.php بازنویسی شد (ادعای جدول ۲ نقشه‌ی رفع
        // v1.2.0 فقط نیمه‌پیاده شده بود — بلوک کلاینت اصلاح شده بود، این بلوک سرور نه).
        $jwt = new Jwt($this->jwtSecret);
        $at = $jwt->encode(['sub' => (string) $row['user_id'], 'scope' => 'basic'],
                           ttlSeconds: 900, issuer: 'auth-server', audience: $clientId);
        return ['access_token' => $at, 'token_type' => 'Bearer', 'expires_in' => 900];
    }
}
```
✅ **کد امن — کلاینت:**
```php
final class OAuthClient
{
    public function buildAuthorizeUrl(string $authEndpoint, string $clientId, string $redirectUri): string
    {
        $state    = bin2hex(random_bytes(16)); $verifier = bin2hex(random_bytes(32));
        $_SESSION['oauth_state'] = $state; $_SESSION['oauth_verifier'] = $verifier;
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return $authEndpoint . '?' . http_build_query(['response_type' => 'code',
            'client_id' => $clientId, 'redirect_uri' => $redirectUri, 'state' => $state,
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'scope' => 'basic']);
    }
    public function handleCallback(string $code, string $state, string $tokenEndpoint,
                                   string $clientId, string $clientSecret): ?string
    {
        $expected = $_SESSION['oauth_state'] ?? ''; $verifier = $_SESSION['oauth_verifier'] ?? '';
        unset($_SESSION['oauth_state'], $_SESSION['oauth_verifier']);
        if ($expected === '' || !hash_equals($expected, $state)) return null;  // ضد CSRF
        if ($verifier === '') return null;
        // HttpClient instance است و postForm ندارد — فرم توکن‌محور با post(url, opts['body']) (سند C-06)
        $client = new Pure\Http\HttpClient(timeoutSeconds: 5);
        $resp = $client->post($tokenEndpoint, [
            'headers' => ['Content-Type: application/x-www-form-urlencoded'],
            'body' => http_build_query(['grant_type' => 'authorization_code',
                'code' => $code, 'client_id' => $clientId, 'client_secret' => $clientSecret,
                'code_verifier' => $verifier]),
        ]);
        return $resp->json()['access_token'] ?? null;
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/oauth2.php — هر دو نقش در یک فرآیند شبیه‌سازی می‌شوند
$client = new App\OAuth\OAuthClient();
$url = $client->buildAuthorizeUrl('https://auth.local/authorize', 'web-app', 'https://app.local/cb');
echo $url, PHP_EOL;                                   // شامل state و code_challenge_method=S256
preg_match('/state=([^&]+)/', $url, $m); $server = new App\OAuth\OAuthServer($pdo, $secret);
$challenge = rtrim(strtr(base64_encode(hash('sha256', $_SESSION['oauth_verifier'], true)), '+/', '-_'), '=');
$cb = $server->authorize(1, 'web-app', 'https://app.local/cb', $m[1], $challenge, 'S256');
preg_match('/code=([^&]+)/', $cb, $c2); preg_match('/state=([^&]+)/', $cb, $s2);
$tok = $client->handleCallback($c2[1], $s2[1], 'https://auth.local/token', 'web-app', 'client-secret');
var_dump(is_string($tok) && (new Pure\Auth\Jwt($secret))->decode($tok, 'auth-server', 'web-app') !== []); // Jwt instance است (سند S-03)
```
خروجی انتظاری: URL مجوز حاوی `state` و `code_challenge`؛ در پایان `bool(true)` — توکن صادر و امضای آن معتبر است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- صفحه‌ی موافقت (consent) و Refresh Token پیاده نشده‌اند؛ production به هر دو نیاز دارد. state/verifier فقط تا لحظه‌ی مصرف در نشست‌اند؛ tab دوم جریان را باطل می‌کند — در UI مدیریت شود.
- client_secret در DB باید Argon2id ذخیره شود؛ متن ساده ممنوع. access token داخلی HS256 است؛ برای سرویس شخص‌ثالث RS256/JWKS لازم است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (state + hash_equals، PKCE S256، exact-match redirect، کد یک‌بارمصرف TTL کوتاه، JWT با iss/aud)
- [ ] رمز کاربری هرگز به کلاینت داده نمی‌شود (Password Grant منع)

## 10. منابع و ارجاعات (References)
- RFC 6749 (OAuth 2.0) و RFC 7636 (PKCE) — مرجع مشخصات
- OWASP OAuth Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/OAuth_2.0_Cheat_Sheet.html
