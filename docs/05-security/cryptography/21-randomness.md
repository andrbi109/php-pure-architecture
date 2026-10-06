# S-21 — Randomness

## 1. هدف (Purpose)
استفاده‌ی انحصاری از منابع تصادف رمزنگارانه‌ی PHP (`random_bytes` و `random_int`) برای توکن، Nonce و OTP — و حذف کامل `rand`، `mt_rand` و `uniqid` از مسیرهای امنیتی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 7.0+ (توابع random_* در هسته؛ PHP 8.x توصیه‌شده)
- آشنایی با مفهوم CSPRNG و حجم انتروپی
- scaffolds/crypto.php::randomToken به‌عنوان پیاده‌سازی مرجع
- scaffolds/session.php و scaffolds/csrf.php که مصرف‌کننده‌ی توکن‌اند

## 3. مفهوم (Concept)
توکن‌های امنیتی (session id، CSRF، reset password، OTP) فقط زمانی قابل حدس نیستند که از CSPRNG سیستم‌عامل (/dev/urandom، getrandom) تولید شوند. `random_bytes(n)` دقیقاً n بایت این منبع را می‌دهد و در نبود انتروپی کافی، به‌جای سکوت، Exception می‌اندازد (fail-fast). `random_int(min, max)` عدد صحیح با توزیع یکنواخت بدون بایاس modulo می‌دهد — برای OTP و انتخاب تصادفی رکورد. برعکس، `rand`/`mt_rand` وضعیت داخلی قابل‌حدس دارند، `uniqid` صرفاً بر پایه‌ی زمان است و `str_shuffle` بایاس توزیع دارد؛ هیچ‌کدام در مسیر امنیتی مجاز نیستند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| ابزار | منبع | حدس‌پذیری | کاربرد مجاز | وضعیت |
|---|---|---|---|---|
| random_bytes(n) | OS CSPRNG | عملاً نشدنی | token/nonce/key | ✅ انتخاب‌شده |
| random_int(min,max) | OS CSPRNG | عملاً نشدنی | OTP، انتخاب تصادفی | ✅ انتخاب‌شده |
| bin2hex(base64 of random_bytes) | — | — | نمایش متنی توکن | ✅ wrapper |
| mt_rand / rand | Mersenne Twister | حدس‌پذیر با چند خروجی | فقط شبیه‌سازی/بازی | ❌ امنیت ممنوع |
| uniqid('', true) | زمان میکروثانیه | کاملاً قابل پیش‌بینی | نام فایل موقت | ❌ امنیت ممنوع |
| str_shuffle($alphabet) | mt_rand داخلی | بایاس‌دار | — | ❌ امنیت ممنوع |

مقایسه با جایگزین: تولید آلفانومریک دستی با `mt_rand` ساده‌تر به‌نظر می‌رسد اما فضای کلیدی مؤثر آن چند بیت است؛ `random_bytes(32)` همان ۲۵۶ بیت انتروپی کامل را می‌دهد و فقط نیاز به encoding متنی دارد.

## 5. طراحی (Design)
- `Token::bytes(n)`، `Token::hex(n)`، `Token::urlSafe(n)` و `Token::numeric($digits)` برای OTP
- نقطه‌ی واحد تولید: هر کدی که به تصادف امنیتی نیاز دارد از همین کلاس عبور کند تا grep/audit ساده شود
- طول پیش‌فرض: ۳۲ بایت (۲۵۶ بیت) برای توکن‌های یک‌بارمصرف؛ OTP شش‌رقمی با `random_int`
- encoding: hex یا base64url برای انتقال؛ هیچ encodingی انتروپی اضافه نمی‌کند
- fail-fast: Exception از random_* به‌عنوان رفتار درست پذیرفته شود؛ fallback ساختگی ممنوع

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Security;

final class Token {
    /** n بایت خام — برای کلید و nonce */
    public static function bytes(int $n = 32): string {
        if ($n < 16) { throw new \InvalidArgumentException('min 16 bytes for security tokens'); }
        return random_bytes($n); // در کمبود انتروپی: Exception (رفتار درست)
    }
    public static function hex(int $n = 32): string { return bin2hex(self::bytes($n)); }
    public static function urlSafe(int $n = 32): string {
        return rtrim(strtr(base64_encode(self::bytes($n)), '+/', '-_'), '=');
    }
    /** OTP عددی با طول ثابت — بدون بایاس modulo */
    public static function numeric(int $digits = 6): string {
        $max = 10 ** $digits - 1;
        return str_pad((string) random_int(0, $max), $digits, '0', STR_PAD_LEFT);
    }
    /** انتخاب تصادفی امن از آرایه */
    public static function pick(array $items): mixed {
        return $items[random_int(0, count($items) - 1)];
    }
}
```

❌ **ناامن:**
```php
$token = md5(uniqid(mt_rand(), true));       // توکن reset password
$otp   = (string) rand(100000, 999999);      // OTP
```
دلیل: uniqid بر پایه‌ی زمان است، mt_rand با چند خروجی seed معکوس می‌شود و md5 هم چیزی به انتروپی اضافه نمی‌کند — کل فضای حدس عملاً چند ثانیه است.

✅ **امن:**
```php
$token = bin2hex(random_bytes(32));          // 256 بیت انتروپی واقعی
$otp   = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
```
دلیل: خروجی مستقیم CSPRNG سیستم‌عامل با فضای کلیدی کامل و توزیع یکنواخت بدون بایاس.

## 7. مثال استفاده (Usage)
کد بخش ۶ را در `src/Pure/Security/Token.php` ذخیره کنید:

```bash
bin/php -r '
require "src/Pure/Security/Token.php";
echo \Pure\Security\Token::hex(32), PHP_EOL;
echo \Pure\Security\Token::urlSafe(32), PHP_EOL;
echo \Pure\Security\Token::numeric(6), PHP_EOL;
var_dump(strlen(\Pure\Security\Token::bytes(32)));
var_dump(in_array(\Pure\Security\Token::pick(["a","b","c"]), ["a","b","c"], true));
'
```

خروجی انتظاری (مقادیر تصادفی؛ فقط الگو):
```
3f9c1d2e...(64 کاراکتر hex)
tR9_xQm2...(43 کاراکتر base64url)
047259
int(32)
bool(true)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- random_* روی بعضی محیط‌های کانتینری در شروع سرد ممکن است کند باشد؛ انتروپی مصنوعی جاگزین نکنید.
- hex طول را دوبرابر و base64url حدود 1.33x می‌کند؛ در طول ستون DB لحاظ شود.
- OTP عددی کوتاه (۶ رقم) باید با محدودیت نرخ (RateLimiter، سند C-50) و انقضا همراه شود.
- token پس از مصرف باید invalidate شود؛ توکن بدون انقضا/تک‌مصرف ناقص است.
- تصادف امنیتی و تصادف آماری متفاوت‌اند؛ برای shuffle نمایشی mt_rand آزاد است اما هرگز در Token.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] `grep -r "mt_rand\|uniqid" src/` هیچ نتیجه‌ای در مسیر امنیتی ندارد
- [ ] تمام توکن‌های ذخیره‌شده در DB هش می‌شوند (hash فقط، سند S-19)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.random-bytes.php
- https://www.php.net/manual/en/function.random-int.php
- https://cheatsheetseries.owasp.org/cheatsheets/Insecure_Direct_Object_Reference_Prevention_Cheat_Sheet.html
