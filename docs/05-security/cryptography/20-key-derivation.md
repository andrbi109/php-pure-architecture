# S-20 — Key Derivation

## 1. هدف (Purpose)
مشتق‌سازی کلیدهای رمزنگاری از راز کم‌آنتروپی (رمز سراسری، رمز کاربر) با `sodium_crypto_pwhash` و جایگزین `hash_pbkdf2` — با نمک امن و پارامترهای هزینه‌ی مناسب.

## 2. پیش‌نیازها (Prerequisites)
- افزونه‌ی `sodium` (sodium_crypto_pwhash) یا hash (hash_pbkdf2)
- نمک تصادفی حداقل ۱۶ بایت با `random_bytes` (سند S-21)
- scaffolds/crypto.php::deriveKey (پیاده‌سازی مرجع این سند)
- نگهداری salt در کنار داده‌ی رمزشده (بدون محرمانگی لازم)

## 3. مفهوم (Concept)
KDF یعنی تابعی کند و عمداً هزینه‌بر که از یک راز ضعیف (رمز) کلید قوی ۳۲ بایتی می‌سازد؛ کندی، brute-force را برای مهاجم گران می‌کند. `sodium_crypto_pwhash` (Argon2id) دو پارامتر هزینه دارد: `opslimit` (تعداد گذر) و `memlimit` (حافظه) — حافظه‌بر بودن، حمله‌ی GPU/ASIC را بی‌صرفه می‌کند. `hash_pbkdf2` (PBKDF2-HMAC) جایگزین سازگار با FIPS است اما فقط CPU می‌سوزاند و با iterations بالا باید جبران شود. نمک (salt) تصادفی و متمایز برای هر کلید الزامی است تا کلیدهای یکسان از راز یکسان در دو حوزه تولید نشوند و rainbow table بی‌اثر شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | حافظه‌بر | سرعت | سازگاری | وضعیت |
|---|---|---|---|---|
| sodium_crypto_pwhash (Argon2id, interactive) | 64MB | کند-کنترل‌شده | PHP 7.3+ | ✅ انتخاب‌شده |
| sodium_crypto_pwhash (moderate) | 256MB+ | کندتر | PHP 7.3+ | ⚠️ سرور قوی |
| hash_pbkdf2 (sha256, 100k iter) | خیر | متوسط | همیشه | ✅ جایگزین FIPS |
| hash('sha256', $pwd . $salt) | خیر | بسیار سریع | — | ❌ بدون هزینه |
| تکرار دستی sha256 در حلقه | خیر | خطاخیز | — | ❌ به‌جای PBKDF2 |

مقایسه با جایگزین: PBKDF2 فقط یک پارامتر (iterations) دارد و روی هر سخت‌افزاری موازی‌سازی GPU ارزان است؛ Argon2id با memlimit همان حمله را محدود به حافظه می‌کند — در PHP خالص اولویت دارد و PBKDF2 فقط برای الزام استاندارد/FIPS.

## 5. طراحی (Design)
- API واحد: `deriveKey(string $secret, string $salt, ?string $info = null): string` خروجی ۳۲ بایت
- نمک: ۱۶+ بایت `random_bytes`، ذخیره‌ی روشن در کنار blob (فرمت `v1|salt|cipher`)
- پارامترها: `OPSLIMIT_INTERACTIVE` (4) و `MEMLIMIT_INTERACTIVE` (64MB) پیش‌فرض؛ برای سرویس پس‌زمینه moderate
- جداکننده‌ی دامنه (domain separation): نتیجه‌ی مشتق برای هر purpose با prefix متفاوت (`enc`، `hmac`، `test`)
- هرگز کلید مشتق‌شده را ذخیره/لاگ نکنید؛ ورودی دوم KDF هرگز راز نیست

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Security;

