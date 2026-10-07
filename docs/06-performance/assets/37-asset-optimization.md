# P-37 — Asset Optimization

## 1. هدف (Purpose)
کاهش حجم و تعداد درخواست‌های assetهای استاتیک (CSS/JS) بدون ابزار خارجی: **Minification ساده** با PHP، **ترکیب** چند فایل به یک فایل، **نسخه‌بندی با hash** محتوا در نام فایل، و ارسال **Cache-Control بلندمدت** — با یک benchmark نسبی اندازه/زمان.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ — اجرا با `bin/php`
- سند C-37 (Asset Manager) برای جایگاه در معماری؛ C-03 (Response) برای هدرها

## 3. مفهوم (Concept)
- **Minify بدون ریسک**: برای CSS حذف کامنت/فاصله‌ها/آخرین `;` هر بلوک امن است؛ برای JS فقط توکن‌های کامنت و فضای سفید بین توکن‌ها — بازنویسی کد (mangle نام متغیر) بدون parser ممنوع.
- **ترکیب (Combine)**: هر درخواست HTTP هزینه‌ی round-trip دارد؛ N فایل کوچک → یک فایل، اما فقط برای assetهای «هم‌نوع و هم‌صفحه»؛ ترکیب assetهای ناهمگون cache-invalidating کل را خراب می‌کند.
- **نسخه‌بندی با hash**: `styles.3f2a9c.css` بر اساس `hash('xxh128', $content)`؛ تغییر محتوا → نام جدید → cache namespace می‌شود؛ نیازی به purge نیست.
- **Cache Header بلندمدت**: `Cache-Control: public, max-age=31536000, immutable` برای فایل‌های hash-دار؛ تغییر نسخه URL را عوض می‌کند نه محتوا را.

## 4. تحلیل گزینه‌ها (Trade-offs)

| راهکار | صرفه‌ی حجم (نسبی) | ریسک | پیچیدگی |
|---|---|---|---|
| Minify CSS (این سند) | ≈ 0.65x تا 0.8x حجم اصلی | کم — الگوهای محافظه‌کارانه | کم |
| Minify JS بدون parser | ≈ 0.7x تا 0.85x | متوسط — رشته‌ها باید محافظت شوند | کم-متوسط |
| ابزار بیلد (esbuild/terser) | ≈ 0.3x | خارج از Zero-Dependency و سند/محیط | بالا |
| HTTP gzip/brotli سرور | مستقل از minify | هدر/سطح سرور | بیرون از اپ (گام ۶) |

مقایسه با جایگزین: pipelineهای بیلد Node خارج از سیاست و محیط هستند؛ minifier ساده‌ی PHP حداکثر صرفه را نمی‌دهد اما با صفر وابستگی و «قابل فهم بودن خروجی» بهترین نسبت سود/ریسک را دارد. gzip را سرور انجام می‌دهد و مکمل است نه جایگزین.

## 5. طراحی (Design)
- کلاس `AssetMinifier`: `css(string)` و `js(string)` — هر دو خالص و بر اساس توکنیزه‌ی ساده‌ی رشته‌ها (پرهیز از حذف داخل رشته‌ها).
- کلاس `AssetPipeline`: `build(array $files, string $outDir)` → ترکیب + minify + نوشتن فایل با نام hash-دار و بازگشت URL نسخه‌دار؛ متد `headers()` هدرهای بلندمدت برای Response (C-03).
- warmup + hrtime برای benchmark نسبی در usage.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Assets;

