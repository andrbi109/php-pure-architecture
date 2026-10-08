# S-03 — JWT دستی

## 1. هدف (Purpose)
پیاده‌سازی JWT با HS256 بدون کتابخانه‌ی خارجی: ساخت Header/Payload/Signature، اعتبارسنجی امضا با `hash_equals`، بررسی `exp/nbf/iss/aud` و رد قطعی `alg=none`. پیاده‌سازی مرجع: `scaffolds/jwt.php` (کلاس `Pure\Auth\Jwt`).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ (توابع `hash_hmac` و `json_encode` با `JSON_THROW_ON_ERROR`)
- scaffolds/jwt.php و scaffolds/config.php
- Secret حداقل ۳۲ بایت تصادفی از `random_bytes`، نگهداری‌شده در ENV بیرون از مخزن کد

## 3. مفهوم (Concept)
JWT سه بخش base64url است: `header.payload.signature`. Header: `{"alg":"HS256","typ":"JWT"}`؛ امضا: `HMAC-SHA256(secret, header.payload)`.
نکته‌ی امنیتی حیاتی: الگوریتم باید سمت سرور **ثابت** باشد؛ مقدار `alg` از هدر هرگز به انتخاب مهاجم سپرده نمی‌شود (حمله‌ی alg confusion / alg=none که در آن مهاجم توکن بدون امضا می‌فرستد یا امضای HS256 را با کلید عمومی RS256 می‌سازد).
Claims استاندارد: `exp` (انقضا)، `nbf` (شروع اعتبار)، `iat`، `iss` (صادرکننده)، `aud` (مخاطب)، `sub`، `jti` (شناسه‌ی یکتا برای ابطال).

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب | کاربرد |
|---|---|---|---|
| Session (S-01) | ابطال فوری | حالت سمت سرور | وب کاربرمحور |
| JWT دستی HS256 (انتخاب) | بدون DB، اعتبارسنجی محلی | ابطال دشوار | API بین‌سرویسی |
| RS256 | کلید عمومی/خصوصی | نیاز به openssl؛ پیچیده‌تر | چند مصرف‌کننده |
انتخاب HS256؛ عذر: برای تک‌سرویس بدون وابستگی کافی و امن است؛ ابطال با عمر کوتاه (≤۱۵ دقیقه) + بلک‌لیست `jti`.

## 5. طراحی (Design)
- `issue(claims, secret, ttl, iss, aud)` → افزودن خودکار `iat/nbf/exp/jti` و امضا.
- `verify(token, secret, iss, aud)` → چک ترتیبی: ساختار سه‌بخشی → `alg === 'HS256'` → امضا با `hash_equals` → `exp/nbf/iss/aud`.
- امضا: `hash_hmac('sha256', $input, $secret, true)` سپس base64url بدون padding.
- `jti` با `bin2hex(random_bytes(16))` برای قابلیت بلک‌لیست.
- هر خطا فقط `null` برمی‌گرداند — بدون پیام افشاگر.

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
$p = explode('.', $jwt);
$hdr = json_decode(base64_decode($p[0]), true);
$payload = json_decode(base64_decode($p[1]), true);
$expected = hash_hmac($hdr['alg'] ?? 'none', "$p[0].$p[1]", $secret); // alg از مهاجم!
if ($hdr['alg'] === 'none') { /* امضا اصلاً چک نمی‌شود */ }
if ($payload['exp'] < time()) { /* فقط exp؛ nbf/iss/aud نادیده */ }
if ($sig == $expected) { /* == زمان‌متغیر */ }
```
دلیل: اعتماد به `alg` هدر یعنی مهاجم با `none` امضا را حذف می‌کند؛ نبود `hash_equals` ضعف زمانی؛ base64 بدون strict؛ نادیده‌گرفتن `nbf` توکن آینده‌ساز را می‌پذیرد.

✅ **کد امن — پیاده‌سازی آموزشی مستقل (رفع M3 — نقد v1.2.0):**

> ⚠️ **شفافیت درباره‌ی این بلوک:** در v1.1.0 این بلوک با عنوان «خلاصه‌ی scaffolds/jwt.php» معرفی شده بود در حالی که کلاسی با همان FQCN واقعی (`Pure\Auth\Jwt`) ولی API متفاوت (استاتیک `issue/verify` به‌جای نمونه‌ای `encode/decode`) تعریف می‌کرد — یعنی «سایه‌ی FQCN»: خواننده‌ای که هر دو را کپی می‌کرد با `Cannot declare class` یا فراخوانی متد ناموجود می‌مرد. اکنون کلاس آموزشی به `JwtLesson` تغییر نام داده است و «پیاده‌سازی آموزشی مستقل» است، نه خلاصه‌ی scaffold. برای کد تولیدی از **scaffolds/jwt.php** (نمونه‌ای: `encode/decode`) استفاده کنید؛ چک سایه‌ی FQCN در درگاه ۵ (`tests/docs-api-check.php`) دیگر اجازه‌ی بازتعریف واگرا نمی‌دهد.

```php
<?php
declare(strict_types=1);
namespace Pure\Auth; // فضای نام scaffold؛ اما نام کلاس متفاوت است تا سایه‌ی FQCN رخ ندهد

final class JwtLesson
{
    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function b64d(string $s): string
    {
        $pad = strlen($s) % 4;
        if ($pad) $s .= str_repeat('=', 4 - $pad);
        return base64_decode(strtr($s, '-_', '+/'), true)          // strict!
            ?: throw new \InvalidArgumentException('bad base64url');
    }

