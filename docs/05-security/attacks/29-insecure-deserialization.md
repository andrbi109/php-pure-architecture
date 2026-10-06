# S-29 — Insecure Deserialization

> پوشه‌ی حملات امنیتی · سطح خطر: حیاتی (Critical) · OWASP A08:2021 — Software and Data Integrity Failures

## 1. هدف (Purpose)
ممنوع‌سازی deserialization ناامن روی ورودی کاربر. خط پایه: داده‌ی کنترل‌شده‌ی کاربر فقط با `json_decode` (به‌همراه اعتبارسنجی ساختاری) باز می‌شود؛ `unserialize` روی داده‌ی غیرقابل‌اعتماد در هر شکل ممنوع است.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولدها: `scaffolds/validator.php` (`Pure\Validation\Validator`)، `scaffolds/cache.php` (`Pure\Infra\FileCache`).
- آشنایی با DTO و `declare(strict_types=1)` (ADR-0006) برای نگهداشت داده‌ی بازشده.
- خط پایه‌ی SQL: Prepared Statement (سند S-11) — چون خروجی deserialize اغلب به DB می‌رود.

## 3. مفهوم (Concept)
`unserialize` اشیای PHP را می‌سازد. با ورودی مهاجم، زنجیره‌ای از `__wakeup/__destruct/__toString` («gadget») در کلاس‌های موجود اجرا می‌شود و پیامد آن RCE، خواندن فایل یا SQLi است. مفهوم «phishing gadget» نیز همین‌جاست: شیء بازسازی‌شده می‌تواند داده‌ی نمایشی آلوده حمل کند که در صفحه‌ی بعدی قربانی را فریب می‌دهد.
- حتی `unserialize($x, ['allowed_classes' => false])` اشیاء را نمی‌سازد، اما هنوز داده را اعتماد می‌کند و منطق برنامه را دور می‌زند؛ فقط «کم‌خطرتر» است نه «امن».
- ریسک موازی: `phar://` در عملیات فایل می‌تواند متادیتای PHAR را unserialize کند؛ `phar` stream wrapper روی ورودی کاربر بسته نگه داشته شود.
- JSON به‌طور ذاتی داده‌ی غیرفعال (string/int/array) می‌سازد و هیچ کد اجرا نمی‌کند — به همین دلیل انتخاب خط پایه است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | اجرای کد هنگام بازکردن | اعتبارسنجی ساختاری | وضعیت |
|---|---|---|---|
| `json_decode(..., true)` + Validator | هیچ | آسان و صریح | ✅ خط پایه |
| `unserialize(..., ['allowed_classes' => false])` | هیچ (اما داده‌ی اعتمادشده) | ضعیف | ⚠️ فقط داده‌ی داخلی امضاشده |
| `unserialize($userInput)` | بله — POP gadget | تقریباً هیچ | ❌ ممنوع مطلق |
| رمزنگاری + `unserialize` (blob امضاشده) | بله اگر کلید لو برود | ضعیف | ❌ به‌جای آن JSON+HMAC |
| کتابخانه‌ی خارجی (igbinary و مانند آن) | — | — | ❌ نقض ADR-0001 |

مقایسه با جایگزین: «امضا کردن payload و بعد unserialize» راه‌حل ظاهری است؛ فاش‌شدن کلید یا باگ در مسیر امضا، مسیر RCE را زنده نگه می‌دارد. JSON+HMAC (`Crypto::hmacSign/hmacVerify` در `scaffolds/crypto.php`) همان درستی‌داشت را می‌دهد بدون سطح حمله‌ی اشیاء.

