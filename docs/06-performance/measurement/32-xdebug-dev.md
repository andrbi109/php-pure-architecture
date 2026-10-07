# P-32 — Xdebug (فقط در Development)

## 1. هدف (Purpose)
استفاده‌ی ایمن از Xdebug برای سه کار: **Profiler** (کدام تابع گلوگاه است)، **Trace** (مسیر اجرا و تخصیص حافظه) و **Debug** (breakpoint/step) — منحصراً در محیط Development. این سند نصب و مفاهیم را پوشش می‌دهد و قاعده‌ی مطلق می‌گذارد: **Xdebug هرگز وارد production نمی‌شود**.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `bin/php` (dev)؛ phpize/سورس برای بیلد conceptual (environment-setup گام ۵)
- خواندن P-28 و P-30 برای جایگاه Xdebug در کنار profiling دستی

## 3. مفهوم (Concept)
- **Profiler**: با `xdebug.mode=profile`، Xdebug فایل cachegrind برای هر درخواست می‌نویسد؛ در kcachegrind/qcachegrind باز می‌شود و «Self Cost / Inclusive Cost» هر تابع را نشان می‌دهد — پاسخ به «کل زمان کجا رفت؟».
- **Trace**: `xdebug.mode=trace` هر فراخوانی تابع با زمان و حافظه را ثبت می‌کند؛ برای یافتن فراخوانی‌های تکراری و نشت حافظه‌ی تابعی (P-30) مفید است ولی فایل‌ها بزرگ می‌شوند.
- **Debug**: با `xdebug.mode=debug` و DBGP روی پورت 9003؛ IDE (VSCode) با `pathMappings` به sandbox وصل می‌شود. `xdebug.client_host=host.docker.internal` معادل sandbox است.
- **چرا هرگز production**: حتی با mode خاموش، اکستنشن لودشده overhead ثابت دارد؛ به‌علاوه سطح حمله (پورت debug) و فایل‌های trace با داده‌ی حساس. خط مبنای این مخزن: اکستنشن صرفاً در پروفایل dev بیلد/لود می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| mode | خروجی | overhead | نگهداری | محیط مجاز |
|---|---|---|---|---|
| profile | فایل cachegrind | سنگین (~۱۰x) | فایل‌های بزرگ per request | فقط dev |
| trace | فایل trace متن | خیلی سنگین | خیلی بزرگ — چرخشی | فقط dev |
| debug | session DBGP | متوسط | پورت باز + IDE | فقط dev |
| develop | پیام‌های بهتر var_dump | کم | بدون فایل | فقط dev |
| هیچ (production) | — | صفر | — | الزامی در production |

مقایسه با جایگزین: Profiler دستی (P-28) بدون overhead و بدون نصب است ولی فقط جاهایی که خودتان نشانه‌گذاری کنید؛ Xdebug همه‌ی توابع را می‌پوشاند اما فقط در dev. Opcache control (php.net) جایگزین debug نیست بلکه مکمل عملکرد است.

## 5. طراحی (Design)
- سه‌لایه‌ی محیطی: dev (xdebug فعال با flg محیطی)، CI (بدون xdebug تا benchmark تمیز بماند)، production (اکستنشن اصلاً لود نمی‌شود).
- guard در bootstrap: اگر اکستنشن لود شده و محیط production بود، اجرا با خطا متوقف شود — دفاع در عمق حتی در برابر پیکربندی اشتباه سرور.
- خواندن cachegrind مفهومی: هر بلوک `fn=(name)` با `cost line self inclusive`؛ گره ریشه `main()`؛ مرتب‌سازی بر Self Cost گلوگاه واقعی را می‌دهد.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Infra;

/** گارد Xdebug: تضمین می‌کند اکستنشن فقط در محیط dev لود شده باشد */
final class XdebugGuard
{
    /** آیا اکستنشن فعال است؟ (مفهومی: php.ini یا -dzend_extension) */
    public static function loaded(): bool
    {
        return extension_loaded('xdebug');
    }

    /** بررسی مجاز بودن — در production با xdebug باید fail-fast کرد */
    public static function assertDevOnly(string $env): void
    {
        if (self::loaded() && $env === 'production') {
            // پیام عمومی؛ جزئیات زیرساخت افشا نشود
            throw new \RuntimeException('Xdebug در production مجاز نیست — از بیلد بدون اکستنشن استفاده کنید');
        }
    }

    /** وضعیت فعال بودن modeها بر اساس ini — مفهومی برای گزارش dev */
    public static function modes(): array
    {
        if (!self::loaded()) {
            return ['profile' => false, 'trace' => false, 'debug' => false];
        }
        $mode = (string) (ini_get('xdebug.mode') ?: '');
        return [
            'profile' => str_contains($mode, 'profile'),
            'trace'   => str_contains($mode, 'trace'),
            'debug'   => str_contains($mode, 'debug'),
        ];
    }
}
```

## 7. مثال استفاده (Usage)
```bash
# نصب مفهومی (فقط dev): بیلد اکستنشن از سورس و لود موقت با فلگ — بدون تغییر php.ini سرور
bin/php -dzend_extension=xdebug.so -dxdebug.mode=profile public/index.php
# خواندن مفهومی cachegrind: فایل‌ها در xdebug.output_dir؛ باز کردن در qcachegrind (خارج از اپ)
bin/php scripts/verify-php-env.php   # اطمینان: production بدون xdebug سبز است
```
```php
<?php
declare(strict_types=1);
require __DIR__ . '/xdebug-guard.php';
Pure\Infra\XdebugGuard::assertDevOnly(getenv('APP_ENV') ?: 'dev');
print_r(Pure\Infra\XdebugGuard::modes()); // خروجی انتظاری dev: profile:true ...
```
خروجی انتظاری (dev با mode=profile):
```
Array ( [profile] => 1 [trace] => [debug] => )
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- نتایج profile با Xdebug «نسبی» است نه مطلق؛ خودش زمان را چند برابر می‌کند — رتبه‌بندی توابع معتبر، اعداد خام نه (اعداد مطلق در sandbox بی‌معنا).
- trace فایل‌های چندصدهمگابایتی تولید می‌کند؛ برای یک درخواست کوتاه و با چرخش فعال کنید.
- debug با `php -S` تک‌نخی، کل سرور را حین breakpoint متوقف می‌کند — طبیعی است اما تست بار هم‌زمان اجرا نکنید.
- نسخه‌ی Xdebug باید با نسخه‌ی PHP بیلد شود؛ هر ارتقای `bin/php` نیاز به بیلد مجدد دارد (پردازش‌ها ephemeral، فایل‌ها ماندگار).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] fail-fast در production + اکستنشن هرگز در بیلد production لود نمی‌شود

## 10. منابع و ارجاعات (References)
- php.net — extension_loaded: https://www.php.net/manual/en/function.extension-loaded.php
- php.net — ini_get: https://www.php.net/manual/en/function.ini-get.php
- php.net — OPcache: https://www.php.net/manual/en/book.opcache.php
