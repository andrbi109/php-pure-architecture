# C-22 — File Upload Handler

## 1. هدف (Purpose)
استاندارد پذیرش فایل آپلودی کاربر: اعتبارسنجی MIME واقعی با `finfo` (نه به `Content-Type` اظهاری مرورگر اعتماد کردن)، سقف اندازه، پسوند whitelist، نام‌گذاری تصادفی و ذخیره‌ی خارج از webroot با FileStorage (سند C-21). نتیجه: مسیرهای رایج حملات آپلود بسته می‌شود. مکمل امنیتی: سند S-30.

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/file-storage.php` در `src/Pure/Infra/FileStorage.php` (سند C-21).
- پسوند `fileinfo` فعال در PHP (هسته‌ی بیلد استاتیک موجود است).
- پارامتر `upload_max_filesize`/`post_max_size` در php.ini ini؛ Handler خودش سقف بایتی هم چک می‌کند.
- sandbox: اجرا با `bin/php`؛ آپلود واقعی از route POST با `scripts/serve.sh` تست می‌شود.

## 3. مفهوم (Concept)
سه لایه‌ی اعتبارسنجی مستقل:
1. **خطای PHP آپلود**: `$_FILES[x]['error']` باید `UPLOAD_ERR_OK` باشد؛ بقیه کدها یعنی اندازه‌ی ini، partial یا no-file.
2. **MIME واقعی**: با `finfo(FILEINFO_MIME_TYPE)` روی فایل tmp؛ خروجی از «magic bytes» فایل می‌آید نه اظهار کلاینت. این MIME باید دقیقاً یکی از مقادیر whitelist باشد.
3. **پسوند whitelist دوطرفه**: از جدول `mime → ext` ایمن نگاشت می‌شود؛ پسوند اظهاری کاربر فقط برای نمایش استفاده می‌شود و هرگز در مسیر ذخیره نمی‌آید.

سپس **نام تصادفی** `bin2hex(random_bytes(16)) . '.' . $ext` ساخته می‌شود — نام اصلی کاربر دور ریخته می‌شود (خطر مسیر/دستور/overwrite صفر) و فایل **خارج از webroot** ذخیره می‌شود؛ سرو فقط از مسیر کنترل‌شده (سند C-21 §5).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه اعتبارسنجی | مزیت | ریسک | تصمیم |
|---|---|---|---|
| اعتماد به `$_FILES[x]['type']` | ساده‌ترین | کاملاً قابل جعل توسط کلاینت | ممنوع |
| پسوند whitelist تنها | ساده | MIME پشت پسوند می‌تواند php باشد | کافی نیست |
| `finfo` + پسوند whitelist دوطرفه | magic bytes + محدودیت صریح | بای‌پاس‌های polyglot باقی است | انتخاب |
| Image re-encode با GD | نابودکردن payload چسبیده | وابستگی GD؛ افت کیفیت | اختیاری برای تصاویر |
| ذخیره در webroot با نام کاربر | بدون کد | RCE/overwrite/traversal | ممنوع (S-30) |

مقایسه با جایگزین کل: کتابخانه‌های آپلود ویژه checkهای بیشتری (chunk، antivirus hook) دارند ولی وابستگی خارجی‌اند؛ Handler ما با finfo و whitelist همان امنیت خط پایه را می‌دهد.

## 5. طراحی (Design)
```
POST multipart (Request scaffold)
   └─ UploadHandler->handle($file, 'uploads/2025')
        ├─ 1) error === UPLOAD_ERR_OK ؟
        ├─ 2) size در [1, 10MB] ؟
        ├─ 3) finfo FILEINFO_MIME_TYPE ─► mime واقعی
        ├─ 4) ALLOWED[mime] ─► ext (whitelist دوطرفه)
        ├─ 5) name = bin2hex(random_bytes(16)) . '.' . ext
        └─ 6) FileStorage->put('uploads/2025/<name>')   ← خارج از webroot
   └─ پاسخ: [ok => true, path, mime, size] | [ok => false, error]
