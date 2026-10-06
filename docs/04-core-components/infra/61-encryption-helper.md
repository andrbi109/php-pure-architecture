# C-61 — Encryption Helper

## 1. هدف (Purpose)
یک Helper رمزنگاری استاندارد مبتنی بر Libsodium (هسته PHP 8.x) برای چهار نیاز رایج: رمز متقارن، رمز نامتقارن، امضای دیجیتال و هش/مشتق‌سازی کلید؛ اسکلت هم‌خانواده در `scaffolds/crypto.php` (Pure\Security\Crypto) موجود است.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+؛ sodium از PHP 7.2 همیشه فعال است (نیازی به اکستنشن بیرونی نیست)
- scaffold `crypto.php` برای هم‌خانوادگی API و `config.php` برای نگه‌داری کلیدها خارج از کد
- سیاست S-52 برای تفکیک کلیدهای dev/prod

## 3. مفهوم (Concept)
چهار ابزار با کاربرد متمایز: **secretbox (متقارن)** یعنی `sodium_crypto_secretbox` با کلید مشترک ۳۲ بایتی که Nonce تصادفی ۲۴ بایتی برای هر پیام تولید و پیش از ciphertext ذخیره می‌شود و احراز یکپارچگی با MAC داخلی (Poly1305) است؛ **box (نامتقارن)** یعنی `sodium_crypto_box_seal` با کلید عمومی گیرنده که فقط گیرنده با keypair باز می‌کند؛ **sign (امضا)** یعنی `sodium_crypto_sign_detached` برای صحت و اصالت پیام با Ed25519 (پیام محرمانه نمی‌شود)؛ و **HMAC/pwhash** یعنی `hash_hmac` برای MAC با کلید مشترک و `sodium_crypto_pwhash` (Argon2id) برای تبدیل Passphrase به کلید ۳۲ بایتی.

## 4. تحلیل گزینه‌ها (Trade-offs)

| نیاز | الگوریتم انتخابی | جایگزین و چرا رد شد |
|---|---|---|
| رمز متقارن | secretbox (XChaCha20-Poly1305) | AES-GCM با openssl: مدیریت IV/padding خطاپذیرتر |
| رمز نامتقارن | crypto_box_seal | RSA-OAEP: نیاز به مدیریت padding و خطاهای رایج |
| امضای دیجیتال | Ed25519 (sign) | RSA-SHA256: کلید بزرگ‌تر و پیچیدگی بیشتر |
| صحت پیام با کلید مشترک | HMAC-SHA256 | MAC دستی روی plaintext: encrypt-then-MAC دستی خطاپذیر است |
| کلید از رمز عبور | Argon2id (pwhash) | MD5/sha1: مطلقاً ممنوع |

مقایسه با جایگزین: `openssl_encrypt` قدرتمند است اما انتخاب mode/IV خطای انسانی دارد؛ sodium پیش‌فرض‌های امن دارد و احراز یکپارچگی درون primitive می‌آید (authenticated encryption).

## 5. طراحی (Design)
- کلاس نهایی و ایستای `Pure\Security\CryptoHelper` با متدهای خالص؛ بدون state و بدون IO.
- ⚠️ **Nonce هرگز ثابت یا تکراری نیست**: از `random_bytes(24)` هر بار تولید و همراه ciphertext (در ابتدای پیام) ذخیره می‌شود.
- کلیدها فقط از پارامتر (env/config) می‌آیند؛ طول با `assertLen` چک می‌شود؛ مقایسه رازها فقط با `hash_equals`.
- خروجی رمزها base64 استاندارد؛ خطاها `RuntimeException` با پیام عمومی؛ `sodium_memzero` برای پاک‌سازی بافر.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

namespace Pure\Security;

use RuntimeException;
use SensitiveParameter; // PHP 8.2+؛ در 8.1 به‌عنوان attribute ناشناس نادیده گرفته می‌شود

/** Helper رمزنگاری Sodium — متقارن / نامتقارن / امضا / HMAC / مشتق کلید. */
final class CryptoHelper
{
    private const NONCE = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES; private const MAC = SODIUM_CRYPTO_SECRETBOX_MACBYTES; // 24 و 16

    /** متقارن: رمزگذاری؛ خروجی base64(nonce ‖ ciphertext) با nonce تازه برای هر پیام. */
    public static function seal(string $plain, #[SensitiveParameter] string $key): string
    {
        self::assertLen($key, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'کلید متقارن');
        $nonce = random_bytes(self::NONCE);            // ⚠ Nonce هر پیام تازه
        $ct = sodium_crypto_secretbox($plain, $nonce, $key);
        sodium_memzero($plain);
        return base64_encode($nonce . $ct);
    }
    /** متقارن: رمزگشایی؛ خرابی کلید/داده → RuntimeException عمومی. */
    public static function open(string $payload, #[SensitiveParameter] string $key): string
    {
        self::assertLen($key, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'کلید متقارن');
        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) < self::NONCE + self::MAC) { throw new RuntimeException('بار نامعتبر است'); }
        $pt = sodium_crypto_secretbox_open(substr($raw, self::NONCE), substr($raw, 0, self::NONCE), $key);
        if ($pt === false) { throw new RuntimeException('رمزگشایی ناموفق'); }
        return $pt;
    }
    /** نامتقارن: رمز با کلید عمومی گیرنده؛ فقط گیرنده با keypair باز می‌کند. */
    public static function boxSeal(string $plain, string $publicKey): string
    {
        self::assertLen($publicKey, SODIUM_CRYPTO_BOX_PUBLICKEYBYTES, 'کلید عمومی');
        return base64_encode(sodium_crypto_box_seal($plain, $publicKey));
    }

