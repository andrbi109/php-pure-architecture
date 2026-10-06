# S-16 — Password Hashing

## 1. هدف (Purpose)
ذخیره‌سازی امن رمز عبور کاربران با توابع استاندارد PHP: `password_hash` با `PASSWORD_ARGON2ID`، `password_verify` و `password_needs_rehash` — بدون salt دستی و بدون وابستگی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 7.3+ (Argon2id از 7.3؛ PHP 8.x توصیه می‌شود)
- آشنایی با مفاهیم salt، pepper و cost factor
- scaffolds/crypto.php برای مشتق کلید و توکن (S-20، S-21)
- طراحی جدول users با ستون `password_hash` (طول کافی ۲۵۵)

## 3. مفهوم (Concept)
رمز عبور هرگز نباید رمزنگاری یا هش سریع ذخیره شود؛ باید با تابعی «عمداً کند و حافظه‌بر» هش شود تا brute-force و GPU attack گران شود. `password_hash` به‌طور خودکار salt تصادفی تولید، آن در خروجی embed و پارامترهای هزینه را در رشته‌ی خروجی نگه می‌دارد؛ `password_verify` همان رشته را parse می‌کند و با مقایسه‌ی زمان‌ثابت بررسی می‌کند. `password_needs_rehash` امکان ارتقای تدریجی الگوریتم/پارامترها در لاگین بعدی را می‌دهد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مقاومت GPU/ASIC | حافظه‌بر | پشتیبانی PHP | وضعیت |
|---|---|---|---|---|
| Argon2id (opslimit=4, memlimit=64MB) | عالی | بله | 7.3+ | ✅ انتخاب‌شده |
| bcrypt (cost=12) | خوب | خیر | داخلی همیشه | ⚠️ جایگزین قابل قبول |
| Argon2i | متوسط | بله | 7.2+ | ⚠️ فقط برای سازگاری قدیمی |
| PBKDF2 | ضعیف علیه GPU | خیر | hash_pbkdf2 | ⚠️ الزام FIPS |
| md5/sha1 + salt ثابت | هیچ | خیر | — | ❌ ممنوع |

مقایسه با جایگزین: bcrypt قدیمی‌تر و همه‌جا موجود است اما حافظه‌بر نیست؛ Argon2id (برنده Password Hashing Competition) هم CPU و هم RAM را به‌عنوان هزینه تحمیل می‌کند و در PHP 8.x گزینه پیش‌فرض امن است.

## 5. طراحی (Design)
- ثبت‌نام: `hashPassword($pwd)` → `password_hash(..., PASSWORD_ARGON2ID, [...])`
- لاگین: `verifyPassword($pwd, $hash)` → `password_verify` + چک `password_needs_rehash`
- ارتقای شفاف: اگر rehash لازم بود و رمز درست بود، هش جدید در DB ذخیره می‌شود
- رمز حداقلی طولانی (مثلاً ۸+)؛ محدودسازی طول حداکثر (مثلاً ۲۵۶) برای جلوگیری از DoS
- پس از verify موفق: session id بازتولید شود (ضد Session Fixation)

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Security;

final class PasswordHasher {
    private const OPTIONS = [
        'memory_cost' => 65536, // 64MB
        'time_cost'   => 4,     // 4 pass
        'threads'     => 2,
    ];
    public function hash(string $password): string {
        if (strlen($password) > 256) { throw new \InvalidArgumentException('password too long (DoS)'); }
        $h = password_hash($password, PASSWORD_ARGON2ID, self::OPTIONS);
        return $h === false ? throw new \RuntimeException('hashing failed') : $h;
    }
    public function verify(string $password, string $hash): bool {
        return $hash !== '' && password_verify($password, $hash);
    }
    /** پس از verify موفق صدا بزنید؛ اگر true شد هش جدید را ذخیره کنید */
    public function needsRehash(string $hash): bool {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, self::OPTIONS);
    }
}
```

❌ **ناامن:**
```php
$hash = md5($password . 'static-salt-2010');           // salt ثابت + md5 سریع
if (md5($input . 'static-salt-2010') === $hash) { ... } // مقایسه == غیرزمان‌ثابت
```
دلیل: rainbow table برای md5+salt ثابت از پیش ساخته شده؛ GPU میلیاردها هش در ثانیه می‌زند و `==` به Timing Attack حساس است.

✅ **امن:**
```php
$hash = password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 2]);
if (password_verify($input, $hash)) { session_regenerate_id(true); }
```
دلیل: salt تصادفی per-user داخل خروجی، هزینه‌ی CPU/RAM تنظیم‌پذیر و مقایسه‌ی زمان‌ثابت داخلی.

## 7. مثال استفاده (Usage)

```bash
bin/php -r '
require "src/Pure/Security/PasswordHasher.php";
$h = new \Pure\Security\PasswordHasher();
$hash = $h->hash("S3cret-Pass!");
var_dump(password_get_info($hash)["algoName"]);
var_dump($h->verify("wrong", $hash));
var_dump($h->verify("S3cret-Pass!", $hash));
var_dump($h->needsRehash($hash));
var_dump(substr($hash, 0, 10)); // $argon2id — salt داخل رشته است
'
```

خروجی انتظاری:
```
string(9) "argon2id"
bool(false)
bool(true)
bool(false)
string(10) "$argon2id$"
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- memlimit بالا روی هاست اشتراکی ممکن است به `false` و خطای حافظه برسد؛ قبل از deploy اندازه‌گیری کنید.
- pepper اضافی (رمز سراسری) پشتیبانی داخلی ندارد؛ اگر لازم است فقط روی رمز قبل از hash اعمال شود و در Config خارج از DB بماند.
- تغییر OPTIONS باعث نیاز به rehash می‌شود؛ migration را تدریجی انجام دهید (هر لاگین).
- لاگ کردن رمز ورودی در هر لایه (logger، error handler) ممنوع است.
- reset password با توکن یک‌بارمصرف از scaffolds/crypto.php::randomToken — نه با سؤال امنیتی.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ مسیر کدی md5/sha1/salt ثابت برای رمز عبور ندارد (grep شده)
- [ ] مسیر rehash در لاگین پیاده و تست شده

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.password-hash.php
- https://www.php.net/manual/en/function.password-verify.php
- https://cheatsheetseries.owasp.org/cheatsheets/Password_Storage_Cheat_Sheet.html