```
تصمیم‌ها: (۱) whitelist در ثابت کلاس و فقط تصاویر/PDF برای نمونه؛ توسعه فقط با افزودن به همین جدول. (۲) محتوا با stream خوانده می‌شود تا فایل‌های بزرگ memory-safe باشند (اینجا برای خوانایی `file_get_contents` روی tmp). (۳) مسیر مقصد فقط از کد می‌آید، هرگز از نام فایل کاربر.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

namespace Pure\Infra;

use RuntimeException;

final class UploadHandler
{
    /** whitelist دوطرفه: MIME واقعی → پسوند مجاز (S-30) */
    private const ALLOWED = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];
    private const MAX_SIZE = 10 * 1024 * 1024; // ۱۰MB

    public function __construct(private readonly FileStorage $storage) {}

    /** @return array{ok:bool, path?:string, error?:string} */
    public function handle(array $file, string $destDir): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'upload error code=' . (string) ($file['error'] ?? -1)];
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size < 1 || $size > self::MAX_SIZE) {
            return ['ok' => false, 'error' => 'size out of range'];   // دفاع DoS
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['ok' => false, 'error' => 'not an uploaded file'];
        }
        // MIME واقعی از magic bytes — اظهار کلاینت بی‌ارزش است
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        $ext  = self::ALLOWED[$mime] ?? null;                     // whitelist دوطرفه
        if ($ext === null) {
            return ['ok' => false, 'error' => 'mime not allowed: ' . $mime];
        }
        // نام تصادفی؛ نام کاربر در مسیر نمی‌آید (ضد traversal/overwrite)
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $rel  = $destDir . '/' . $name;
        if (!$this->storage->put($rel, (string) file_get_contents($tmp))) {
            return ['ok' => false, 'error' => 'storage write failed'];
        }
        return ['ok' => true, 'path' => $rel, 'mime' => $mime, 'size' => $size];
    }
}
```

سرو امن (route دانلود): فقط مسیرِ ذخیره‌شده در DB پاسخ می‌شود، headerContent-Type از whitelist MIME در ثبت لحظه‌ی آپلود می‌آید و `X-Content-Type-Options: nosniff` ست می‌شود تا مرورگر MIME اظهاری نپذیرد.

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "src/autoload.php";
use Pure\Infra\FileStorage; use Pure\Infra\UploadHandler;
$h = new UploadHandler(new FileStorage("data/storage", "dev-only-secret"));
// شبیه‌سازی رکورد PHP آپلود؛ tmp فایلِ ساخته‌شده با محتوای PHP مخرب
$tmp = tempnam(sys_get_temp_dir(), "up");
file_put_contents($tmp, "<?php echo 1;");
var_dump($h->handle(["error" => UPLOAD_ERR_OK, "size" => 15, "tmp_name" => $tmp], "uploads/2025"));
// فایل PNG واقعی
file_put_contents($tmp, hex2bin("89504e470d0a1a0a"));
var_dump($h->handle(["error" => UPLOAD_ERR_OK, "size" => 8, "tmp_name" => $tmp], "uploads/2025"));
'
```
خروجی انتظاری: آرایه‌ی اول `ok=false` با `mime not allowed: text/x-php` (فایل PHP رد می‌شود حتی اگر پسوند png اظهار شود) و آرایه‌ی دوم `ok=true` با `path=uploads/2025/<hex-32>.png` — یعنی MIME واقعی جلوی spoofing را گرفت.

## 8. محدودیت‌ها و هشدارها (Limitations)
جدول حملات آپلود و دفاع‌ها (تفصیل در سند S-30):

| حمله | سناریو | دفاع در Handler |
|---|---|---|
| Path Traversal در نام فایل | `../../evil.php` در name | نام تصادفی؛ نام کاربر دور ریخته |
| MIME Spoofing | اظهار `image/png` برای فایل PHP | finfo روی magic bytes + whitelist دوطرفه |
| اجرای کد از webroot | آپلود .php داخل public | ذخیره خارج از webroot + سرو کنترل‌شده |
| Polyglot/GIF+PHP | payload چسبیده به تصویر | whitelist اکید؛ اختیاری re-encode GD |
| DoS حجمی | آپلود چندصدمگابایتی | سقف بایتی صریح + post_max_size |
| Double extension | `x.php.png` | پسوند از MIME تعیین می‌شود نه نام |

- finfo نوع کلی می‌دهد؛ SVG عمداً در whitelist نیست (XSS داخلی SVG) — اگر لازم شد، sanitize مستقل لازم است.
- آپلود هم‌زمان چند فایل: حلقه روی `$_FILES` و فراخوانی handle برای هر یک.
- در sandbox دایرکتوری `data/storage` ماندگار است؛ نام‌های تصادفی بین نشست‌ها حفظ می‌شوند.
- امنیت: بدون توابع ممنوع؛ هیچ دستور سیستمی برای چک فایل لازم نیست؛ همه‌ی مسیرها از FileStorage پاک‌سازی می‌شوند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (fileinfo هسته است)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (finfo + whitelist دوطرفه + نام تصادفی + خارج از webroot + سقف اندازه)
- [ ] جدول حملات آپلود و دفاع‌ها مستند و به S-30 ارجاع دارد

## 10. منابع و ارجاعات (References)
- php.net/manual/function.finfo-file.php — MIME واقعی از magic bytes
- php.net/manual/features.file-upload.errors.php — کدهای خطای آپلود
- php.net/manual/function.is-uploaded-file.php — اطمینان از tmp واقعی POST
- php.net/manual/function.random-bytes.php — نام تصادفی امن
- `scaffolds/file-storage.php` — ذخیره‌ی امن (سند C-21)
- سند S-30 (فهرست کامل حملات)، ADR-0008 (Security Baseline)
