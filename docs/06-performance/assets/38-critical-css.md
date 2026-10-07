# P-38 — Critical CSS

## 1. هدف (Purpose)
حذف مسدودکنندگی رندر توسط CSS: استخراج و **Inline کردن CSS حیاتی** (قواعد بالای صفحه) در خود HTML، و بارگذاری کل stylesheet به‌صورت **غیرمسدودکننده** (`rel=preload` + `onload`) با fallback برای مرورگرهای بدون JS. نتیجه: First Paint سریع‌تر بدون FOUC.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و scaffold `view.php` (View Template Engine) — اجرا با `bin/php`
- سند P-37 برای نسخه‌بندی و cache بلندمدت stylesheet اصلی

## 3. مفهوم (Concept)
- **مسدودکنندگی رندر**: `<link rel="stylesheet">` در `<head>`، رندر را تا دانلود/پارس کل CSS متوقف می‌کند؛ حجم اصلی stylesheet به First Paint تبدیل می‌شود حتی اگر ۹۰٪ قواعدش برای بالای صفحه لازم نباشد.
- **Critical CSS**: زیرمجموعه‌ی کوچک قواعد لازم برای نمای اول (تایپوگرافی پایه، layout هدر، رنگ پس‌زمینه) که مستقیماً در `<style>` inline می‌شود — بدون درخواست شبکه.
- **بارگذاری غیرمسدودکننده**: کل stylesheet با `rel="preload" as="style"` شروع به دانلود می‌شود بدون مسدود کردن، و با `onload` به `rel="stylesheet"` تبدیل می‌شود؛ `<noscript>` جایگزین sync برای مرورگرهای بدون JS می‌گذارد.
- **استخراج Critical**: راه دقیق، تحلیل DOM است (خارج از دامنه)؛ در این مخزن marker-based عمل می‌کنیم: قواعد حیاتی در فایل CSS بین `/* critical */` و `/* end-critical */` علامت‌گذاری می‌شوند و همان بخش استخراج و inline می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| روش | First Paint (نسبی) | FOUC ریسک | پیچیدگی | نگهداری |
|---|---|---|---|---|
| stylesheet sync کامل | 1.00x پایه | ندارد | صفر | ساده |
| Inline critical + preload (این سند) | ≈ 0.3x تا 0.6x پایه | کم — اگر critical کامل باشد | متوسط | marker در CSS |
| media print trick (`onload` ساده) | مشابه | بیشتر در برخی مرورگرها | کم | بدون preload priority |
| ابزار تحلیل خودکار (Penthouse و...) | مشابه | کم | بالا | خارج از Zero-Dependency |

مقایسه با جایگزین: media-print hack ساده‌تر است ولی preload اولویت دانلود را بالاتر می‌برد و استخراج critical در ابزار خارجی، سیاست ADR-0001 را می‌شکند؛ marker-based ساده و صریح است و با P-37 (hash و minify) سازگار است.

## 5. طراحی (Design)
- کلاس `CriticalCss`: `extract(string $css)` بخش بین markerها را می‌دهد؛ `headTags(string $cssPath, string $criticalCss)` کاملِ `<style>...` + preload/onload + noscript را تولید می‌کند.
- critical هنگام render با minify (P-37) تزریق می‌شود تا inline کوچک بماند؛ stylesheet اصلی همان مسیر نسخه‌دار cache-بلندمدت باقی می‌ماند.
- ترکیب با View (C-33): متد در layout برای بخش `<head>` استفاده می‌شود.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Assets;

/** تولید head tags: critical inline + بارگذاری غیرمسدودکننده‌ی stylesheet کامل */
final class CriticalCss
{
    private const MARK_START = '/* critical */';
    private const MARK_END   = '/* end-critical */';

    /** استخراج بخش حیاتی بین markerها — یافت نشد = خالی (رفتار امن) */
    public static function extract(string $css): string
    {
        $start = strpos($css, self::MARK_START);
        $end   = strpos($css, self::MARK_END);
        if ($start === false || $end === false || $end <= $start) {
            return ''; // بدون marker: به‌جای حدس‌زدن، هیچ‌چیز inline نمی‌شود
        }
        $critical = substr($css, $start + strlen(self::MARK_START), $end - $start - strlen(self::MARK_START));
        return trim(self::mini($critical)); // inline کوچک — minify ساده (P-37)
    }

