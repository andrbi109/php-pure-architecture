# R-13 — Image Processing Pipeline

## 1. هدف (Purpose)
خط پردازش تصویر شامل Resize، Crop، Thumbnail، Watermark و بهینه‌سازی خروجی؛ با GD خالص PHP، بدون فراخوانی ابزار بیرونی و با fallback اجرایی برای محیط‌های بدون GD تا bin/php همیشه کار کند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و ترجیحاً ext-gd (در صورت غیبت، حالت dry-run فعال می‌شود)
- scaffolds/file-storage.php برای ذخیرهٔ خروجی‌ها در storage/uploads
- الگوی دریافت امن فایل ورودی از R-12

## 3. مفهوم (Concept)
تصویر ورودی با getimagesize شناسایی و با imagecreatefromjpeg/png رمزگشایی می‌شود؛ تصویر paletted به truecolor تبدیل و شفافیت آلفا حفظ می‌گردد. Resize با imagescale، Crop با imagecrop و Thumbnail با مقیاسِ حفظ نسبت انجام می‌شود. Watermark لایهٔ PNG شفاف را با imagecopy در گوشه می‌نشیند و بهینه‌سازی یعنی کیفیت JPEG حدود ۸۲ و فشرده‌سازی PNG سطح ۶. کل خط در کلاس ImagePipeline و به‌صورت زنجیرهٔ مرحله‌هاست؛ نبود ext-gd به‌جای شکست، خروجی dry-run می‌دهد.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | در sandbox |
| --- | --- | --- | --- |
| ext-gd | همراه PHP؛ سبک | کیفیت پایین‌تر از Imagick | ✅ / dry-run |
| Imagick | کیفیت و فرمت بیشتر | نصب جداگانه؛ اغلب غایب | ❌ |
| ابزار CLI مثل convert | سریع | exec ممنوع است | ❌ |
| پردازش سمت کلاینت | بدون بار سرور | نامطمئن و غیرقابل اعتماد | ❌ |

## 5. طراحی (Design)
- کلاس ImagePipeline با متد process(string $src, string $name): array
- مرحله‌ها: decode → resize/crop/thumbnail → watermark → optimize/save
- خروجی‌ها در storage/uploads با پسوند -200.jpg و -thumb.jpg و تصویر اصلی
- تشخیص ext-gd در ابتدای process؛ نبود آن → بازگشت آرایهٔ dry-run بدون خطا

## 6. پیاده‌سازی (Implementation)

### گام ۱: اسکلت خط پردازش و رمزگشایی امن
```php
declare(strict_types=1);

final class ImagePipeline
{
    public function __construct(private string $dir) {}

    public function process(string $src, string $name): array
    {
        if (!extension_loaded('gd')) {
            return ['mode' => 'dry-run', 'name' => $name, 'reason' => 'ext-gd missing'];
        }
        $info = getimagesize($src);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw new \InvalidArgumentException('only JPEG/PNG accepted');
        }
        $img = $info[2] === IMAGETYPE_JPEG ? imagecreatefromjpeg($src) : imagecreatefrompng($src);
        if ($img === false) {
            throw new \RuntimeException('decode failed');
        }
        imagepalettetotruecolor($img);
        imagealphablending($img, true);
        imagesavealpha($img, true);
        return $this->run($img, $name);
    }
}
```

### گام ۲: Resize، Crop و Thumbnail
```php
private function run(\GdImage $img, string $name): array
{
    $w = imagesx($img);
    $h = imagesy($img);

    // Thumbnail: بیشینهٔ ۳۲۰ پیکسل با حفظ نسبت
    $thumb = imagescale($img, 320, -1);

    // Crop مربعی مرکزی و سپس Resize به ۲۰۰×۲۰۰
    $side  = min($w, $h);
    $crop  = imagecrop($img, [
        'x' => (int) (($w - $side) / 2),
        'y' => (int) (($h - $side) / 2),
        'width' => $side,
        'height' => $side,
    ]);
    $square = imagescale($crop, 200, 200);
    if ($thumb === false || $crop === false || $square === false) {
        throw new \RuntimeException('gd operation failed');
    }
    imagejpeg($thumb,  $this->dir . '/' . $name . '-thumb.jpg', 82);
    imagejpeg($square, $this->dir . '/' . $name . '-200.jpg', 85);
    imagedestroy($thumb);
    imagedestroy($crop);
    imagedestroy($square);

    $this->watermark($img, $this->dir . '/watermark.png'); // گام ۳
    return ['mode' => 'gd', 'name' => $name, 'bytes' => $this->saveOptimized($img, $name)];
}
```

### گام ۳: Watermark شفاف
```php
private function watermark(\GdImage $img, string $wmPath): void
{
    if (!is_file($wmPath)) {
        return; // نبود فایل نشان، خطا نیست
    }
    $wm = imagecreatefrompng($wmPath);
    if ($wm === false) {
        return;
    }
    $x = max(0, imagesx($img) - imagesx($wm) - 10);
    $y = max(0, imagesy($img) - imagesy($wm) - 10);
    imagecopy($img, $wm, $x, $y, 0, 0, imagesx($wm), imagesy($wm));
    imagedestroy($wm);
}
```

### گام ۴: بهینه‌سازی و ذخیرهٔ نهایی
```php
private function saveOptimized(\GdImage $img, string $name): int
{
    $path = $this->dir . '/' . $name . '.jpg';
    imagejpeg($img, $path, 82); // کیفیت ۸۲: تعادل حجم/کیفیت
    // برای PNG: imagepng($img, $path, 6); سطح فشرده‌سازی ۶
    imagedestroy($img); // آزادسازی حافظه
    clearstatcache(true, $path);
    return (int) filesize($path);
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/image-demo.php storage/uploads/sample.jpg photo1
# خروجی انتظاری (با GD):
# mode=gd name=photo1 bytes=58211
# فایل‌های خروجی: photo1.jpg ، photo1-200.jpg ، photo1-thumb.jpg
# خروجی انتظاری (بدون GD):
# mode=dry-run name=photo1 reason=ext-gd missing
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- اگر ext-gd در sandbox غایب باشد، خط فقط dry-run برمی‌گرداند و تصویر واقعی پردازش نمی‌شود.
- exec و ابزارهایی مثل ImageMagick CLI ممنوع‌اند؛ فقط GD مجاز است.
- پردازش تصویر بزرگ حافظه‌بر است؛ سقف ۲MB از R-12 را حفظ کنید.
- فقط JPEG/PNG ورودی پذیرفته می‌شود و GIF متحرک عملاً به فریم اول محدود است.
- پردازش‌ها ephemeral هستند؛ خروجی‌ها را در مسیر پروژه ذخیره کنید تا با bin/php قابل بررسی باشند.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون exec، اعتبارسنجی نوع ورودی، آزادسازی حافظه، ورودی فقط از R-12)
- [ ] حالت dry-run هنگام غیبت ext-gd بدون شکست اجرا می‌شود

## 10. منابع و ارجاعات (References)
- PHP: GD — https://www.php.net/manual/book.image.php
- PHP: imagescale — https://www.php.net/manual/function.imagescale.php
- PHP: imagecrop — https://www.php.net/manual/function.imagecrop.php
- PHP: imagejpeg — https://www.php.net/manual/function.imagejpeg.php
