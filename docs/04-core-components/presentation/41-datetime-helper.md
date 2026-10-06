# C-41 — Date/Time Helper

## 1. هدف (Purpose)
کمکی یکپارچه برای کار با تاریخ و زمان بر پایه‌ی `DateTimeImmutable`: قاعده‌ی «ذخیره در UTC، نمایش در Asia/Tehran»، قالب‌های استاندارد نمایش، محاسبه‌ی اختلاف انسانی و شمار روزها، با هشدار صریح درباره‌ی دام‌های timezone در PHP.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `declare(strict_types=1);` و آشنایی مقدماتی با `DateTimeImmutable`/`DateTimeZone`
- در صورت نمایش رکوردهای پایگاه‌داده، C-12 (PDO Factory)

## 3. مفهوم (Concept)
- **Immutable**: هر تغییر (`add`, `setTimezone`, …) شیء **جدید** برمی‌گرداند؛ آبجکت مشترک به‌اشتباه جهش نمی‌کند.
- **قاعده‌ی طلایی**: ذخیره‌سازی و مقایسه همیشه UTC؛ نمایش همیشه در منطقه‌ی کاربر (`Asia/Tehran`, UTC+03:30).
- **دام timezone**: توابع `date()`/`strtotime()` به تنظیم ini وابسته‌اند و بین سرورها فرق می‌کنند؛ همیشه timezone صریح بدهید و از نام منطقه استفاده کنید نه offset ثابت (ایران از ۲۰۲۲ ساعت تابستانی ندارد).
- `diff()` شیء `DateInterval` می‌دهد و `%r%a` تعداد روز با علامت را می‌دهد.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | DateTimeImmutable (این سند) | DateTime mutable | timestamp int (Unix) |
|---|---|---|---|
| ایمنی تغییر ناخواسته | بله (شیء جدید) | خیر — سوءاستفاده آسان | بله |
| timezone-aware | کامل | کامل | خیر (همیشه UTC) |
| قالب‌بندی | `format()` غنی | همان | دستی |

جایگزین، نگه‌داشتن timestamp خام است؛ ساده اما همه‌ی قالب‌بندی و منطقه‌ی زمانی را به هر نقطه‌ی کد واگذار می‌کند و دامِ محلی‌سازی را می‌سازد. Helper متمرکز، این منطق را یک‌بار و درست می‌نویسد.

## 5. طراحی (Design)
- کلاس `final` با متدهای استاتیک خالص؛ هیچ state سراسری وجود ندارد.
- ثابت `TZ_TEHRAN = 'Asia/Tehran'` و UTC صریح در همه‌ی تبدیل‌ها.
- `fromDb()` رشته‌ی پایگاه‌داده را UTC فرض می‌کند؛ `toDb()` همیشه رشته‌ی UTC تحویل می‌دهد.
- `format()` فقط با کلیدهای امن از آرایه‌ی FORMATS کار می‌کند؛ کلید ناشناخته به `datetime` برمی‌گردد.

## 6. پیاده‌سازی (Implementation)
فایل کامل `src/Pure/Utils/DateHelper.php`:

