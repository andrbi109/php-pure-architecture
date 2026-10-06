# S-19 — Hashing و HMAC

## 1. هدف (Purpose)
استفاده صحیح از `hash`، `hash_hmac` و `hash_equals` برای یکپارچگی و اصالت داده: مقایسه‌ی امن زمان‌ثابت، جدول الگوریتم‌ها و تشخیص مرز هش ساده با HMAC.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با افزونه‌ی hash (همیشه فعال)
- کلید HMAC (حداقل ۳۲ بایت) از scaffolds/config.php
- آشنایی با مفهوم Timing Attack
- scaffolds/crypto.php (hmacSign/hmacVerify از همین اصل استفاده می‌کنند)

## 3. مفهوم (Concept)
`hash()` خلاصه‌ی یک‌طرفه‌ی ثابت می‌سازد — فقط یکپارچگی (integrity)، نه اصالت. `hash_hmac()` همان هش را با کلید مخلوط می‌کند (HMAC) — کسی که کلید ندارد نمی‌تواند مقدار معتبری بسازد؛ برای امضای داده بین دو طرف با کلید مشترک است. مقایسه‌ی خروجی‌ها هرگز با `==`/`===` انجام نمی‌شود؛ `hash_equals` مقایسه‌ی زمان‌ثابت انجام می‌دهد تا مهاجم نتواند بایت‌به‌بایت از طول زمان پاسخ کلید را حدس بزند. هش سریع (md5/sha1) برای کش/اثر انگشت فایل مجاز است، برای رمز عبور هرگز (سند S-16).

## 4. تحلیل گزینه‌ها (Trade-offs)

| ابزار | کلید | مقاومت | کاربرد | وضعیت |
|---|---|---|---|---|
| hash('sha256') | ندارد | یکپارچگی ساده | checksum، اثر انگشت محتوا | ✅ غیرامنیت‌محور |
| hash_hmac('sha256') | دارد | اصالت + یکپارچگی | CSRF، temp URL، webhook | ✅ انتخاب‌شده |
| hash('md5') | ندارد | شکسته (تداخل پیدا شده) | فقط legacy checksum | ❌ برای امنیت |
| hash('sha1') | ندارد | شکسته | مثل md5 | ❌ برای امنیت |
| password_hash (S-16) | salt+cost کند | رمز عبور | — | ✅ حوزه جدا |

مقایسه با جایگزین: در مقابل امضای RSA/Ed25519 (S-18)، HMAC سریع‌تر و ساده‌تر است اما کلید مشترک دارد؛ یعنی هر طرف دارای کلید می‌تواند امضا کند و عدم‌انکار نمی‌دهد — برای API داخلی کافی است، برای «چه کسی امضا کرد» نامتقارن لازم است.

## 5. طراحی (Design)
- امضا: `hash_hmac('sha256', $data, $key)` و انتقال payload+sig (فرمت `payload.sig` مثل scaffolds/crypto.php)
- تأیید: بازسازی امضا و مقایسه با `hash_equals($expected, $provided)`
- داده‌ی متغیر زمانی: `expires` داخل payload امضا شود تا تغییر زمان = امضای نامعتبر
- کلید HMAC یکتا per-purpose؛ استفاده از یک کلید برای همه‌ی امضاها ممنوع (domain separation با prefix)
- checksum داخلی (فایل‌ها/کش): `hash('sha256', ...)` بدون کلید کافی است

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Security;

final class Signer {
    public function __construct(private readonly string $key, private readonly string $scope = 'default') {
        if (strlen($this->key) < 32) { throw new \InvalidArgumentException('HMAC key >= 32 bytes'); }
    }
    /** payload امضاشده: base64(payload).base64(sig) — expires داخل پیام است */
    public function sign(string $data, ?int $expiresAt = null): string {
        $payload = $expiresAt === null ? $data : $data . '|' . $expiresAt;
        $b64 = base64_encode($payload);
        $sig = hash_hmac('sha256', $this->scope . ':' . $b64, $this->key);
        return $b64 . '.' . $sig;
    }
    public function verify(string $signed): ?string {
        if (!str_contains($signed, '.')) { return null; }
        [$b64, $sig] = explode('.', $signed, 2);
        $expected = hash_hmac('sha256', $this->scope . ':' . $b64, $this->key);
        if (!hash_equals($expected, $sig)) { return null; }           // مقایسه امن
        if (!str_contains($payload = (string) base64_decode($b64, true) ?: '', '|')) { return $payload; }
        [$data, $exp] = explode('|', $payload, 2);
        return (int) $exp >= time() ? $data : null;                    // انقضا داخل امضاست
    }
}
```

❌ **ناامن:**
```php
if (md5($data . $secret) === ($_GET['sig'] ?? '')) { /* معتبر */ }
```
دلیل: md5 شکسته، ساختار concat در برابر length-extension آسیب‌پذیر است و `===` به Timing Attack حساس است.

✅ **امن:**
```php
$sig = hash_hmac('sha256', $data, $key);
if (hash_equals($sig, $provided)) { /* معتبر */ }
```
دلیل: HMAC ساختار امن با کلید دارد و `hash_equals` مقایسه‌ی زمان‌ثابت انجام می‌دهد.

## 7. مثال استفاده (Usage)
کد بخش ۶ را در `src/Pure/Security/Signer.php` ذخیره کنید:

```bash
bin/php -r '
require "src/Pure/Security/Signer.php";
$s = new \Pure\Security\Signer(bin2hex(random_bytes(32)), "download-link");
$link = $s->sign("file/report.pdf", time() + 60);
var_dump($s->verify($link));
var_dump($s->verify("ZmFrZQ==" . substr($link, -68)));   // امضای دستکاری‌شده
sleep(0); // انقضا با time()+60 واقعی؛ در تست TTL=1 را امتحان کنید
'
```

خروجی انتظاری:
```
string(16) "file/report.pdf"
NULL
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- HMAC عدم‌انکار نمی‌دهد؛ هر دارنده‌ی کلید می‌تواند امضای معتبر بسازد.
- بدون چک انقضا، توکن امضاشده تا ابد معتبر است؛ تاریخ را داخل پیام امضا کنید.
- hash_equals در طول رشته‌های متفاوت هم زودتر true/false نمی‌دهد اما info leak کامل صفر نیست؛ طول موردانتظار را چک کنید.
- از یک کلید برای چند purpose استفاده نکنید؛ `scope` جداسازی دامنه می‌کند.
- برای رمز عبور به‌جای HMAC حتماً S-16 (Argon2id) را به‌کار ببرید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ مقایسه‌ی امضا با ==/=== در کد باقی نمانده (grep شده)
- [ ] کلیدهای HMAC per-purpose با scope جدا هستند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-hmac.php
- https://www.php.net/manual/en/function.hash-equals.php
- https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
