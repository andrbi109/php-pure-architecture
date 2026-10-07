# P-39 — Image Optimization

## 1. هدف (Purpose)
کاهش حجم تصاویر با GD در زمان Upload: تولید **WebP** (فرمت مدرن با نسبت فشرده‌سازی بالاتر)، ساخت thumbnailها و **Responsive Image (srcset)** با چند سایز، و ذخیره‌ی نسخه‌ی بهینه‌شده در کنار اصلی — همه با اکستنشن بومی، بدون ابزار خارجی (CLI imagemagick و ممنوعیت فراخوانی فرایند).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با اکستنشن `gd` + WebP (`bin/php -r 'var_dump(function_exists("imagewebp"));'`)
- سند C-60 (Captcha GD) و C-65 (Image Processing) برای سایر کاربردهای GD؛ C-22 برای Upload امن (MIME sniffing، مسیر)

## 3. مفهوم (Concept)
- **WebP در برابر JPEG/PNG**: در کیفیت معادل معمولاً ۲۵-۳۵٪ کوچک‌تر؛ GD از PHP 5.4 با `imagewebp` پشتیبانی می‌کند (اگر libwebp در بیلد باشد — تأیید با function_exists).
- **چرا در Upload و نه در Request**: فشرده‌سازی یک‌بار در آپلود انجام می‌شود و نسخه‌ی بهینه ذخیره می‌گردد؛ فشرده‌سازی در هر درخواست، CPU را برای هر بازدید می‌سوزاند — رویکرد «مصرف یک‌بار، سرو بی‌نهایت».
- **srcset**: مرورگر بر اساس عرض صفحه، بین `image-320.webp`، `image-640.webp` و `image-1280.webp` انتخاب می‌کند — چند فایل کوچک به‌جای یک فایل بزرگ برای همه.
- **امنیت GD**: کد تصویر منبع را decode می‌کند و خروجی را خودش encode می‌کند — payloadهای مخرب (مثل نوع «تصویر» حاوی داده) در بازکدنویسی نوتُرال می‌شوند؛ با این حال MIME از `getimagesize` تأیید شود، نه از نام فایل.

## 4. تحلیل گزینه‌ها (Trade-offs)

| فرمت/روش | حجم نسبی (کیفیت معادل) | کیفیت گرادیان | پشتیبانی GD | کاربرد |
|---|---|---|---|---|
| JPEG اصلی (آپلود کاربر) | 1.00x پایه | خوب | بله | منبع اولیه |
| WebP q=80 (این سند) | ≈ 0.65x تا 0.75x | خوب | `imagewebp` | خروجی وب |
| PNG بهینه‌شده | ≈ 1.3x برای عکس | خط‌دار (lossless) | بله | آیکون/اسکرین‌شات |
| srcset سه‌سایز | مجموع ≈ 0.5x به‌ازای هر بازدید | — | ترکیبی | موبایل + دسکتاپ |
| AVIF | ≈ 0.5x | عالی | در GD معمولاً نه | آینده — خارج از این سند |

مقایسه با جایگزین: imagemagick/ffmpeg قوی‌ترند ولی فراخوانی فرایند خارجی در این مخزن ممنوع است و بیلدشان در sandbox سنگین؛ GD بومی با درون‌حافظه‌ای بودن، مرز سیاست را رعایت می‌کند. lazy-load و CDN لایه‌های مکمل‌اند، نه جایگزین فشرده‌سازی.

## 5. طراحی (Design)
- کلاس `ImageOptimizer`: متد `toWebp(path, quality=80)` نسخه‌ی WebP کنار فایل اصلی می‌سازد؛ `responsive(path, widths=[320,640,1280])` سایزها را با preserve aspect می‌سازد؛ خروجی آرایه‌ی مسیرها برای ساخت `srcset`.
- چرخه‌ی حافظه: پس از encode، `imagedestroy` — مهم در آپلودهای بزرگ (پیوند P-30).
- نام خروجی با پسوند و suffix سایز (`name-640.webp`) — بدون داده‌ی کاربر در نام.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Media;