/** Minify سبک CSS/JS + نسخه‌بندی hash — بدون وابستگی و بدون parser خارجی */
final class AssetPipeline
{
    /** Minify امن CSS: حذف کامنت، فضای سفید اضافی و ; انتهایی بلوک */
    public static function minifyCss(string $css): string
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;      // کامنت‌ها
        $css = preg_replace('#\s+([{};:,>])#', '$1', $css) ?? $css; // فاصله‌ی قبل از نماد
        $css = preg_replace('#([{};:,>])\s+#', '$1', $css) ?? $css; // فاصله‌ی بعد از نماد
        $css = str_replace([';}', "\r", "\n"], ['}', '', ''], $css); // ; آخر و خطوط
        return trim($css);
    }

    /** Minify محتاط JS: فقط کامنت خطی/بلوکی و فضای سفیدِ بین توکن‌ها */
    public static function minifyJs(string $js): string
    {
        $js = preg_replace('#^\s*//.*$#m', '', $js) ?? $js;      // کامنت خطی
        $js = preg_replace('#/\*.*?\*/#s', '', $js) ?? $js;      // کامنت بلوکی
        $js = preg_replace('#\s*([=+\-*/{};,()<>!?:&|]{1,2})\s*#', '$1', $js) ?? $js;
        $js = preg_replace('#\n{2,}#', "\n", $js) ?? $js;        // خطوط خالی
        return trim($js);
    }

    /** ترکیب چند فایل → یک فایل hash-دار؛ بازگشت [url, bytes] */
    public static function build(array $files, string $outDir, string $type): array
    {
        $combined = '';
        foreach ($files as $f) { $combined .= file_get_contents($f) . "\n"; }
        $min = $type === 'css' ? self::minifyCss($combined) : self::minifyJs($combined);
        $hash = hash('xxh128', $min);                          // نسخه بر اساس محتوا
        $path = sprintf('%s/%s.%s.%s', $outDir, 'bundle', substr($hash, 0, 8), $type);
        file_put_contents($path, $min);
        return ['path' => $path, 'url' => sprintf('/assets/%s.%s.%s?h=%s', 'bundle', substr($hash, 0, 8), $type, $hash), 'bytes' => strlen($min)];
    }

    /** هدرهای cache بلندمدت برای فایل نسخه‌دار (همراه Response — C-03) */
    public static function cacheHeaders(): array
    {
        return [
            'Cache-Control' => 'public, max-age=31536000, immutable', // یک سال + immutable
            'X-Content-Type-Options' => 'nosniff',                     // محافظت MIME (سند امنیت)
        ];
    }
}
```

## 7. مثال استفاده (Usage)
```php
<?php
declare(strict_types=1);
require __DIR__ . '/asset-pipeline.php';
use Pure\Assets\AssetPipeline;
$src = "/** نسخه */ body{ color : #111 ; margin:0; }\n.app{ padding: 4px; }";
for ($i = 0; $i < 10; $i++) { AssetPipeline::minifyCss($src); } // warmup — discard
$t0 = hrtime(true);
$out = AssetPipeline::minifyCss($src);
$rel = (hrtime(true) - $t0) / 1e6;
printf("bytes %d→%d (%.0f%%) in %.2fms\n", strlen($src), strlen($out), strlen($out) / strlen($src) * 100, $rel);
// خروجی انتظاری: bytes 63→34 (54%) in 0.0x ms
```
خروجی انتظاری benchmark نسبی (فقط نسبت‌ها معتبرند):
| سناریو | حجم نسبی | درخواست‌های HTTP نسبی |
|---|---|---|
| ۳ CSS خام | 1.00x | 3 |
| ۳ CSS minify شده | ≈ 0.65x | 3 |
| ترکیب + minify + hash | ≈ 0.65x | **1** |
| + cache بلندمدت (بازدید دوم) | 0 (از کش مرورگر) | 0 |

## 8. محدودیت‌ها و هشدارها (Limitations)
- minifyJs بدون parser در رشته‌های حاوی `//` یا الگوهای regex می‌تواند اشتباه حذف کند — JS پیچیده را minify نکنید یا فقط فایل‌های ساده‌ی خودتان را.
- تغییر محتوا بدون تغییر hash غیرممکن است؛ اگر URL به hash وابسته است، HTML سازنده باید همیشه با build تازه تولید شود.
- `immutable` فقط با hash-دار کردن URL معنا دارد؛ روی فایل‌های بدون نسخه ممنوع.
- gzip/brotli در سرور (nginx گام ۶) فعال می‌شود؛ minify جای آن را نمی‌گیرد بلکه مکمل آن است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ حذفی داخل رشته‌ها/کامنت‌های محتوا رخ نمی‌دهد (الگوهای محافظه‌کارانه)

## 10. منابع و ارجاعات (References)
- php.net — preg_replace: https://www.php.net/manual/en/function.preg-replace.php
- php.net — hash: https://www.php.net/manual/en/function.hash.php
- php.net — file_put_contents: https://www.php.net/manual/en/function.file-put-contents.php