```php
<?php
declare(strict_types=1);

namespace Pure\Utils;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** کمکی تاریخ/زمان: ذخیره UTC، نمایش Tehran، قالب استاندارد و اختلاف انسانی */
final class DateHelper
{
    public const TZ_TEHRAN = 'Asia/Tehran';

    /** قالب‌های مجاز نمایش — کلید ⇒ الگوی format() */
    private const FORMATS = [
        'date'     => 'Y/m/d',
        'time'     => 'H:i',
        'datetime' => 'Y/m/d H:i',
        'db'       => 'Y-m-d H:i:s',
    ];

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
    /** تبدیل برای نمایش به منطقه‌ی تهران (+03:30) */
    public static function toTehran(DateTimeImmutable $dt): DateTimeImmutable
    {
        return $dt->setTimezone(new DateTimeZone(self::TZ_TEHRAN));
    }
    /** ورودی رشته‌ی پایگاه‌داده — همیشه UTC فرض می‌شود */
    public static function fromDb(string $sqlDate): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($sqlDate, new DateTimeZone('UTC'));
        } catch (\Exception $e) {
            throw new RuntimeException('تاریخ نامعتبر: ' . $sqlDate, 0, $e);
        }
    }
    /** خروجی برای ذخیره — همیشه رشته‌ی UTC */
    public static function toDb(DateTimeImmutable $dt): string
    {
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
    /** قالب‌بندی نمایشی با کلید امن — خروجی برای HTML باید escape شود */
    public static function format(DateTimeImmutable $dt, string $key = 'datetime'): string
    {
        return self::toTehran($dt)->format(self::FORMATS[$key] ?? self::FORMATS['datetime']);
    }

    /** اختلاف انسانی فارسی — همین‌حالا / دقیقه / ساعت / روز / تاریخ */
    public static function humanDiff(DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        $s = abs($to->getTimestamp() - $from->getTimestamp());
        return match (true) {
            $s < 60      => 'همین حالا',
            $s < 3600    => ((int) floor($s / 60)) . ' دقیقه پیش',
            $s < 86400   => ((int) floor($s / 3600)) . ' ساعت پیش',
            $s < 2592000 => ((int) floor($s / 86400)) . ' روز پیش',
            default      => self::format($to, 'date'),
        };
    }

    /** فاصله بر حسب روز با علامت (منفی = گذشته) */
    public static function diffDays(DateTimeImmutable $a, DateTimeImmutable $b): int
    {
        return (int) $a->diff($b)->format('%r%a');
    }

    /** شروع روز در منطقه‌ی تهران */
    public static function startOfDay(DateTimeImmutable $dt): DateTimeImmutable
    {
        return self::toTehran($dt)->setTime(0, 0);
    }
}
```

### جدول فرمت‌ها (کلید ⇒ الگو ⇒ نمونه‌ی خروجی)
| کلید | الگو | نمونه‌ی خروجی |
|---|---|---|
| `date` | `Y/m/d` | `2025/08/23` |
| `time` | `H:i` | `14:30` |
| `datetime` | `Y/m/d H:i` | `2025/08/23 14:30` |
| `db` | `Y-m-d H:i:s` | `2025-08-23 11:00:00` (UTC) |

## 7. مثال استفاده (Usage)
```php
$created = Pure\Utils\DateHelper::fromDb('2025-08-23 07:30:00'); // از پایگاه‌داده (UTC)
echo Pure\Utils\DateHelper::format($created, 'datetime');        // نمایش تهران
echo Pure\Utils\DateHelper::humanDiff($created, Pure\Utils\DateHelper::now());
echo Pure\Utils\DateHelper::toDb(Pure\Utils\DateHelper::now());  // ذخیره‌ی UTC
```

اجرا با `bin/php` و خروجی انتظاری:

```
$ bin/php -r 'require "src/autoload.php";
$d = Pure\Utils\DateHelper::fromDb("2025-08-23 07:30:00");
echo Pure\Utils\DateHelper::format($d, "datetime"), PHP_EOL;
echo Pure\Utils\DateHelper::diffDays($d, $d->modify("+3 day")), PHP_EOL;'
2025/08/23 11:00
3
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- تبدیل شمسی (جلالی) در این Helper نیست؛ نیازمند الگوریتم جداگانه است و گسترش بعدی سند است.
- `humanDiff` فقط تا ماه را کلمه‌ای می‌دهد؛ سپس تاریخ عددی چاپ می‌شود.
- رشته‌ی تاریخ از کاربر را قبل از `fromDb()` با اعتبارسنجی سمت سرور بسنجید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (UTC صریح + کلیدهای فرمت whitelist)
- [ ] هیچ استفاده‌ی mutable از DateTime در کد باقی نمانده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/class.datetimeimmutable.php
- https://www.php.net/manual/en/datetime.format.php
- https://www.php.net/manual/en/datetime.diff.php
