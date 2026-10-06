# S-34 — Timing Attacks

> پوشه‌ی حملات امنیتی · سطح خطر: بالا (High) · OWASP A02:2021 — Cryptographic Failures

## 1. هدف (Purpose)
حذف «کانال جانبی زمان» از مقایسه‌ی اسرار: توکن CSRF، کلید API، امضای HMAC و هش‌های اعتبارسنجی نباید بسته به تعداد بایت‌های درست، زمان پاسخ متفاوت بدهند. خط پایه: مقایسه‌ی اسرار فقط با `hash_equals` و تولید توکن‌ها با `random_bytes` با طول ثابت.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولدها: `scaffolds/crypto.php` (`Pure\Security\Crypto::randomToken/hmacSign/hmacVerify`) و `scaffolds/rate-limiter.php` (`Pure\Security\RateLimiter`).
- خط پایه‌ی ذخیره‌ی اسرار: هش (`password_hash` برای رمز — سند S-35)، هیچ نگهداشتِ plaintext.
- آشنایی با سند S-12 (توکن‌ها و Session).

## 3. مفهوم (Concept)
مقایسه‌ی رشته‌ای معمولی (`===`/`strcmp`) در اولین بایت متفاوت بلافاصله برمی‌گردد. مهاجم با ارسال هزاران توکن حدسی و اندازه‌گیری زمان پاسخ می‌تواند بایت‌به‌بایت مقدار توکن را بازیابی کند. توابع مقایسه‌ی زمان-ثابت (`hash_equals`) همه‌ی بایت‌ها را همیشه پردازش می‌کنند، پس زمان مستقل از نتیجه است.
- خطر دوم: مقایسه‌ی loosened `==` در PHP بین رشته‌ها/اعداد علمی (`'1e3' == '1000'`) می‌تواند هم‌ارزی جعلی بسازد — مقایسه‌ی اسرار همیشه strict و hash-محور.
- طول توکن ثابت است (مثلاً ۶۴ کاراکتر hex از `random_bytes(32)`) تا حتی اندازه‌ی پاسخ/زمانِ length-aware نشتی ندهد؛ `hash_equals` در طول نامساوی فوراً false می‌دهد که نشتیِ صرفاً «طول» است و با طول ثابت ناچیز می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مقاومت زمانی | دقت | وضعیت |
|---|---|---|---|
| `hash_equals($a, $b)` | زمان-ثابت | امن | ✅ خط پایه برای همه‌ی اسرار |
| `===` روی توکن | نشتی زمانی | ناامن برای اسرار | ❌ |
| `==` روی توکن | نشتی زمانی + هم‌ارزی جعلی | ناامن | ❌ ممنوع |
| رمزنگاری/پوشش زمان با `usleep` تصادفی | مبهم | پیچیدگی + حس کاذب امنیت | ❌ دفاع اصلی نیست |
| `Crypto::hmacVerify` (داخلی hash_equals) | زمان-ثابت | امن + امضاشده | ✅ برای blobهای امضاشده |

مقایسه با جایگزین: افزودن تأخیر تصادفی، توزیع زمان را پنهان می‌کند اما تحلیل آماری روی دنباله‌ی نمونه‌ها باز هم کار می‌کند؛ حذف ریاضیِ نشتی (زمان-ثابت) قطعی است و کد ساده‌تری دارد.

## 5. طراحی (Design)
جدول نقاط حساس مقایسه و قاعده‌ی هرکدام:

| نقطه‌ی حساس | داده‌ی مقایسه‌شونده | قاعده |
|---|---|---|
| توکن CSRF در فرم | session token ↔ form field | `hash_equals` |
| کلید/توکن API | hash ذخیره‌شده ↔ ارائه‌شده | `hash_equals` + RateLimiter |
| امضای webhook | `hash_hmac` محاسبه‌شده ↔ هدر X-Signature | `hash_equals` |
| توکن reset رمز | `hash('sha256')` ذخیره ↔ مقدار link | `hash_equals` + یک‌بارمصرف |
| remember-me cookie | selector + validator hash | `hash_equals` |
| session id در URL (ممنوع) | — | حذف کامل الگو |

