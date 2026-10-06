# S-30 — File Upload Vulnerabilities

> پوشه‌ی حملات امنیتی · سطح خطر: حیاتی (Critical) · OWASP A04:2021 — Insecure Design · مرتبط با سند S-32 و C-21

## 1. هدف (Purpose)
استانداردسازی آپلود فایل کاربر به‌گونه‌ای که هیچ فایل آپلودی نتواند اجرا شود، مسیر وب‌روت را آلوده کند یا محتوا را جایگزین کند. چهار ستون دفاع: MIME واقعی با `finfo`، ذخیره‌ی **خارج از webroot**، نام‌گذاری تصادفی با `random_bytes` و لیست سفید/سیاه پسوند.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولدها: `scaffolds/file-storage.php` (`Pure\Infra\FileStorage` برای ذخیره و آدرس‌دهی) و `scaffolds/logger.php`.
- خط پایه‌ی SQL: Prepared Statement برای متادیتای فایل (سند S-11).
- خوانش سند S-32 (سروکردن فایل با `nosniff`) — آپلود و سرو، دو سوی یک مدار امنیتی‌اند.

## 3. مفهوم (Concept)
اگر فایل آپلودی داخل webroot با پسوند اجراشدنی ذخیره شود، آدرس آن مستقیماً Webshell می‌شود. مهاجم MIME را در کلاینت جعل می‌کند (`Content-Type` فرم اعتمادپذیر نیست)، پس‌وند را با «double extension» (`shell.php.jpg`) جعل می‌کند یا فایل SVG آلوده به اسکریپت می‌فرستد که هنگام نمایش، XSS می‌شود. دفاع‌ها لایه‌ای باید باشند، چون هیچ تک‌فیلتری کافی نیست.

## 4. تحلیل گزینه‌ها (Trade-offs)

| دفاع | محافظت در برابر | نقص | وضعیت |
|---|---|---|---|
| MIME واقعی با `finfo` (بایت‌های فایل) | جعل Content-Type کلاینت | امضای فایل ضعیف هنوز ممکن است؛ فایل‌های binary با امضای مجاز | ✅ خط پایه |
| ذخیره خارج webroot + سرو از کنترلر | اجرای مستقیم فایل | overhead برای فایل بزرگ (استریم کنید) | ✅ خط پایه |
| نام تصادفی `bin2hex(random_bytes(16))` | تخمین مسیر، Overwrite، Enumerate | نگاشت نام اصلی باید در DB بماند | ✅ خط پایه |
| whitelist پسوند | اجرای php/phtml/phar | spoof با double extension → با نام تصادفی بی‌اثر | ✅ |
| blacklist پسوند | اجرای php/phtml/phar | همیشه ناقص (`.pht`, `.phar`, `shtml`…) | ✅ فقط به‌عنوان لایه‌ی دوم |
| اسکن ویروس/AV | بدافزار پنهان | وابستگی خارجی | ❌ خارج از ADR-0001 |

مقایسه با جایگزین: اعتماد به `$_FILES['x']['type']` (اعلان کلاینت) یا نام اصلی فایل، دو رایج‌ترین خطای مدل اعتماد است؛ هر دو در پیاده‌سازی زیر حذف شده‌اند.

## 5. طراحی (Design)
جریان آپلود در پنج گام ترتیبی: (۱) کنترل خطای `$_FILES` و اندازه؛ (۲) MIME واقعی با `finfo::FILE_MIME_TYPE` و تطبیق با whitelist؛ (۳) رد پسوندهای ممنوع (سیاه) از نام اصلی؛ (۴) تولید نام تصادفی + پسوند امن از whitelist؛ (۵) ذخیره خارج webroot با `FileStorage::put` و ثبت متادیتا با Prepared Statement. جدول حملات و دفاع‌ها:

| حمله | سناریو | دفاع خنثی‌کننده |
|---|---|---|
| PHP Webshell | آپلود `shell.php` و فراخوانی مستقیم | ذخیره خارج webroot + blacklist + whitelist |
| Double Extension | `shell.php.jpg` یا `.jpg.php` | نام‌گذاری تصادفی + whitelist پسوند خروجی |
| SVG XSS | SVG با `<script>` که به‌عنوان تصویر سرو می‌شود | SVG ممنوع یا سرو با `Content-Disposition: attachment` و `nosniff` |
| Content-Type جعلی | فرم با `type=image/png` روی webshell | `finfo` روی بایت‌های واقعی |
| Path Traversal در نام | `../../config.php` | نام توسط سرور تولید می‌شود، نه کلاینت |
| Overwrite / Race | جایگزینی فایل موجود | نام یکتا از `random_bytes` |

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — اعتماد به کلاینت و webroot
move_uploaded_file($_FILES['f']['tmp_name'],
    $_SERVER['DOCUMENT_ROOT'] . '/uploads/' . $_FILES['f']['name']);
// دلیل خطر: type و name هر دو از کلاینت می‌آیند؛ shell.php و ../../ هر دو رد می‌شوند؟ نه!
// مستقیم داخل webroot ذخیره می‌شود → RCE؛ و نام اصلی امکان Traversal/Overwrite دارد.
```

```php
// ✅ امن — آپلود چهارلایه
use Pure\Infra\FileStorage;

final class SecureUpload {
    private const ALLOWED = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];
    private const BANNED_EXT = ['php', 'phtml', 'php3', 'phar', 'pht', 'cgi', 'pl', 'py', 'htaccess'];

    public static function handle(array $file, FileStorage $storage, int $maxBytes = 5_000_000): string {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { throw new RuntimeException('خطای آپلود'); }
        if (($file['size'] ?? 0) > $maxBytes) { throw new RuntimeException('حجم بیش از حد'); }
        if (!is_cli() && !is_uploaded_file($file['tmp_name'])) { throw new RuntimeException('منبع نامعتبر'); }

        $realMime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']); // بایت‌های واقعی
        if (!in_array($realMime, self::ALLOWED, true)) { throw new RuntimeException('نوع مجاز نیست'); }
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (in_array($ext, self::BANNED_EXT, true)) { throw new RuntimeException('پسوند ممنوع'); }

        $ext = array_search($realMime, self::ALLOWED, true);        // پسوند از MIME واقعی
        $name = bin2hex(random_bytes(16)) . '.' . $ext;              // نام سرور-محور
        if (!$storage->put('uploads/' . $name, file_get_contents($file['tmp_name']))) {
            throw new RuntimeException('ذخیره ناموفق');               // خارج از webroot
        }
        return $name; // نام اصلی فقط در DB با Prepared Statement ثبت می‌شود
    }
}
```
دلیل امن بودن: MIME از بایت‌ها می‌آید؛ پسوند خروجی از whitelist استخراج می‌شود؛ نام کاملاً تصادفی است؛ محل ذخیره بیرون webroot است و سرو کردن فقط از طریق کنترلر با هدرهای امن (سند S-32) انجام می‌شود.

## 7. مثال استفاده (Usage)
از ریشه‌ی پروژه با `bin/php`:
```bash
$ bin/php -r 'require "scaffolds/file-storage.php";
echo (new finfo(FILEINFO_MIME_TYPE))->file("/etc/passwd"), PHP_EOL;'
text/plain          ← MIME واقعی، مستقل از نام/کلاینت
$ bin/php -r 'var_dump(bin2hex(random_bytes(4)));'
string(8) "9f2c…"   ← نام تصادفی در هر اجرا متفاوت است
```
خروجی انتظاری: فایل آلوده (`<?php ... ?>` با نام photo.jpg) به‌دلیل MIME واقعی `text/x-php` رد می‌شود و هرگز در webroot نوشته نمی‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `finfo` امضای ابتدای فایل را می‌بیند؛ محتوای پشت‌بندِ مخرب داخل PNG مجاز ممکن است دیده نشود — پس فایل‌های آپلودی را همیشه «خام» و non-executable سرو کنید.
- در CLI (`bin/php`) تابع `is_uploaded_file` همیشه false است؛ به همین دلیل چک منبع در کد با `!is_cli()` گارد شده است.
- فایل‌های بزرگ را با `Response::fileStream` استریم کنید تا حافظه پر نشود.
- انتقال فایل به storage دوم (S3 و مانند آن) از محدوده‌ی سیاست zero-dependency خارج است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ فایل آپلودی داخل webroot نوشته نمی‌شود و SVG مستقیماً سرو نمی‌شود

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.finfo-file.php
- php.net: https://www.php.net/manual/en/function.is-uploaded-file.php
- OWASP Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html