## 5. طراحی (Design)
- قاعده‌ی ۱: مرز ورودی → فقط `json_decode($raw, true, 512, JSON_THROW_ON_ERROR)`.
- قاعده‌ی ۲: بعد از decode، ساختار با `Validator` چک می‌شود (فیلدهای مجاز، نوع‌ها، اندازه‌ها) و به یک readonly DTO مپ می‌شود.
- قاعده‌ی ۳: اگر ادغام‌پذیری دودویی لازم است (کوکی «سبد خرید» یا توکن remember-me)، payload ساخته‌شده‌ی خودمان را با `Crypto::hmacSign` امضا و در خواندن با `hmacVerify` کنترل کنید؛ محتواش باز هم JSON است، نه serialize.
- قاعده‌ی ۴: کش فایل‌محور (`FileCache`) از serialize استفاده می‌کند؛ کلیدها هرگز از ورودی کاربر ساخته نمی‌شوند و فایل‌ها فقط توسط خود برنامه نوشته می‌شوند — دامنه‌ی استفاده محدود و مستند.

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — unserialize روی ورودی کاربر
$cart = unserialize($_COOKIE['cart'] ?? '');
// دلیل خطر: payload دست‌ساز مثل O:7:"Logger":1:{s:4:"file";s:11:"/etc/passwd";}
// می‌تواند در __destruct یا __wakeup کلاس‌های پروژه/کد شخص ثالث اجرا شود (POP chain)
// و یا شیءِ حاوی محتوای فریبنده («phishing gadget») تولید کند.
```

```php
// ✅ امن — JSON + اعتبارسنجی ساختاری + DTO
use Pure\Validation\Validator;

final readonly class CartItem {
    public function __construct(public string $sku, public int $qty) {}
}
function decodeCart(string $rawJson): array {
    $data = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
    $v = (new Validator)->rules(['*.sku' => 'required|string|max:64', '*.qty' => 'required|int|min:1|max:99']);
    if (!$v->validate($data)) { throw new InvalidArgumentException('cart invalid'); }
    return array_map(fn($r) => new CartItem($r['sku'], (int)$r['qty']), $data);
}
// دلیل امن بودن: json_decode هیچ شیء/کدی نمی‌سازد؛ Validator فقط فیلدهای
// مجاز را می‌پذیرد؛ DTO نوع‌های نهایی را قفل می‌کند (extra keys دور ریخته می‌شوند).
```

## 7. مثال استفاده (Usage)
از ریشه‌ی پروژه با `bin/php`:
```bash
$ bin/php -r 'var_dump(json_decode("{\"sku\":\"A1\",\"qty\":2}", true));'
array(2) { ["sku"]=> string(2) "A1" ["qty"]=> int(2) }
$ bin/php -r 'var_dump(json_decode("O:7:\"Logger\":1:{s:4:\"file\";s:11:\"/etc/passwd\";}", true));'
NULL   ← payload شیء در JSON اصلاً ساختار معتبر ندارد و بی‌اثر می‌ماند
$ bin/php -r '$a = json_decode($_SERVER["argv"][1] ?? "{}", true); var_dump(is_array($a));' \
  '{"sku":"X","qty":"3"}'
bool(true)
```
خروجی انتظاری: داده‌ی JSON فقط به آرایه‌ی خنثی تبدیل می‌شود؛ هیچ مسیر اجرای کدی از ورودی باز نیست.

## 8. محدودیت‌ها و هشدارها (Limitations)
- JSON نوع‌ها را حفظ نمی‌کند؛ اعداد باید بعد از decode صریحاً cast و بازه‌بندی شوند (وگرنه خطای منطقی/از-جمله Mass Assignment در سند S-36).
- برای اشیای واقعاً پیچیده، همیشه serialization داخلی + HMAC روی خودِ JSON را ترجیح دهید؛ هرگز برای سازگاری نسخه، schema را آزاد نگذارید.
- `php_unserialize_filter` / `session.serialize_handler` را تغییر ندهید؛ session پیش‌فرض PHP هم روی serialize است — session data هرگز از ورودی کاربر ساخته نمی‌شود.
- اسکن کد باید `unserialize(` را در مسیرهایی که ورودی کاربر می‌رسد علامت بزند.
- در فشرده‌سازی/ذخیره‌سازی داخلی (کش فایل‌محور)، مسیر فایل از کلید کنترل‌شده ساخته می‌شود؛ ورودی کاربر هرگز به مسیر فایل serialize نشده نمی‌رسد (پیوند با سند S-26).
- خروجی `json_decode` را هرگز بدون شناخت schema به مسیرهای حساس (مجوز، قیمت، مسیر فایل) ندهید؛ این پیش‌شرط طراحی هر endpoint جدید است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ `unserialize` روی ورودی کاربر در کد وجود ندارد

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.unserialize.php
- php.net: https://www.php.net/manual/en/book.json.php
- OWASP: https://owasp.org/www-community/vulnerabilities/PHP_Object_Injection
- OWASP Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Deserialization_Cheat_Sheet.html
