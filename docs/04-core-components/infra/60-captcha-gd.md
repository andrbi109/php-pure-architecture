# C-60 — Captcha سبک

## 1. هدف (Purpose)
تولید تصویر کپچای سبک با GD برای مهار ربات‌ها در فرم‌های عمومی (ثبت‌نام، فراموشی رمز)، ذخیره امن پاسخ در Session و اعتبارسنجی زمان‌ثابت؛ همراه با جایگزین دسترس‌پذیر (Math Captcha) برای کاربران نابینا و کم‌بینا.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `extension_loaded('gd')` (در بیلد gnu-bulk موجود است) و اکستنشن session
- scaffoldهای `session.php` و `response.php`
- اجرا با `bin/php`؛ فونت داخلی GD (`imagestring`) بدون نیاز به فایل TTF

## 3. مفهوم (Concept)
کد تصادفی امن با `random_bytes` از الفبای بدون ابهام (بدون 0/O/1/I برای خوانایی) تولید می‌شود؛ تصویر PNG با پس‌زمینه، نویز نقطه/خط و متن کد ساخته و با هدر `Content-Type: image/png` و `Cache-Control: no-store` ارسال می‌شود.
پاسخ هرگز به‌صورت متن در Session ذخیره نمی‌شود؛ فقط هش HMAC-SHA256 کد و زمان انقضا نگه داشته می‌شود. اعتبارسنجی با `hash_equals`، یک‌بارمصرف (بعد از هر تلاش باطل می‌شود) و مهلت انقضا (مثلاً ۱۸۰ ثانیه) انجام می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| تصویر GD با نویز | بدون وابستگی بیرونی؛ فونت داخلی | نابینایان را پوشش نمی‌دهد؛ OCR قوی حل می‌کند | ✅ انتخاب اصلی |
| Math Captcha متنی | دسترس‌پذیر (screen reader) | برای ربات‌های ساده راحت‌تر حل می‌شود | ✅ مکمل دسترسی |
| سرویس ابری (reCAPTCHA) | مقاومت بالا | وابستگی بیرونی + ردیابی کاربر | ❌ مغایر معماری Pure |

جدول دسترسی‌پذیری:
| گروه کاربر | مکانیزم پیشنهادی |
|---|---|
| بینا | تصویر GD با الفبای بدون ابهام |
| کم‌بینا/نابینا | Math Captcha متنی + `aria-label` |
| ربات‌ها | هر دو + محدودیت نرخ در لایه Route |

## 5. طراحی (Design)
- `Pure\Security\Captcha` با API: `newCode(): array{token,image}`، `emit(png)` و `verify(token,input): bool`.
- Session کلیدهای `captcha.<token>` = `['h' => هش، 'exp' => ts]`؛ توکن از `bin2hex(random_bytes(16))`.
- تصویر: `imagecreatetruecolor` + نویز نقطه‌ای/خطی + `imagestring` با فونت ۵؛ خروجی با `ob_start` → `imagepng`.
- Decompression/hardening: چون فقط تصویر «تولید» می‌کنیم ریسک image bomb وجود ندارد؛ اگر روزی تصویر کاربر decode شود، پیش از decode سقف بایت و ابعاد چک شود (§8).

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

namespace Pure\Security;

use RuntimeException;

