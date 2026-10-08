# R-39 — SSO حداقلی
## 1. هدف (Purpose)
پیاده‌سازی کلاینت OAuth2 حداقلی برای ورود یکتا (SSO): ساخت URL احراز با State و PKCE، مدیریت امن Callback، تبادل Code با Token و نگه‌داری توکن در session سمت سرور.
## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای تمام اسکریپت‌ها با `bin/php`
- scaffolds: `http-client.php`، `session.php`، `config.php`
- یک Identity Provider در دسترس؛ در sandbox تبادل توکن با stub شبیه‌سازی می‌شود
## 3. مفهوم (Concept)
در Authorization Code + PKCE کلاینت یک `code_verifier` تصادفی با `random_bytes` می‌سازد و چالش `S256(base64url(verifier))` را در URL احراز می‌فرستد؛ به‌همراه `state` تصادفی که در Callback با `hash_equals` مقایسه می‌شود (ضد CSRF). چون verifier هرگز به URL نمی‌رود، رهگیری کد برای مهاجم بی‌فایده است.
## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| Authorization Code + PKCE | استاندارد امن فعلی | کمی پیچیده‌تر |
| Implicit Flow | سادگی ظاهری | منسوخ؛ توکن در URL |
| Client Credentials | بدون کاربر | فقط machine-to-machine |
## 5. طراحی (Design)
- `Pkce::verifier()` با random_bytes(32) و `challenge()` با base64url(sha256)
- `OAuth2Client::start()`: ذخیره state/verifier در session و برگرداندن URL احراز
- `handleCallback()`: مقایسه state با hash_equals؛ تبادل code با callable که http-client scaffold را صدا می‌زند
## 6. پیاده‌سازی (Implementation)

### گام ۱: PKCE
```php
<?php
declare(strict_types=1);
// src/Sso/Pkce.php
namespace App\Sso;
final class Pkce
{
    public static function verifier(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
```
### گام ۲: کلاینت OAuth2
```php
<?php
declare(strict_types=1);
// src/Sso/OAuth2Client.php
namespace App\Sso;
final class OAuth2Client
{
    public function __construct(private string $clientId, private string $authorizeUrl, private string $tokenUrl, private string $redirectUri) {}
    public function start(array &$session): string
    {
        $state = bin2hex(random_bytes(16));
        $verifier = Pkce::verifier();
        $session['oauth2_state'] = $state; $session['oauth2_verifier'] = $verifier;
        $q = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'state' => $state,
            'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
        ]);
        return $this->authorizeUrl . '?' . $q;
    }
    /** @return array{access_token: string, token_type: string}|null */
    public function handleCallback(string $code, string $state, array $session, callable $httpPost): ?array
    {
        if ($code === '' || !isset($session['oauth2_state']) || !hash_equals($session['oauth2_state'], $state)) {
            return null; // state نامعتبر — احتمال CSRF
        }
        return $httpPost($this->tokenUrl, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
            'client_id' => $this->clientId,
            'code_verifier' => $session['oauth2_verifier'] ?? '',
        ]);
    }
}
```
### گام ۳: ورود و Callback
```php
<?php
declare(strict_types=1);
// ===== public/sso/login.php =====
require __DIR__ . '/../../scaffolds/session.php';
require __DIR__ . '/../../src/Sso/Pkce.php';
require __DIR__ . '/../../src/Sso/OAuth2Client.php';
use App\Sso\OAuth2Client;
session_start();
$client = new OAuth2Client('my-client-id', 'https://idp.example.com/authorize',
    'https://idp.example.com/token', 'http://127.0.0.1:8080/sso/callback.php');
header('Location: ' . $client->start($_SESSION));
exit;
// ===== public/sso/callback.php — فایل جدا =====
require __DIR__ . '/../../scaffolds/session.php';
require __DIR__ . '/../../src/Sso/Pkce.php';
require __DIR__ . '/../../src/Sso/OAuth2Client.php';
session_start();
$client = new OAuth2Client('my-client-id', 'https://idp.example.com/authorize',
    'https://idp.example.com/token', 'http://127.0.0.1:8080/sso/callback.php');
// در Adapter واقعی به‌جای stub از scaffolds/http-client.php استفاده می‌شود
$tokens = $client->handleCallback($_GET['code'] ?? '', $_GET['state'] ?? '', $_SESSION,
    fn (string $url, array $fields) => ['access_token' => 'demo-token', 'token_type' => 'bearer']);
if ($tokens === null) {
    http_response_code(400); echo 'state نامعتبر'; exit;
}
$_SESSION['access_token'] = $tokens['access_token'];
echo 'ورود موفق: ' . htmlspecialchars('کاربر SSO', ENT_QUOTES, 'UTF-8');
```
### گام ۴: تست PKCE و state
```php
<?php
declare(strict_types=1);
// tests/sso_test.php — اجرا با bin/php
require __DIR__ . '/../src/Sso/Pkce.php';
require __DIR__ . '/../src/Sso/OAuth2Client.php';
use App\Sso\OAuth2Client;
use App\Sso\Pkce;
$v = Pkce::verifier();
assert(preg_match('/^[A-Za-z0-9_-]{43}$/', $v) === 1);
assert(strlen(Pkce::challenge($v)) === 43);
$session = [];
$client = new OAuth2Client('cid', 'https://idp/authorize', 'https://idp/token', 'http://127.0.0.1/cb');
$url = $client->start($session);
assert(str_contains($url, 'state=') && str_contains($url, 'code_challenge='));
assert(!str_contains($url, $session['oauth2_verifier'])); // verifier هرگز در URL نیست
$state = $session['oauth2_state'];
assert($client->handleCallback('x', 'wrong-state', $session, fn () => null) === null);
assert($client->handleCallback('x', $state, $session,
    fn () => ['access_token' => 't', 'token_type' => 'b']) !== null);
echo "OK\n";
```
## 7. مثال استفاده (Usage)
```bash
bin/php tests/sso_test.php
bin/php -S 127.0.0.1:8080 -t public
# مرورگر: http://127.0.0.1:8080/sso/login.php → redirect به IDP → callback.php
```
خروجی انتظاری تست:
```
OK
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- در sandbox هیچ IDP واقعی در دسترس نیست؛ تبادل توکن با stub انجام می‌شود و Adapter واقعی باید http-client scaffold با HTTPS را صدا بزند.
- `pdo_sqlite` غایب است؛ اگر توکن‌ها را پایدار ذخیره می‌کنید از SQLite3 یا MariaDB (پورت 13306) با رمزنگاری (crypto.php) استفاده کنید.
- `php -S` تک‌نخی است؛ فقط یک redirect URI محلی برای تست در نظر بگیرید.
- state و verifier فقط در session سمت سرور می‌مانند و هرگز به URL یا لاگ نمی‌روند.
- refresh token را مثل رمز رفتار کنید؛ نمایش توکن در صفحه ممنوع است.
- نام کاربر یا هر داده IDP همیشه با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` رندر می‌شود.
## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes برای state/verifier، hash_equals روی state، PKCE S256)
- [ ] state نامعتبر به پاسخ 400 منجر می‌شود
- [ ] verifier در URL احراز ظاهر نمی‌شود
## 10. منابع و ارجاعات (References)
- php.net — `hash`: https://www.php.net/manual/en/function.hash.php
- php.net — `hash_equals`: https://www.php.net/manual/en/function.hash-equals.php
- php.net — `http_build_query`: https://www.php.net/manual/en/function.http-build-query.php