final class KeyDeriver {
    public const SALT_BYTES = 16;
    /** Argon2id: خروجی دقیقاً ۳۲ بایت برای secretbox/HMAC */
    public static function derive(string $secret, string $salt): string {
        if (strlen($salt) < self::SALT_BYTES) {
            throw new \InvalidArgumentException('salt must be >= 16 bytes');
        }
        $key = sodium_crypto_pwhash(
            32, $secret, $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,     // 4
            SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE      // 64MB
        );
        sodium_memzero($secret);
        return $key;
    }
    public static function newSalt(): string { return bin2hex(random_bytes(self::SALT_BYTES)); }

    /** جایگزین FIPS — PBKDF2-HMAC-SHA256 با 100 هزار تکرار */
    public static function derivePbkdf2(string $secret, string $salt, int $iterations = 100_000): string {
        return hash_pbkdf2('sha256', $secret, $salt, $iterations, 32, true);
    }
}
```

❌ **ناامن:**
```php
$key = hash('sha256', $password . 'fixed-salt'); // هش سریع + نمک ثابت/کوتاه
```
دلیل: بدون هزینه‌ی محاسباتی، سرعت مهاجم را محدود نمی‌کند و نمک ثابت، rainbow table جهانی ممکن می‌کند.

✅ **امن:**
```php
$salt = bin2hex(random_bytes(16));                                   // per-blob ذخیره روشن
$key = sodium_crypto_pwhash(32, $password, $salt, 4, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE);
```
دلیل: نمک تصادفی per-blob + هزینه‌ی CPU/RAM تنظیم‌شده، brute-force را به‌صرفه حذف می‌کند.

## 7. مثال استفاده (Usage)
کد بخش ۶ را در `src/Pure/Security/KeyDeriver.php` ذخیره کنید:

```bash
bin/php -r '
require "src/Pure/Security/KeyDeriver.php";
$salt = \Pure\Security\KeyDeriver::newSalt();
$k1 = \Pure\Security\KeyDeriver::derive("app-master-secret", $salt);
$k2 = \Pure\Security\KeyDeriver::derive("app-master-secret", $salt);
var_dump(strlen($k1));
var_dump($k1 === $k2);                                  // deterministic
var_dump($k1 !== \Pure\Security\KeyDeriver::derive("other", $salt));
var_dump(strlen(\Pure\Security\KeyDeriver::derivePbkdf2("app-secret", $salt)));
try { \Pure\Security\KeyDeriver::derive("x", "short"); } catch (\InvalidArgumentException $e) { echo "OK: ", $e->getMessage(), PHP_EOL; }
'
```

خروجی انتظاری:
```
int(32)
bool(true)
bool(true)
int(32)
OK: salt must be >= 16 bytes
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- pwhash با memlimit=64MB در هر فراخوانی سنگین است؛ در حلقه‌ی پرتکرار (هر request) cache کردن نتیجه در RAM سرور منطقی است، نه در کوکی.
- تغییر opslimit/memlimit کلیدهای قبلی را از دسترس خارج می‌کند؛ ورژن‌بندی blob (`v1|`) الزامی است.
- PBKDF2 حافظه‌بر نیست؛ iterations باید بر اساس سخت‌افزار فعلی (هدف ~100-250ms) کالیبره شود.
- salt راز نیست اما باید per-blob یکتا باشد؛ استفاده مجدد از salt با راز یکسان = کلید یکسان.
- این سند برای مشتق کلید است؛ هش رمز عبور کاربر موضوع S-16 است (فرمت ذخیره متفاوت).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] تمام نمک‌ها با random_bytes و طول ≥۱۶ بایت تولید می‌شوند
- [ ] هیچ کلید مشتق‌شده‌ای در لاگ/DB/git ذخیره نمی‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.sodium-crypto-pwhash.php
- https://www.php.net/manual/en/function.hash-pbkdf2.php
- https://cheatsheetseries.owasp.org/cheatsheets/Password_Storage_Cheat_Sheet.html
