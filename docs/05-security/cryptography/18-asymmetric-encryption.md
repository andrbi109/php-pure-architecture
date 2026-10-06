# S-18 — Asymmetric Encryption

## 1. هدف (Purpose)
استفاده از رمزنگاری نامتقارن با libsodium: تولید جفت کلید و رمزنگاری با `sodium_crypto_box`، و امضای دیجیتال با `sodium_crypto_sign` — کد کامل و جدول کاربردها.

## 2. پیش‌نیازها (Prerequisites)
- افزونه‌ی `sodium` در PHP 8.x
- ذخیره‌ی امن کلید خصوصی (فایل با مجوز 0600 یا env) — کلید عمومی آزاد است
- آشنایی با سند S-17 (متقارن) برای ترکیب الگوها
- scaffolds/crypto.php برای پیوند HMAC و مشتق کلید

## 3. مفهوم (Concept)
در `crypto_box` هر طرف جفت کلید X25519 دارد؛ فرستنده با «کلید عمومی گیرنده + کلید خصوصی خود» پیام را رمز می‌کند و گیرنده با «کلید خصوصی خود + کلید عمومی فرستنده» باز می‌کند؛ خروجی AEAD (XChaCha20-Poly1305 با کلید مشتق‌شده ECDH) است و یکپارچگی و محرمانگی هم‌زمان می‌دهد. `crypto_sign` (Ed25519) برعکس است: فرستنده امضا می‌کند، همه با کلید عمومی صحت را می‌فهمند — رمزنگاری نمی‌کند، اصالت می‌دهد. قاعده: محرمانگی = box، اصالت = sign؛ هرگز آن‌ها را با هم اشتباه نگیرید.

## 4. تحلیل گزینه‌ها (Trade-offs)

| نیاز | ابزار مناسب | نوع کلید | وضعیت |
|---|---|---|---|
| ارسال پیام محرمانه به گیرنده مشخص | sodium_crypto_box | X25519 | ✅ انتخاب‌شده |
| اثبات اصالت داده/پیام | sodium_crypto_sign | Ed25519 | ✅ انتخاب‌شده |
| تبادل محرمانه + اصالت هم‌زمان | box + sign روی blob | ترکیبی | ⚠️ با ترتیب صحیح |
| رمزنگاری سمت سرور با کلید واحد | secretbox (S-17) | متقارن | ⚠️ ساده‌تر اگر طرف واحد |
| RSA دستی با openssl_public_encrypt | OAEP/PKCS1 خطاخیز | RSA | ❌ ممنوع در پروژه |

مقایسه با جایگزین: RSA در PHP نیازمند انتخاب padding صحیح و نگهداشت PEM است و خطای پیکربندی رایج دارد؛ sodium یک API با کلیدهای باینری ثابت‌طول و بدون گزینه‌های خطرناک ارائه می‌کند.

## 5. طراحی (Design)
- تولید جفت‌کلید با `sodium_crypto_box_keypair` و جداسازی با `crypto_box_publickey/crypto_box_secretkey`
- کپسوله: `boxSeal = crypto_box($msg, $nonce, crypto_box_keypair_from_secretkey_and_publickey($sk_s, $pk_r))`
- بازکردن: `crypto_box_open(..., $pk_s, $sk_r)`؛ `false` یعنی داده خراب/فرستنده متفاوت
- امضا: `crypto_sign_detached($msg, $skSign)` + `crypto_sign_verify_detached($sig, $msg, $pkSign)`
- کلید خصوصی را حتماً با `sodium_memzero` پاک کنید و هرگز لاگ/git نکنید

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Security;

