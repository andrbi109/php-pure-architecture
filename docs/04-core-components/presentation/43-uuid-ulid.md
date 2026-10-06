# C-43 — UUID / ULID Generator

## 1. هدف (Purpose)
تولید شناسه‌های یکتا با PHP خالص: **ULID** زمان‌محور و مرتب‌پذیر با ۴۸ بیت timestamp و ۸۰ بیت تصادفی در الفبای Crockford Base32، و **UUID نسخه‌ی ۴** بر پایه‌ی `random_bytes` — به‌همراه جدول مقایسه برای انتخاب درست. Scaffold مرجع: «scaffolds/ulid.php» (کلاس `Pure\Utils\Ulid`).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `declare(strict_types=1);`
- scaffold مرجع «scaffolds/ulid.php» — متدهای `ulid()/uuid4()/isUlid()`؛ استفاده به‌عنوان کلید رکورد با C-15 (Repository)

## 3. مفهوم (Concept)
- **ULID** = ۴۸ بیت زمان (میلی‌ثانیه) + ۸۰ بیت تصادفی؛ در ۲۶ کاراکتر Crockford Base32 ذخیره می‌شود و الفبایش فاقد `I, L, O, U` است تا خواندن اشتباه (`1↔I`, `0↔O`) کم شود.
- مرتب‌سازی لغوی ULID ≈ ترتیب زمانی؛ در ایندکس B-tree ردیف‌های جدید در انتهای صفحه‌ی ذخیره می‌شوند (Page Split کمتر).
- **UUID v4** کاملاً تصادفی است (۱۲۲ بیت تصادفی + نسخه/variant)؛ ترتیب زمانی ندارد.
- مقایسه‌ی شناسه‌ها با `hash_equals` برای موارد حساس و با مقایسه‌ی عادی برای کلیدهای معمولی انجام می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | ULID | UUID v4 | Auto Increment INT |
|---|---|---|---|
| طول رشته‌ای | ۲۶ کاراکتر | ۳۶ کاراکتر | ۱ تا چند رقم |
| ترتیب زمانی | بله (تا ms) | خیر | بله |
| تصادفی بودن | ۸۰ بیت | ۱۲۲ بیت | خیر |
| عملکرد ایندکس B-tree | عالی | پراکندگی بالا | عالی |
| قابل تولید در چند نود | بله | بله | خیر (نیازمند متمرکز) |
| افشای زمان ساخت | بله (نکته حریم خصوصی، دقت تا میلی‌ثانیه) | خیر | از طریق رکورد |

مقایسه با جایگزین: UUID v4 ساده و فراگیر است اما ایندکس‌های بزرگ را پراکنده می‌کند؛ ULID همان یکتایی را با مرتب‌پذیری زمانی می‌دهد و کوتاه‌تر است. Auto Increment در یک نود سریع‌ترین است اما تولید توزیع‌شده و مهاجرت را سخت می‌کند.

## 5. طراحی (Design)
- کلاس `final` با متدهای استاتیک؛ هیچ state ندارد و Thread-safe است.
- `ulid()`: بخش زمان با شیفت‌بیت روی ۱۰ کاراکتر (۵۰ بیت) و بخش تصادفی از `random_bytes(10)` با تبدیل بیت به ۱۶ کاراکتر.
- `uuid4()`: ۱۶ بایت تصادفی؛ بایت ششم با ماسک به نسخه‌ی ۴ و بایت هشتم به variant استاندارد RFC 4122 تنظیم می‌شود.
- `isUlid()`: طول ۲۶ و مطابقت با الگوی Crockford (حروف کوچک هم مجاز).
- تصادفی بودن فقط از `random_bytes` تأمین می‌شود؛ هیچ `rand()`/`mt_rand()`/`uniqid()` در کد نیست.

## 6. پیاده‌سازی (Implementation)
فایل کامل `src/Pure/Utils/Ulid.php` (هم‌راستا با scaffold):

