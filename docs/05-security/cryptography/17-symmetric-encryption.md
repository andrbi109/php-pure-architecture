# S-17 — Symmetric Encryption

## 1. هدف (Purpose)
رمزنگاری متقارن داده‌های حساس (PII، توکن، پیکربندی) با `sodium_crypto_secretbox` و مدیریت صحیح Nonce: تولید تصادفی، ذخیره‌ی `Nonce + Ciphertext` در یک blob، با ارجاع به scaffolds/crypto.php.

## 2. پیش‌نیازها (Prerequisites)
- افزونه‌ی `sodium` (در PHP 8.x همیشه در هسته است)
- کلید ۳۲ بایتی: از `random_bytes(32)` یا `Crypto::deriveKey` (سند S-20)
- scaffolds/crypto.php با کلاس `Pure\Security\Crypto`
- نگهداری کلید خارج از DB (متغیر محیطی — scaffolds/config.php)

## 3. مفهوم (Concept)
`secretbox` ترکیب XChaCha20-Poly1305 است: رمز جریان احرازشده (AEAD). Nonce ۲۴ بایتی هرگز نباید با یک کلید تکرار شود؛ روش استاندارد، تولید تصادفی Nonce در هر عملیات encrypt و پیش‌وند کردن آن روی ciphertext است (تصادف با فضای ۱۹۲ بیت عملاً ناممکن است). خروجی در قالب `base64(nonce || ciphertext)` ذخیره/منتقل می‌شود؛ decrypt آن را جدا می‌کند. تابع open در صورت خرابی/کلید اشتباه `false` برمی‌گرداند — هرگز پیام خطای تفکیک‌شده ندهید.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | یکپارچگی (Auth) | Nonce | وضعیت |
|---|---|---|---|
| sodium_crypto_secretbox (XChaCha20-Poly1305) | خودکار | ۲۴ بایت تصادفی | ✅ انتخاب‌شده |
| openssl AES-256-GCM | خودکار | ۱۲ بایت + چک تکرار لازم | ⚠️ جایگزین |
| openssl AES-256-CBC + HMAC دستی | دستی و خطاخیز | IV تصادفی | ❌ نیازمند دقت بالا |
| AES-ECB / CBC بدون MAC | هیچ | — | ❌ ممنوع |
| base64 به‌تنهایی | هیچ | — | ❌ encoding است نه رمز |

مقایسه با جایگزین: در مقابل AES-CBC+HMAC دستی، secretbox یک API تک‌مرحله‌ای بدون پیکربندی خطاخیز دارد؛ در مقابل AES-GCM فضای Nonce بزرگ‌تر (۲۴ بایت) که تکرار تصادفی را عملاً حذف می‌کند.

## 5. طراحی (Design)
- کلاس `Crypto` با سازنده‌ای که طول کلید را `SODIUM_CRYPTO_SECRETBOX_KEYBYTES` (۳۲) تحمیل می‌کند
- `encrypt`: `nonce = random_bytes(24)` → خروجی `base64(nonce . cipher)` + پاک‌سازی حافظه با `sodium_memzero`
- `decrypt`: تفکیک با `substr` و بازگشت خطای عمومی «bad key or data» (بدون افشای جزئیات)
- `hmacSign/hmacVerify` برای امضای داده (CSRF، temp URL) — رمزنگاری با امضا اشتباه گرفته نشود
- رمزنگاری پوشش یکپارچگی می‌دهد؛ امضا (HMAC) برای اعتبار صحت در مقابل شخص ثالث است

## 6. پیاده‌سازی (Implementation)
پیاده‌سازی کامل در `scaffolds/crypto.php` (کلاس `Pure\Security\Crypto`)؛ هسته:

```php
$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);      // 24 بایت تصادفی
$cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);   // AEAD
$blob = base64_encode($nonce . $cipher);                       // ذخیره nonce+cipher
// ...
$raw = base64_decode($blob, true);
$nonce = substr($raw, 0, 24);
$plain = sodium_crypto_secretbox_open(substr($raw, 24), $nonce, $key);
if ($plain === false) { throw new \RuntimeException('decryption failed (bad key or data)'); }
```

❌ **ناامن:**
```php
$nonce = str_repeat("\0", 24);                          // nonce ثابت صفر
$cipher = sodium_crypto_secretbox($msg, $nonce, $key);  // با همان کلید همه پیام‌ها
```
دلیل: با nonce تکراری در جریان‌های XOR، XOR دو پیام رمز به تفکیک محتوای هر دو می‌انجامد (Keystream reuse) و امنیت کاملاً از بین می‌رود.

✅ **امن:**
```php
$blob = $crypto->encrypt($msg); // هر بار nonce تصادفی تازه، پیش‌وند ciphertext
```
دلیل: Nonce تصادفی ۲۴بایتی در هر فراخوانی، احتمال تکرار را به سطح غیرعملی می‌برد و MAC یکپارچگی را تضمین می‌کند.

## 7. مثال استفاده (Usage)

```bash
bin/php -r '
require "scaffolds/crypto.php";
$key = random_bytes(32);
$c = new \Pure\Security\Crypto($key);
$blob = $c->encrypt("شماره کارت مشتری VIP");
var_dump($blob === $c->encrypt("شماره کارت مشتری VIP")); // دو blob متفاوت (nonce تازه)
var_dump($c->decrypt($blob));
try { $c->decrypt($blob . "x"); } catch (\RuntimeException $e) { echo "OK: ", $e->getMessage(), PHP_EOL; }
'
```

خروجی انتظاری:
```
bool(false)
string(24) "شماره کارت مشتری VIP"
OK: decryption failed (bad key or data)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- رمزنگاری «دست‌نخوردگی» را تضمین می‌کند اما «هویت فرستنده» را نه؛ برای آن امضای نامتقارن (S-18) لازم است.
- چرخش کلید (key rotation) بدون فیلد version در blob ممکن نیست؛ برای داده‌های بلندمدت `v1:` prefix اضافه کنید.
- Query روی داده‌ی رمز شده (LIKE/order) ممکن نیست؛ فقط بازیابی کل، نه جستجو.
- کلید را در git، لاگ و پیام خطا قرار ندهید؛ از `.env` با `Config::loadEnv` بخوانید.
- sodium_memzero روی رشته‌های PHP محدودیت دارد (copy-on-write)؛ حذف کامل از حافظه تضمینی نیست.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ nonce ثابت/خنثی در کد وجود ندارد (grep `str_repeat.*24`)
- [ ] کلید از env خوانده و در tests از random_bytes تولید می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.sodium-crypto-secretbox.php
- https://www.php.net/manual/en/intro.sodium.php
- https://cheatsheetseries.owasp.org/cheatsheets/Cryptographic_Storage_Cheat_Sheet.html