    /** minify محافظه‌کارانه برای تکه‌ی inline — بدون parser */
    private static function mini(string $css): string
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;
        $css = preg_replace('#\s+([{};:,>])#', '$1', $css) ?? $css;
        return preg_replace('#([{};:,>])\s+#', '$1', $css) ?? $css;
    }

    /** بلوک کامل <head> — خروجی رشته‌ی آماده echo (هیچ ورودی کاربر در آن نیست) */
    public static function headTags(string $cssPath, string $criticalCss): string
    {
        $safe = htmlspecialchars($cssPath, ENT_QUOTES);
        $out = '';
        if ($criticalCss !== '') {
            // قواعد حیاتی: هم‌زمان با parse HTML اعمال می‌شوند — بدون درخواست شبکه
            $out .= "<style>{$criticalCss}</style>\n";
        }
        // بارگذاری کامل: preload (اولویت بالا، بدون مسدودکردن) سپس فعال‌سازی
        $out .= "<link rel=\"preload\" href=\"{$safe}\" as=\"style\">\n";
        $out .= "<link rel=\"stylesheet\" href=\"{$safe}\" media=\"print\" onload=\"this.media='all'\">\n";
        // fallback مرورگرهای بدون JS: همان stylesheet به‌صورت sync
        $out .= "<noscript><link rel=\"stylesheet\" href=\"{$safe}\"></noscript>\n";
        return $out;
    }
}
```
تکه‌ی CSS با marker (ورودی):
```css
/* critical */
:root{ --fg:#111; --bg:#fff } body{ margin:0; font:16px/1.5 system-ui; color:var(--fg); background:var(--bg) } .header{ display:flex }
/* end-critical */
.modal{ ... } /* این بخش حیاتی نیست — دیر می‌رسد، اشکالی ندارد */
```

## 7. مثال استفاده (Usage)
در layout (View — C-33) یا front controller قبل از echo:
```php
<?php
declare(strict_types=1);
require __DIR__ . '/critical-css.php';
$css      = (string) file_get_contents(__DIR__ . '/../public/assets/app.css');
$critical = Pure\Assets\CriticalCss::extract($css);
echo '<!doctype html><html lang="fa" dir="rtl"><head>';
echo Pure\Assets\CriticalCss::headTags('/assets/app.css?h=' . hash('xxh128', $css), $critical);
echo '</head><body>...</body></html>';
```
خروجی انتظاری `<head>`:
```html
<style>:root{--fg:#111;--bg:#fff}body{margin:0;font:16px/1.5 system-ui;color:var(--fg);background:var(--bg)}.header{display:flex}</style>
<link rel="preload" href="/assets/app.css?h=..." as="style">
<link rel="stylesheet" href="/assets/app.css?h=..." media="print" onload="this.media='all'">
<noscript><link rel="stylesheet" href="/assets/app.css?h=..."></noscript>
```
جدول رفتار (نسبی):
| معیار | sync کامل | این سند |
|---|---|---|
| درخواست مسدودکننده‌ی رندر | 1 | 0 (critical inline است) |
| First Paint نسبی | 1.00x | ≈ 0.4x |
| ریسک FOUC | ندارد | فقط اگر critical ناقص باشد |

## 8. محدودیت‌ها و هشدارها (Limitations)
- استخراج marker-based «دقت» ندارد: اگر قاعده‌ی حیاتی بیرون marker بماند، لحظه‌ی کوتاهِ unstyled رخ می‌دهد — markerها را در code review نگه دارید.
- onload روی `link` در برخی محیط‌های CSP سخت‌گیرانه (بدون 'unsafe-inline' برای attribute) اجرا نمی‌شود — هدر CSP خود را با این الگو هماهنگ کنید (سند C-23/امنیت CSP).
- critical inline در هر صفحه تکرار می‌شود؛ برای صفحات چند مسیره با CSSهای متفاوت، critical هر مسیر جدا تولید شود.
- HTML output escaping فقط روی مسیر فایل انجام شده؛ خود critical از CSS project می‌آید نه از ورودی کاربر — هرگز ورودی کاربر را inline نکنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] مسیر stylesheet با htmlspecialchars escape شده و critical از منبع پروژه است نه کاربر

## 10. منابع و ارجاعات (References)
- php.net — htmlspecialchars: https://www.php.net/manual/en/function.htmlspecialchars.php
- php.net — strpos/substr: https://www.php.net/manual/en/function.strpos.php
- php.net — header (Cache بلندمدت stylesheet — P-37): https://www.php.net/manual/en/function.header.php