    public static function boxOpen(string $payload, #[SensitiveParameter] string $keypair): string
    {
        $raw = base64_decode($payload, true);
        if ($raw === false || $raw === '') { throw new RuntimeException('بار نامعتبر است'); }
        $pt = sodium_crypto_box_seal_open($raw, $keypair);
        if ($pt === false) { throw new RuntimeException('باز کردن seal ناموفق'); }
        return $pt;
    }

    /** امضای دیجیتال Ed25519: امضای detached پیام با کلید خصوصی. */
    public static function sign(string $msg, #[SensitiveParameter] string $secretKey): string
    {
        self::assertLen($secretKey, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, 'کلید خصوصی امضا');
        return base64_encode(sodium_crypto_sign_detached($msg, $secretKey));
    }

    public static function signVerify(string $msg, string $sig, string $publicKey): bool
    {
        self::assertLen($publicKey, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'کلید عمومی امضا');
        $raw = base64_decode($sig, true);
        return $raw !== false && sodium_crypto_sign_verify_detached($raw, $msg, $publicKey);
    }
    /** HMAC-SHA256 با کلید مشترک؛ مقایسه MAC فقط با hash_equals و زمان‌ثابت. */
    public static function hmacSign(string $msg, #[SensitiveParameter] string $key): string
    { return hash_hmac('sha256', $msg, $key); }

    public static function hmacVerify(string $msg, string $mac, #[SensitiveParameter] string $key): bool
    { return hash_equals(self::hmacSign($msg, $key), $mac); }

    /** مشتق کلید ۳۲ بایتی از Passphrase با Argon2id؛ salt تصادفی ≥۱۶ بایت و ذخیره‌شونده. */
    public static function deriveKey(#[SensitiveParameter] string $passphrase, #[SensitiveParameter] string $salt): string
    {
        if (strlen($salt) < SODIUM_CRYPTO_PWHASH_SALTBYTES) { throw new RuntimeException('طول salt ناکافی'); }
        return sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $passphrase, $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    private static function assertLen(string $v, int $n, string $label): void
    {
        if (strlen($v) !== $n) { throw new RuntimeException("طول {$label} باید {$n} بایت باشد"); }
    }
}
```

## 7. مثال استفاده (Usage)
فایل `bin/demo-crypto.php`:
```php
<?php
declare(strict_types=1);
use Pure\Security\CryptoHelper;
$key  = sodium_crypto_secretbox_keygen();               // کلید ۳۲ بایتی متقارن
var_dump(CryptoHelper::open(CryptoHelper::seal('راز پروژه', $key), $key)); // string "راز پروژه"
$kp = sodium_crypto_box_keypair(); $sealed = CryptoHelper::boxSeal('token-محرم', sodium_crypto_box_publickey($kp));
var_dump(CryptoHelper::boxOpen($sealed, $kp));          // string "token-محرم"
$sigKp = sodium_crypto_sign_keypair(); $sig = CryptoHelper::sign('پیام', sodium_crypto_sign_secretkey($sigKp));
var_dump(CryptoHelper::signVerify('پیام', $sig, sodium_crypto_sign_publickey($sigKp))); // bool(true)
$mac = CryptoHelper::hmacSign('payload', $key);
var_dump(CryptoHelper::hmacVerify('payload', $mac, $key)); // bool(true)
var_dump(strlen(CryptoHelper::deriveKey('pass-قوی!', random_bytes(16))));  // int(32)
```
اجرا: `bin/php bin/demo-crypto.php`
خروجی انتظاری: همان مقادیر کامنت‌ها؛ خروجی base64 در هر اجرا متفاوت است چون nonce تصادفی است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- ⚠️ **هشدار Nonce: با همان کلید هرگز تکرار نشود** — در secretbox از `random_bytes(24)` برای هر پیام استفاده می‌کنیم؛ تا حجم بسیار بزرگ پیام، ریسک برخورد عملاً صفر است.
- keypair و کلیدها باید در env/vault نگه‌داری شوند، نه در کد؛ کلید گمشده = داده بازگشت‌ناپذیر و `box_seal` هویت فرستنده را اثبات نمی‌کند (در صورت نیاز: seal + sign).
- `deriveKey` با MEMLIMIT_INTERACTIVE حدود ۶۴MB حافظه می‌گیرد و salt باید تصادفی و ثابت per-secret ذخیره شود (تغییر آن کلید را بی‌اعتبار می‌کند).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes، hash_equals، hash_hmac، بدون توابع ممنوعه)
- [ ] Nonce تصادفی per-message همراه ciphertext ذخیره می‌شود
- [ ] جدول نیاز→الگوریتم مستند شده

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.sodium-crypto-secretbox.php — رمز متقارن؛ رمز نامتقارن: function.sodium-crypto-box-seal.php
- https://www.php.net/manual/en/function.sodium-crypto-sign-detached.php — امضا
- https://www.php.net/manual/en/function.sodium-crypto-pwhash.php — مشتق کلید؛ HMAC: function.hash-hmac.php
- ارجاع درونی: scaffolds/crypto.php، scaffolds/config.php