    private static function sign(string $input, string $secret): string
    {
        return self::b64(hash_hmac('sha256', $input, $secret, true));
    }

    public static function issue(array $claims, string $secret, int $ttl = 900,
        string $iss = 'pure-app', string $aud = 'pure-api'): string
    {
        $now = time();
        $claims += ['iss' => $iss, 'aud' => $aud, 'iat' => $now,
                    'nbf' => $now, 'exp' => $now + $ttl,
                    'jti' => bin2hex(random_bytes(16))];
        $h = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $b = self::b64(json_encode($claims, JSON_THROW_ON_ERROR));
        return "$h.$b." . self::sign("$h.$b", $secret);
    }

    public static function verify(string $token, string $secret,
        string $iss = 'pure-app', string $aud = 'pure-api'): ?array
    {
        $p = explode('.', $token);
        if (count($p) !== 3) return null;
        [$h, $b, $s] = $p;
        $hdr = json_decode(self::b64d($h), true, 4, JSON_THROW_ON_ERROR);
        // دفاع حیاتی: alg باید دقیقاً HS256 باشد؛ none/RS256/هر چیز دیگر → رد
        if (($hdr['alg'] ?? '') !== 'HS256' || ($hdr['typ'] ?? '') !== 'JWT') return null;
        if (!hash_equals(self::sign("$h.$b", $secret), $s)) return null; // مقایسه‌ی زمان‌ثابت
        $c = json_decode(self::b64d($b), true, 16, JSON_THROW_ON_ERROR);
        $now = time();
        if (!is_int($c['exp'] ?? null) || $now >= $c['exp']) return null;
        if (!is_int($c['nbf'] ?? null) || $now < $c['nbf']) return null;
        if (($c['iss'] ?? '') !== $iss || ($c['aud'] ?? '') !== $aud) return null;
        return $c;
    }
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/jwt.php
$secret = bin2hex(random_bytes(32)); // در production: Config::env('APP_SECRET')
$tok = Pure\Auth\JwtLesson::issue(['sub' => '42', 'role' => 'admin'], $secret); // کلاس آموزشی همین سند
var_dump(Pure\Auth\JwtLesson::verify($tok, $secret) !== null);         // bool(true)
var_dump(Pure\Auth\JwtLesson::verify($tok . 'x', $secret) === null);   // bool(true) امضای خراب
// حمله‌ی alg=none: هدر {"alg":"none","typ":"JWT"} بدون امضا
$none = 'eyJhbGciOiJub25lIiwidHlwIjoiSldUIn0.' . explode('.', $tok)[1] . '.';
var_dump(Pure\Auth\JwtLesson::verify($none, $secret) === null);        // bool(true) رد شد
// --- scaffold واقعی برای کد تولیدی (رفع M3: API نمونه‌ای encode/decode) ---
$jwt = new Pure\Auth\Jwt($secret);                                    // scaffolds/jwt.php
$prod = $jwt->encode(['sub' => '42', 'role' => 'admin'], 900, 'pure-app', 'pure-api');
var_dump($jwt->decode($prod, 'pure-app', 'pure-api') !== []);          // bool(true)
var_dump((new Pure\Auth\Jwt($secret))->decode($tok) !== []);           // bool(true) — فرمت JWT یکی است؛ آنچه متفاوت است API دو کلاس است
```
خروجی انتظاری: چهار `bool(true)` — توکن سالم پذیرفته، امضای دستکاری‌شده رد، `alg=none` رد، و decode دوگانه (تولیدی با scaffold + آموزشی با scaffold) موفق.

> یادداشت (رفع M3): دو API به‌عمد مستقل‌اند (استاتیک آموزشی در برابر نمونه‌ای scaffold) اما هر دو توکن JWT استاندارد HS256 تولید می‌کنند؛ به همین دلیل توکن کلاس آموزشی با scaffold واقعی هم decode می‌شود. خطر نسخه‌ی قبلی، ناسازگاری فرمت نبود — تعریف هم‌نام کلاس (`Cannot declare class Pure\Auth\Jwt`) و فراخوانی متدی بود که در scaffold واقعی وجود ندارد (`Call to undefined method`).

## 8. محدودیت‌ها و هشدارها (Limitations)
- Secret باید ≥۳۲ بایت تصادفی و از ENV خوانده شود؛ literal در کد ممنوع.
- ابطال توکن صادرشده ممکن نیست مگر با بلک‌لیست `jti` یا عمر کوتاه + Refresh Token.
- Payload رمزنگاری‌شده نیست (Base64 فقط encoding است) — هیچ داده‌ی محرمانه در آن نگذارید.
- ترکیب HS256/RS256 در یک endpoint ممنوع (key confusion)؛ این پیاده‌سازی فقط HS256 می‌پذیرد.
- توکن در هدر می‌آید نه URL؛ در localStorage با XSS قابل سرقت است — برای وب از Session استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (hash_equals، رد alg≠HS256، بررسی exp/nbf/iss/aud، random_bytes برای jti)
- [ ] Secret از Config/ENV خوانده می‌شود و در کد literal نیست

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-hmac.php
- RFC 7519 — JSON Web Token (مرجع مشخصات)
- OWASP JWT Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/JSON_Web_Token_for_Java_Cheat_Sheet.html