قواعد تولید: توکن فقط از `random_bytes` (`Crypto::randomToken(32)` → hex طول ثابت ۶۴)؛ هیچ توکن قابل‌حدس (زمان‌محور، شمارنده) نیست.

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — مقایسه‌ی زودبرگشت توکن کاربر
$given = (string)($_GET['token'] ?? '');
if ($given === $storedApiKey) { serve(); }
// دلیل خطر: بایت اولِ درست پاسخ را «کمی» سریع‌تر می‌کند؛ با آمار روی
// هزاران درخواست، مقدار توکن بایت‌به‌بایت بیرون کشیده می‌شود.
```

```php
// ✅ امن — مقایسه‌ی زمان-ثابت + توکن طول‌ثابت + محدودسازی نرخ
use Pure\Security\Crypto;
use Pure\Security\RateLimiter;

function checkApiKey(string $given, string $storedHash, RateLimiter $rl, string $ip): bool
{
    // tooManyAttempts خودِ تلاش را هم ثبت می‌کند (check-and-record اتمی)
    if ($rl->tooManyAttempts(RateLimiter::key('apikey', $ip))) { return false; }
    return hash_equals($storedHash, hash('sha256', $given)); // زمان مستقل از بایت‌های درست
}
$token = Crypto::randomToken(32); // ۶۴ hex کاراکتر؛ طول ثابت در همه‌ی صادرشدن‌ها
// دلیل امن بودن: (۱) hash_equals حتی روی عدم‌تطابق کامل همه‌ی بایت‌ها را پردازش
// می‌کند؛ (۲) hash کردنِ ورودی، طول مؤثر را ثابت می‌کند؛ (۳) RateLimiter هزینه‌ی
// حدس را به شکل اقتصادی بی‌اعتبار می‌کند.
```

## 7. مثال استفاده (Usage)
از ریشه‌ی پروژه با `bin/php`:
```bash
$ bin/php -r 'require "scaffolds/crypto.php";
$a = Pure\Security\Crypto::randomToken(32);        // توکن طول‌ثابت
$h = hash("sha256", $a);
var_dump(hash_equals($h, hash("sha256", $a)));
var_dump(hash_equals($h, hash("sha256", substr($a, 0, 63))));'
bool(true)
bool(false)     ← بدون هیچ نشانه‌ی زمانیِ «کدام بایت اشتباه بود»
```
خروجی انتظاری: نتیجه فقط true/false است؛ زمان هر دو مسیر ثابت است و حدسِ ناقص هیچ اطلاعاتی برگرد نمی‌دهد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `hash_equals` اگر یکی از آرگومان‌ها رشته نباشد یا طول‌ها متفاوت باشند false می‌دهد؛ پس ورودی را قبل از صدا با hash ثابت‌طول نرمال کنید (مثل کد بالا).
- زمانِ مابقی مسیر (کوئری DB، لاگ) ممکن است باز هم بسته به وجود/نبود کاربر متفاوت باشد؛ با سند S-35 (پاسخ یکسان و زمان یکسان) ترکیب شود.
- خودِ اندازه‌گیری در شبکه‌ی شلوغ پرنویز است؛ این دفاع را «حذف نشتی» بدانید، نه «بی‌نیاز از محدودسازی نرخ».
- هرگز توکن‌های حساس را در لاگ چاپ نکنید؛ نشتیِ لاگ همه‌ی دفاع‌های زمانی را بی‌اثر می‌کند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ مقایسه‌ی === یا == روی توکن/کلید/امضا در کد وجود ندارد (فقط hash_equals)

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.hash-equals.php
- php.net: https://www.php.net/manual/en/function.random-bytes.php
- OWASP Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