final class Sealer {  // فرستنده
    public function __construct(private readonly string $mySecret, private readonly string $peerPublic) {
        if (strlen($this->mySecret) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES
            || strlen($this->peerPublic) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new \InvalidArgumentException('invalid key length');
        }
    }
    public function seal(string $msg): string {
        $kp = sodium_crypto_box_keypair_from_secretkey_and_publickey($this->mySecret, $this->peerPublic);
        $n = random_bytes(SODIUM_CRYPTO_BOX_NONCEBYTES);
        return base64_encode($n . sodium_crypto_box($msg, $n, $kp));
    }
}
final class Opener {  // گیرنده — جهت کلیدها برعکس است: sk گیرنده + pk فرستنده
    public function __construct(private readonly string $mySecret, private readonly string $peerPublic) {}
    public function open(string $blob): string {
        $kp = sodium_crypto_box_keypair_from_secretkey_and_publickey($this->mySecret, $this->peerPublic);
        $raw = base64_decode($blob, true) ?: throw new \RuntimeException('bad encoding');
        if (strlen($raw) <= SODIUM_CRYPTO_BOX_NONCEBYTES) { throw new \RuntimeException('bad blob'); }
        $p = sodium_crypto_box_open(substr($raw, SODIUM_CRYPTO_BOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_BOX_NONCEBYTES), $kp);
        return $p !== false ? $p : throw new \RuntimeException('decryption failed');
    }
}
```

❌ **ناامن:** امضای دیجیتال با هش ساده — `sha1($msg . $secret)` به‌عنوان «امضا»؛ دلیل: کلید مشترک است (هر دو طرف می‌توانند امضا کنند)، قابل تکرار و بدون عدم انکار (non-repudiation).
✅ **امن:** `crypto_sign_detached($msg, $signSecretKey)` + verify با کلید عمومی — دلیل: فقط دارنده‌ی کلید خصوصی می‌تواند امضا کند و همه با pk صحت را می‌فهمند.

## 7. مثال استفاده (Usage)
کد بخش ۶ را در `src/Pure/Security/Asymmetric.php` ذخیره کنید:

```bash
bin/php -r '
require "src/Pure/Security/Asymmetric.php";
$aliceSk = sodium_crypto_box_secretkey($kp = sodium_crypto_box_keypair());
$alicePk = sodium_crypto_box_publickey($kp);
$bobKp = sodium_crypto_box_keypair();
$bob = new \Pure\Security\Sealer(sodium_crypto_box_secretkey($bobKp), $alicePk);
$alice = new \Pure\Security\Opener(sodium_crypto_box_secretkey($kp), sodium_crypto_box_publickey($bobKp));
var_dump($alice->open($bob->seal("پیام محرمانه")));
// امضای دیجیتال
$skS = sodium_crypto_sign_secretkey($skp = sodium_crypto_sign_keypair());
$pkS = sodium_crypto_sign_publickey($skp);
$sig = sodium_crypto_sign_detached("فاکتور ۱۰۰", $skS);
var_dump(sodium_crypto_sign_verify_detached($sig, "فاکتور ۱۰۰", $pkS));
var_dump(sodium_crypto_sign_verify_detached($sig, "فاکتور ۲۰۰", $pkS));
'
```

خروجی انتظاری:
```
string(25) "پیام محرمانه"
bool(true)
Fatal error: Uncaught SodiumException: invalid signature
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- حجم پیام محدود به حافظه است؛ برای فایل بزرگ: رمز متقارن فایل + box روی کلید متقارن (hybrid).
- `crypto_sign` غیرجداشده (combined) پیام را داخل امضا embed می‌کند؛ برای امضای پیام بزرگ از `detached` استفاده کنید.
- بدون تایید کلید عمومی گیرنده (اثر انگشت خارج‌ازباند)، MITM ممکن است؛ اثر انگشت کلید را از کانال دیگر تأیید کنید.
- کلید خصوصی لو رفته قابل ابطال نیست؛ rotation و نگهداشت چندکلید فعال طراحی شود.
- nonce در box هم ۲۴ بایت تصادفی است و قانون تکرار ممنوع S-17 اینجا هم برقرار است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] کلید خصوصی در git/لاگ/exception message وجود ندارد
- [ ] جداسازی نقش box (محرمانگی) و sign (اصالت) در کد رعایت شده

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.sodium-crypto-box.php
- https://www.php.net/manual/en/function.sodium-crypto-sign-detached.php
- https://cheatsheetseries.owasp.org/cheatsheets/Cryptographic_Storage_Cheat_Sheet.html
