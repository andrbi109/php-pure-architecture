# C-42 — String / Array Utilities

## 1. هدف (Purpose)
مجموعه‌ی ابزارهای سبک رشته و آرایه: تولید slug سازگار با فارسی، رشته‌ی تصادفی امن با `random_bytes`، تبدیل نام‌گذاری (camel/snake/kebab/title) و دسترسی به آرایه‌های تودرتو با مسیر نقطه‌ای (dot notation) — بدون هیچ کتابخانه‌ی کمکی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `declare(strict_types=1);`، فعال‌بودن `mbstring` و scaffold مرجع «scaffolds/ulid.php» برای شناسه‌های یکتا

## 3. مفهوم (Concept)
- **Slug**: تبدیل «سلام دنیا Hello» به «سلام-دنیا-hello» برای URL؛ حذف نیم‌فاصله و کشیده و کاراکترهای غیرحرف.
- **Random امن**: توکن‌ها فقط با `random_bytes` ساخته می‌شوند؛ `md5(uniqid())` یا `rand()` هرگز برای رمزنگاری مجاز نیستند و مقایسه‌ی توکن‌های محرمانه فقط با `hash_equals` انجام می‌شود.
- **Case conversion و Dot notation**: هم‌خوانی نام‌ها بین DB/PHP/فرانت (`userProfile` ↔ `user_profile`) و خواندن/نوشتن آرایه‌ی تودرتو با `Arr::get($cfg, 'db.host')`.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | توابع داخلی سبک (این سند) | کتابخانه‌ی helper کامل | کد تکراری در هر پروژه |
|---|---|---|---|
| وابستگی | صفر | Composer | صفر |
| یکنواختی رفتار | بله — یک نقطه حقیقت | بله | خیر |
| حجم کد حفظ‌شده | ~۱۰۰ خط | هزاران خط | نامعلوم |

جایگزین، کتابخانه‌ی helperهای حجیم است؛ با سیاست وابستگی صفر ناسازگار است و اغلب فقط چند تابعش استفاده می‌شود. نسخه‌ی سبک، همان نیازهای واقعی را با رفتار قابل‌پیش‌بینی می‌پوشاند.

## 5. طراحی (Design)
- دو کلاس `final` با متدهای استاتیک خالص: `Str` و `Arr`؛ هیچ state وجود ندارد.
- همه‌ی توابع رشته‌ای با پشتیبانی UTF-8 (`mb_*` و الگوی `u`) نوشته شده‌اند.
- `token()` خروجی URL-safe با Base64 و حذف `=` می‌دهد (پیش‌فرض ۳۲ بایت)؛ مقادیر هنگام چاپ با `htmlspecialchars(ENT_QUOTES, 'UTF-8')` escape می‌شوند.

## 6. پیاده‌سازی (Implementation)
فایل کامل `src/Pure/Utils/Str.php`:

```php
<?php
declare(strict_types=1);

namespace Pure\Utils;

/** ابزارهای رشته‌ای: slug فارسی، رشته‌ی تصادفی امن، تبدیل نام‌گذاری */
final class Str
{
    /** slug سازگار با فارسی: نیم‌فاصله و کشیده حذف، بقیه به خط‌تیره */
    public static function slug(string $text, int $maxLen = 80): string
    {
        $text = trim(mb_strtolower($text, 'UTF-8'));
        $text = str_replace(['‌', 'ـ'], '', $text); // حذف نیم‌فاصله و کشیده
        $text = (string) preg_replace('/[^\p{L}\p{Nd}]+/u', '-', $text);
        return mb_substr(trim($text, '-'), 0, $maxLen, 'UTF-8');
    }
    public static function token(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
    public static function equals(string $a, string $b): bool
    {
        return hash_equals($a, $b);
    }
    /** user_profile-name ⇒ userProfileName */
    public static function camel(string $s): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $s))));
    }
    /** userProfile ⇒ user_profile */
    public static function snake(string $s): string
    {
        return strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $s));
    }
    /** userProfile ⇒ user-profile */
    public static function kebab(string $s): string
    {
        return str_replace('_', '-', self::snake($s));
    }
    public static function title(string $s): string
    {
        return mb_convert_case(str_replace(['-', '_'], ' ', $s), MB_CASE_TITLE, 'UTF-8');
    }
}
```

فایل کامل `src/Pure/Utils/Arr.php`:

```php
<?php
declare(strict_types=1);

namespace Pure\Utils;

/** ابزارهای آرایه‌ای: خواندن و نوشتن با مسیر نقطه‌ای */
final class Arr
{
    public static function get(array $array, string $path, mixed $default = null): mixed
    {
        $cur = $array;
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) { return $default; }
            $cur = $cur[$seg];
        }
        return $cur;
    }

    /** نوشتن مقدار در مسیر نقطه‌ای — آرایه‌ی جدید برمی‌گردد (بدون mutation ورودی) */
    public static function set(array $array, string $path, mixed $value): array
    {
        $out = $array;
        $ref =& $out;
        foreach (explode('.', $path) as $seg) {
            if (!isset($ref[$seg]) || !is_array($ref[$seg])) { $ref[$seg] = []; }
            $ref =& $ref[$seg];
        }
        $ref = $value;
        return $out;
    }
}
```

### جدول توابع
| تابع | ورودی نمونه | خروجی نمونه |
|---|---|---|
| `Str::slug` | `«سلام دنیا Hello!»` | `سلام-دنیا-hello` |
| `Str::token(32)` | — | ۴۳ کاراکتر URL-safe از `random_bytes` |
| `Str::camel / snake / kebab / title` | `user_profile-name` | `userProfileName` / `user_profile` / `user-profile` / `User Profile Name` |
| `Arr::get` | `['db'=>['host'=>'x']], 'db.host'` | `x` |
| `Arr::set` | مسیر `a.b.c` | آرایه‌ی جدید |

## 7. مثال استفاده (Usage)
```php
echo Pure\Utils\Str::slug('سلام دنیا Hello!');
$cfg = Pure\Utils\Arr::set([], 'db.host', 'localhost');
var_dump(Pure\Utils\Arr::get($cfg, 'db.host'));
```

اجرا با `bin/php` و خروجی انتظاری:

```
$ bin/php -r 'require "src/autoload.php";
echo Pure\Utils\Str::slug("سلام دنیا Hello!"), PHP_EOL;
$c = Pure\Utils\Arr::set([], "db.host", "127.0.0.1");
var_dump(Pure\Utils\Arr::get($c, "db.host"));'
سلام-دنیا-hello
string(9) "127.0.0.1"
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `slug` به‌جای transliteration، حروف غیرحرف را حذف می‌کند؛ برای URL فارسی مطلوب است، برای حروف خاص لاتین نه.
- `Arr` مسیر حاوی کلید عددی را می‌خواند اما «append» ندارد؛ توکن‌ها هرگز با `===` مقایسه نمی‌شوند — فقط `Str::equals`.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes + hash_equals؛ بدون rand/uniqid)
- [ ] هیچ تابع ممنوعی (eval/exec/…) در کد استفاده نشده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.random-bytes.php
- https://www.php.net/manual/en/function.hash-equals.php
- https://www.php.net/manual/en/function.mb-convert-case.php