```php
<?php
declare(strict_types=1);

namespace Pure\Utils;

/** شناسه‌های یکتا: ULID زمان‌محور و UUID v4 — تصادفی فقط از random_bytes */
final class Ulid
{
    /** الفبای Crockford Base32 — بدون I, L, O, U */
    private const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** تولید ULID: ۴۸ بیت زمان (میلی‌ثانیه) + ۸۰ بیت تصادفی، طول ۲۶ */
    public static function ulid(): string
    {
        $ts = (int) (microtime(true) * 1000);
        $timePart = '';
        for ($i = 9; $i >= 0; $i--) { // ۱۰ کاراکتر × ۵ بیت (۲ بیت ابتدایی صفر)
            $timePart = self::CROCKFORD[($ts >> ($i * 5)) & 0x1F] . $timePart;
        }
        // ۸۰ بیت تصادفی: هر بایت به بیت‌بِد تبدیل و پنج‌تایی خوانده می‌شود
        $bin = '';
        foreach (str_split(random_bytes(10)) as $byte) {
            $bin .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $randomPart = '';
        for ($i = 0; $i < 16; $i++) { // ۱۶ کاراکتر × ۵ بیت = ۸۰ بیت
            $randomPart .= self::CROCKFORD[(int) bindec(substr($bin, $i * 5, 5))];
        }
        return $timePart . $randomPart;
    }

    /** UUID نسخه ۴ از random_bytes — مطابق RFC 4122 */
    public static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40); // نسخه‌ی ۴
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80); // variant استاندارد
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    /** اعتبارسنجی شکل ULID: طول ۲۶ و الفبای Crockford (حروف کوچک مجاز) */
    public static function isUlid(string $s): bool
    {
        return strlen($s) === 26
            && preg_match('/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]+$/', $s) === 1;
    }
    /** استخراج timestamp میلی‌ثانیه از ۱۰ کاراکتر اول ULID */
    public static function decodeTimestamp(string $ulid): ?int
    {
        if (!self::isUlid($ulid)) {
            return null;
        }
        $ts = 0;
        foreach (str_split(strtoupper(substr($ulid, 0, 10))) as $ch) {
            $ts = ($ts << 5) | (int) strpos(self::CROCKFORD, $ch);
        }
        return $ts;
    }
    /** مقایسه‌ی زمان‌ثابت دو مقدار محرمانه — همیشه hash_equals نه === */
    public static function equals(string $a, string $b): bool
    {
        return hash_equals($a, $b);
    }
}
```

## 7. مثال استفاده (Usage)
```php
use Pure\Utils\Ulid;

$id = Ulid::ulid();     // کلید رکورد: مرتب‌پذیر زمانی
var_dump(Ulid::isUlid($id));
var_dump(Ulid::decodeTimestamp($id));
var_dump(Ulid::uuid4());
```

اجرا با `bin/php` و خروجی انتظاری:

```
$ bin/php -r 'require "src/autoload.php";
$id = Pure\Utils\Ulid::ulid();
echo $id, PHP_EOL, strlen($id), PHP_EOL;
var_dump(Pure\Utils\Ulid::isUlid($id));
echo Pure\Utils\Ulid::uuid4(), PHP_EOL;'
01JXXXXXXXXXXXXXXXXXXXXXXX
26
bool(true)
3f2b8c1a-9d4e-4b7f-a1c2-5e6f70891234
```

نمونه‌ی SQL استفاده به‌عنوان کلید: `CREATE TABLE posts (id CHAR(26) PRIMARY KEY, …)` — درج ULID تازه یعنی ردیف جدید در انتهای ایندکس.

## 8. محدودیت‌ها و هشدارها (Limitations)
- دو ULID در همان میلی‌ثانیه فقط با بخش تصادفی متمایز می‌شوند؛ ULID زمانِ ایجاد را افشا می‌کند — اگر این حساس است، UUID v4 بگیرید.
- `decodeTimestamp` فقط شکل ULID را می‌سنجد؛ معنا و منبع شناسه را برنامه باید تضمین کند.
- حروف ULID حتماً به‌صورت `CHAR(26)` ذخیره شود؛ `VARCHAR` طول متغیر ایندکس را کند می‌کند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (تصادفی فقط از random_bytes + hash_equals)
- [ ] بدون rand/mt_rand/uniqid در کل کد تولید شناسه

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.random-bytes.php
- https://www.php.net/manual/en/function.hash-equals.php
- https://www.php.net/manual/en/function.microtime.php
- https://www.php.net/manual/en/function.bin2hex.php
