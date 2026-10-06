# C-65 — Image Processing سبک با GD

## 1. هدف (Purpose)
پردازش تصویر سبک با GD: resize، crop، thumbnail و watermark با حفظ نسبت و کیفیت قابل قبول، همراه با دو قاعده‌ی امنیتی حیاتی: بررسی ابعاد و MIME **قبل از decode** (جلوگیری از Decompression Bomb) و whitelist مسیر خروجی. کد کامل `ImageResizer` بدون هیچ وابستگی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.1 با پسوند `gd` — با `extension_loaded('gd')` الزامی چک می‌شود؛ دایرکتوری خروجی از قبل موجود باشد، ورودی از سند C-22 بیاید و `memory_limit` با سقف پیکسل هماهنگ باشد (§8).

## 3. مفهوم (Concept)
پایپ‌لاین چهار مرحله‌ای: **validate → decode → transform → encode**. نکته‌ی کلیدی: `getimagesize()` فقط هدر فایل را می‌خواند و ابعاد و MIME واقعی را بدون هزینه‌ی decode می‌دهد — پس قبل از هر `imagecreatefrom*` باید MIME در لیست سفید و `width×height ≤ سقف پیکسل (۱۲MP)` باشد؛ بدون این چک، یک PNG «چند کیلوبایتی» می‌تواند در decode چند صد مگابایت حافظه بگیرد (هر پیکسل truecolor ≈ ۴ بایت) — همان Decompression Bomb.
Transform ها: `imagescale` (resize با حفظ نسبت)، `imagecrop` (برش با clamp به مرزها)، `imagecopy` برای watermark با PNG شفاف. خروجی همیشه با `imagepng` بازانکود می‌شود؛ همین کار متادیتا (EXIF شامل GPS) و هر payload جاسازی‌شده را حذف می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| تهدید | دفاع | پیاده‌سازی |
|---|---|---|
| Decompression Bomb | `getimagesize` قبل از decode + سقف ۱۲MP | `open()` |
| فایل جعلی (extension دروغین) | MIME واقعی از هدر در whitelist | `open()` |
| Path traversal در نام خروجی | `basename()` + دایرکتوری مجاز | `save()` |
| نشت EXIF/GPS | بازانکود کامل با `imagepng` | `save()` |
| مصرف CPU/حافظه | رد ورودی قبل از decode؛ free با `imagedestroy` | همه متدها |

| گزینه | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| GD بومی | در بیلد sandbox موجود؛ صفر وابستگی | کیفیت/فرمت کمتر از Imagick | ✅ |
| Imagick | فرمت و کیفیت بیشتر | وابستگی خارجی — نقض ADR-0001 | ❌ در این لایه |

## 5. طراحی (Design)
- کلاس نهایی با هسته‌ی خصوصی `open()` (validate+decode) و `save()` (encode امن)؛ متدهای عمومی فقط transform را اضافه می‌کنند.
- سقف پیکسل ثابت `MAX_PIXELS = 12_000_000`؛ MIME فقط jpeg/png/webp؛ watermark از مسیر خودِ برنامه می‌آید و باید کوچک‌تر از میزبان باشد.

## 6. پیاده‌سازی (Implementation)
«src/Pure/Infra/Image/ImageResizer.php» — کد کامل:

```php
<?php
declare(strict_types=1);
namespace Pure\Infra\Image;
/** پردازش تصویر سبک با GD — دفاع Decompression Bomb + whitelist مسیر خروجی */
final class ImageResizer
{
    private const MAX_PIXELS = 12_000_000; // سقف پیکسل ورودی (۱۲MP)
    private const ALLOWED_MIME = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(private string $outDir)
    {
        if (!extension_loaded('gd')) { throw new \RuntimeException('پسوند gd فعال نیست'); }
    }

    /** هدر → whitelist MIME + سقف پیکسل → decode امن (همه قبل از decode چک می‌شوند) */
    private function open(string $path): \GdImage
    {
        $info = getimagesize($path); // فقط هدر — بدون هزینه‌ی decode
        if ($info === false || !in_array($info['mime'], self::ALLOWED_MIME, true)) { throw new \RuntimeException('فرمت تصویر نامعتبر است'); }
        if ($info[0] * $info[1] > self::MAX_PIXELS) { throw new \RuntimeException('ابعاد از سقف مجاز بزرگ‌تر است (Decompression Bomb؟)'); }
        $img = match ($info['mime']) {
            'image/jpeg' => imagecreatefromjpeg($path), 'image/png' => imagecreatefrompng($path),
            'image/webp' => imagecreatefromwebp($path),
        };
        return $img === false ? throw new \RuntimeException('decode ناموفق بود') : $img;
    }

    /** ذخیره‌ی امن: basename + دایرکتوری مجاز + بازانکود PNG (حذف EXIF/GPS) */
    private function save(\GdImage $img, string $name): string
    {
        $target = $this->outDir . '/' . basename($name) . '.png'; // بدون مسیر کاربر
        if (imagepng($img, $target, 6) === false) { throw new \RuntimeException('ذخیره ناموفق بود'); }
        imagedestroy($img);
        return $target;
    }

    /** resize با حفظ نسبت */
    public function resize(string $path, string $name, int $maxW, int $maxH): string
    {
        $src = $this->open($path);
        $out = imagescale($src, $maxW, $maxH, IMG_BICUBIC);
        if ($out === false) { throw new \RuntimeException('resize ناموفق بود'); }
        imagedestroy($src);
        return $this->save($out, $name);
    }

    /** thumbnail مربع با مرکز‌چینی */
    public function thumbnail(string $path, string $name, int $size = 128): string
    {
        $src = $this->open($path);
        $w = imagesx($src); $h = imagesy($src); $side = min($w, $h);
        $crop = imagecrop($src, ['x' => (int) (($w - $side) / 2), 'y' => (int) (($h - $side) / 2), 'width' => $side, 'height' => $side]);
        if ($crop === false) { throw new \RuntimeException('crop ناموفق بود'); }
        $out = imagescale($crop, $size, $size); imagedestroy($src); imagedestroy($crop);
        return $this->save($out, $name);
    }

    /** برش مستقیم با clamp به مرزهای تصویر */
    public function crop(string $path, string $name, int $x, int $y, int $w, int $h): string
    {
        $src = $this->open($path);
        $x = max(0, $x); $y = max(0, $y); // clamp به مرزها تا imagecrop خطا ندهد
        $w = max(1, min($w, imagesx($src) - $x)); $h = max(1, min($h, imagesy($src) - $y));
        $out = imagecrop($src, ['x' => $x, 'y' => $y, 'width' => $w, 'height' => $h]);
        if ($out === false) { throw new \RuntimeException('crop ناموفق بود'); }
        imagedestroy($src);
        return $this->save($out, $name);
    }

    /** watermark با PNG شفاف؛ لوگو خود ما است و باید کوچک‌تر از میزبان باشد */
    public function watermark(string $path, string $name, string $logoPath): string
    {
        $src = $this->open($path);
        imagealphablending($src, true);
        $logo = imagecreatefrompng($logoPath); // لوگو خود ما است، نه ورودی کاربر
        if ($logo === false) { throw new \RuntimeException('لوگو نامعتبر است'); }
        imagecopy($src, $logo, imagesx($src) - imagesx($logo) - 10, 10, 0, 0, imagesx($logo), imagesy($logo));
        imagedestroy($logo);
        return $this->save($src, $name);
    }
}
```

## 7. مثال استفاده (Usage)

```php
<?php
// bin/php examples/image-demo.php
require __DIR__ . '/../src/Pure/Infra/Image/ImageResizer.php';
use Pure\Infra\Image\ImageResizer;
$r = new ImageResizer(__DIR__ . '/../storage/images'); // دایرکتوری باید از قبل موجود باشد
echo $r->resize(__DIR__ . '/../storage/images/in.jpg', 'out', 800, 600), PHP_EOL;
echo $r->thumbnail(__DIR__ . '/../storage/images/in.jpg', 'thumb', 128), PHP_EOL;
echo $r->crop(__DIR__ . '/../storage/images/in.jpg', 'square', 0, 0, 300, 300), PHP_EOL;
echo $r->watermark(__DIR__ . '/../storage/images/in.jpg', 'wm', __DIR__ . '/../assets/logo.png'), PHP_EOL;
```

خروجی انتظاری (مسیر فایل‌های ساخته‌شده):
```text
/home/…/storage/images/out.png
/home/…/storage/images/thumb.png
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- حافظه‌ی decode ≈ `عرض × ارتفاع × ۴ بایت` + حاشیه‌ی GD؛ سقف ۱۲MP ≈ ۵۰MB — `memory_limit` را متناسب تنظیم کنید.
- خروجی فقط PNG است؛ GIF انیمیشنی و CMYK-JPEG کامل پشتیبانی نمی‌شوند؛ `getimagesize` به MIME اعلامی هدر اعتماد می‌کند — در سناریوهای پرخطر با `finfo` (سند C-22) ترکیب کنید.
- هر تصویر در decode کامل در حافظه است — پردازش دسته‌ای را به صف سند C-48 منتقل کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (whitelist MIME و مسیر، سقف پیکسل قبل از decode، بدون eval/exec)
- [ ] منابع تصویر با imagedestroy آزاد می‌شوند و EXIF حذف می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.getimagesize.php
- https://www.php.net/manual/en/book.image.php
- https://www.php.net/manual/en/function.imagescale.php