/** Captcha سبک GD — ذخیره هش در Session، مقایسه زمان‌ثابت، یک‌بارمصرف. */
final class Captcha
{
    private const W = 160;
    private const H = 48;
    private const LEN = 5;
    private const TTL = 180; // ثانیه
    /** الفبای بدون ابهام: بدون 0/O/1/I برای خوانایی بهتر */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(private readonly string $hashKey) // کلید سرور برای HMAC
    {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('GD در دسترس نیست؛ از MathCaptcha استفاده کنید');
        }
    }
    /** تولید توکن + تصویر PNG؛ در Session فقط هش ذخیره می‌شود. */
    public function newCode(): array
    {
        $alpha = self::ALPHABET; $max = strlen($alpha);
        $code = '';
        foreach (random_bytes(self::LEN) as $b) { // منبع تصادفی امن
            $code .= $alpha[$b % $max];
        }
        $token = bin2hex(random_bytes(16));
        $_SESSION['captcha.' . $token] = [
            'h'   => hash_hmac('sha256', $code, $this->hashKey),
            'exp' => time() + self::TTL,
        ];
        return ['token' => $token, 'image' => $this->draw($code)];
    }
    /** خروجی HTTP تصویر با هدرهای امن. */
    public function emit(string $png): void
    {
        header('Content-Type: image/png');
        header('Content-Length: ' . strlen($png));
        header('Cache-Control: no-store, no-cache, must-revalidate'); // کش ممنوع
        echo $png;
    }
    /** اعتبارسنجی؛ یک‌بارمصرف + انقضا + مقایسه زمان‌ثابت. */
    public function verify(string $token, string $input): bool
    {
        $key = 'captcha.' . $token;
        $rec = $_SESSION[$key] ?? null;
        unset($_SESSION[$key]); // هر تلاش مصرف می‌شود؛ حدس تکراری ممکن نیست
        if (!is_array($rec) || !is_string($rec['h'] ?? null) || time() > (int) $rec['exp']) {
            return false;
        }
        $hash = hash_hmac('sha256', strtoupper(trim($input)), $this->hashKey);
        return hash_equals($rec['h'], $hash); // بدون نشت زمانی
    }
    /** رسم تصویر: پس‌زمینه، نویز، متن. */
    private function draw(string $code): string
    {
        $im = imagecreatetruecolor(self::W, self::H);
        if ($im === false) { throw new RuntimeException('GD ناموفق در ساخت تصویر'); }
        $bg = imagecolorallocate($im, 246, 247, 250); $fg = imagecolorallocate($im, 24, 49, 83);
        imagefilledrectangle($im, 0, 0, self::W, self::H, $bg);
        // نویز نقطه‌ای برای شکستن OCR ساده
        for ($i = 0; $i < 220; ++$i) {
            $c = imagecolorallocate($im, random_int(120, 220), random_int(120, 220), random_int(120, 220));
            imagesetpixel($im, random_int(0, self::W - 1), random_int(0, self::H - 1), $c);
        }
        for ($i = 0; $i < 3; ++$i) {
            $c = imagecolorallocate($im, random_int(140, 200), random_int(140, 200), random_int(140, 200));
            imageline($im, random_int(0, self::W), random_int(0, self::H), random_int(0, self::W), random_int(0, self::H), $c);
        }
        imagestring($im, 5, 22, 16, $code, $fg);
        ob_start(); imagepng($im);
        $png = (string) ob_get_clean(); imagedestroy($im);
        return $png;
    }
}
```

## 7. مثال استفاده (Usage)
فایل `bin/captcha-img.php` (نقطه تصویر):
```php
<?php
declare(strict_types=1);
use Pure\Security\Captcha;
session_start(); // در مسیر واقعی از scaffold session.php استفاده کنید
$c = new Captcha(getenv('APP_HASH_KEY') ?: 'dev-hash-key');
$made = $c->newCode();
$_SESSION['last_token'] = $made['token'];
$c->emit($made['image']);
```
اجرا: `bin/php bin/captcha-img.php > captcha.png` → یک PNG پنج‌نویسه‌ای با نویز تولید می‌شود.
اعتبارسنجی در پردازش فرم: `$ok = $captcha->verify($_POST['captcha_token'], $_POST['captcha_code']);`
خروجی انتظاری: تلاش اول با کد درست در مهلت ۱۸۰ ثانیه → `true`؛ تلاش دوم با همان توکن → `false` (یک‌بارمصرف).

## 8. محدودیت‌ها و هشدارها (Limitations)
- کپچای تصویری برای همه کاربران مناسب نیست (فونت داخلی `imagestring` چرخش/اعوجاج ندارد)؛ گزینه Math Captcha در §4 برای دسترس‌پذیری الزامی و در برابر OCR مؤثرتر است.
- ⚠️ Decompression/hardening: الان فقط تولید تصویر داریم؛ اگر روزی ورودی تصویر کاربر decode شود، پیش از آن با `getimagesize` و سقف بایت ابعاد را محدود کنید تا حافظه دود نشود (image bomb).
- Session باید فعال و امن باشد (Cookie HttpOnly/SameSite طبق scaffold session.php)؛ در غیر این صورت کپچا بی‌معناست.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes، hash_hmac، hash_equals، بدون توابع ممنوعه)
- [ ] هدر image/png + Cache-Control: no-store
- [ ] کد یک‌بارمصرف با مهلت انقضا + گزینه دسترس‌پذیر مستند شده

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/book.image.php — GD
- https://www.php.net/manual/en/function.imagepng.php — خروجی PNG
- https://www.php.net/manual/en/function.random-bytes.php — تولید امن کد
- https://www.php.net/manual/en/function.hash-equals.php — مقایسه زمان‌ثابت
- ارجاع درونی: scaffolds/session.php، scaffolds/crypto.php