/** بهینه‌سازی تصویر با GD: WebP + سایزهای responsive برای srcset */
final class ImageOptimizer
{
    /** ساخت نسخه‌ی WebP با کیفیت مشخص؛ بازگشت مسیر یا null در خطا */
    public static function toWebp(string $src, int $quality = 80): ?string
    {
        if (!function_exists('imagewebp')) { return null; } // بیلد بدون libwebp
        $info = @getimagesize($src);                          // MIME واقعی، نه نام فایل
        if ($info === false) { return null; }
        $img = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($src),
            IMAGETYPE_PNG  => @imagecreatefrompng($src),
            IMAGETYPE_GIF  => @imagecreatefromgif($src),
            default        => null,
        };
        if ($img === false || $img === null) { return null; }
        imagepalettetotruecolor($img);   // GIF/PNG پالت‌دار → truecolor برای WebP
        imagealphablending($img, true);  // حفظ شفافیت در encode
        imagesavealpha($img, true);
        $out = preg_replace('/\.(jpe?g|png|gif)$/i', '.webp', $src) ?? $src . '.webp';
        $ok = imagewebp($img, $out, $quality);
        imagedestroy($img);              // آزادسازی حافظه — ضروری در آپلود بزرگ
        return $ok ? $out : null;
    }

    /** ساخت سایزهای responsive؛ بازگشت نگاشت عرض → مسیر برای srcset */
    public static function responsive(string $src, array $widths = [320, 640, 1280]): array
    {
        $info = @getimagesize($src);
        if ($info === false) { return []; }
        [$w, $h] = $info;
        $img = @imagecreatefromjpeg($src) ?: @imagecreatefrompng($src) ?: @imagecreatefromgif($src);
        if ($img === false) { return []; }
        $out = [];
        foreach ($widths as $target) {
            if ($target >= $w) { continue; } // بزرگ‌کردن ممنوع — فقط downscale
            $nh = (int) round($h * $target / $w);
            $dst = imagecreatetruecolor($target, $nh);
            imagecopyresampled($dst, $img, 0, 0, 0, 0, $target, $nh, $w, $h); // کیفیت بالا
            $path = preg_replace('/\.(jpe?g|png|gif)$/i', "-{$target}.webp", $src) ?? $src . "-{$target}.webp";
            if (imagewebp($dst, $path, 80)) { $out[$target] = $path; }
            imagedestroy($dst);
        }
        imagedestroy($img);
        return $out;
    }

    /** تولید مقدار صفت srcset از خروجی responsive */
    public static function srcset(array $sizes): string
    {
        $parts = [];
        foreach ($sizes as $w => $path) {
            $parts[] = htmlspecialchars(basename($path), ENT_QUOTES) . " {$w}w";
        }
        return implode(', ', $parts);
    }
}
```

## 7. مثال استفاده (Usage)
در آپلود (پس از اعتبارسنجی C-22):
```php
<?php
declare(strict_types=1);
require __DIR__ . '/image-optimizer.php';
use Pure\Media\ImageOptimizer;
$src = __DIR__ . '/data/uploads/photo.jpg';
$orig = (int) filesize($src);
$webp = ImageOptimizer::toWebp($src, 80);
$sizes = $webp ? array_merge([$webp], ImageOptimizer::responsive($src)) : [];
printf("orig=%d webp=%d ratio=%.2f\n", $orig, (int) filesize($webp), filesize($webp) / $orig);
echo '<img src="' . htmlspecialchars(basename($webp), ENT_QUOTES) . '" srcset="' . ImageOptimizer::srcset($sizes) . '" sizes="100vw">';
// خروجی انتظاری: orig=500000 webp=340000 ratio=0.68
// <img src="photo.webp" srcset="photo-320.webp 320w, photo-640.webp 640w, photo-1280.webp 1280w" sizes="100vw">
```
جدول خروجی انتظاری (نسبی):
| خروجی | حجم نسبی به JPEG اصلی | مصرف CPU |
|---|---|---|
| WebP q=80 | ≈ 0.68x | یک‌بار در آپلود |
| srcset (موارد درخواستی هر دستگاه) | ≈ 0.25x تا 0.4x در هر بازدید | صفر در درخواست |
| PNG بازکد‌شده | ≈ 1.2x (مناسب نیست) | یک‌بار |

## 8. محدودیت‌ها و هشدارها (Limitations)
- GD از animationهای GIF و profileهای ICC کامل پشتیبانی نمی‌کند — کیفیت رنگ حساس‌حساس را نسخه‌ی اصلی بماند.
- `imagecopyresampled` برای عکس‌های بسیار بزرگ حافظه‌ی قابل توجه می‌گیرد؛ سقف پیکسل ورودی را در آپلود محدود کنید (مثلاً ≤ 20MP) — پیوند با memory_limit.
- مسیر خروجی از نام فایل منبع ساخته می‌شود؛ نام باید پیش از رسیدن به این کلاس sanitize شده باشد (C-22).
- اعداد حجم «نسبی» اند و به محتوای تصویر وابسته‌اند؛ برای گزارش، هر بار بر روی مجموعه‌ی نمونه بسنجید (P-29).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] MIME از getimagesize تأیید شده و imagedestroy در همه‌ی مسیرها اجرا می‌شود

## 10. منابع و ارجاعات (References)
- php.net — imagewebp: https://www.php.net/manual/en/function.imagewebp.php
- php.net — imagecopyresampled: https://www.php.net/manual/en/function.imagecopyresampled.php
- php.net — getimagesize: https://www.php.net/manual/en/function.getimagesize.php
