# R-12 — File Upload Service

## 1. هدف (Purpose)
دریافت امن فایل کاربر: اعتبارسنجی واقعی محتوا، ذخیره با نام تصادفی خارج از ریشهٔ عمومی، ارائه با URL موقت امضاشده و حذف کنترل‌شده؛ کاملاً با PHP خالص و اجرا با bin/php.

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/file-storage.php با کلاس Pure\Infra\FileStorage (متدهای put/get/delete/tempUrl/verifyTempUrl)
- scaffolds/csrf.php برای توکن فرم و scaffolds/validator.php برای اعتبارسنجی ورودی
- دایرکتوری storage/uploads خارج از ریشهٔ عمومی با مجوز 0770

## 3. مفهوم (Concept)
به نام و نوعِ ادعایی فایل اعتماد نمی‌شود: MIME واقعی با finfo تعیین، اندازه سنجیده و پسوند فقط از whitelist گرفته می‌شود. فایل با نام bin2hex(random_bytes(16)) ذخیره می‌شود تا مسیر قابل حدس نباشد. ارائه از طریق URL موقتِ امضاشده با hash_hmac انجام و امضا با hash_equals بررسی می‌شود و پس از TTL منقضی است. حذف فقط با شناسهٔ منطبق بر الگوی امن انجام می‌شود تا Path Traversal ممکن نشود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب |
| --- | --- | --- |
| ذخیره در public/uploads | سرو بدون کد | اجرای فایل آپلودشده؛ لینک دائمی |
| ذخیره خارج + استریم کنترل‌شده | کنترل دسترسی کامل | کد بیشتر (این Recipe) |
| URL امضاشده با TTL | اشتراک‌گذاری موقت امن | نیاز به ساعت همگام |
| ذخیره در دیتابیس BLOB | تراکنشی و یکپارچه | سنگین کردن DB |

## 5. طراحی (Design)
- سرویس UploadService با متدهای accept(array $file, string $csrf): string و url(string $id, int $ttl): string و remove(string $id): void
- پذیرش فقط PNG/JPEG/PDF با سقف ۲ مگابایت و پسوند متناظر با MIME واقعی
- FileStorage مسیر ذخیره و امضای URL را مدیریت می‌کند (tempUrl با HMAC)
- ارائه با headerهای Content-Type و X-Content-Type-Options: nosniff و بدون اجرا

## 6. پیاده‌سازی (Implementation)

### گام ۱: سرویس آپلود و اعتبارسنجی محتوا
```php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/file-storage.php';
require __DIR__ . '/../scaffolds/csrf.php';

final class UploadService
{
    private const ALLOWED = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'application/pdf' => 'pdf'];
    private const MAX_BYTES = 2_097_152;

    public function __construct(private \Pure\Infra\FileStorage $storage) {}

    public function accept(array $file, string $csrfToken): string
    {
        if (!hash_equals((string) ($_SESSION['csrf'] ?? ''), $csrfToken)) {
            throw new \RuntimeException('CSRF token mismatch');
        }
        if (($file['error'] ?? \UPLOAD_ERR_NO_FILE) !== \UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException('upload failed');
        }
        if (($file['size'] ?? 0) < 1 || $file['size'] > self::MAX_BYTES) {
            throw new \InvalidArgumentException('size out of range');
        }
        $mime = (new \finfo(\FILEINFO_MIME_TYPE))->file($file['tmp_name'])
            ?: 'application/octet-stream';
        if (!isset(self::ALLOWED[$mime])) {
            throw new \InvalidArgumentException('mime not allowed');
        }
        $id = bin2hex(random_bytes(16)) . '.' . self::ALLOWED[$mime];
        $this->storage->put($file['tmp_name'], $id, $mime);
        return $id;
    }
}
```

### گام ۲: URL موقت امضاشده
```php
// صدور لینک از scaffold
public function url(string $id, int $ttl = 300): string
{
    return $this->storage->tempUrl($id, $ttl); // /files?id=..&exp=..&sig=..
}

// سمت ارائه: امضا و انقضا با hash_equals بررسی می‌شود
$id  = (string) ($_GET['id'] ?? '');
if (!$storage->verifyTempUrl($id, (string) ($_GET['exp'] ?? ''), (string) ($_GET['sig'] ?? ''))
    || (int) $_GET['exp'] < time()) {
    http_response_code(403);
    exit('expired or invalid signature');
}
$file = $storage->get($id); // ['path' => ..., 'mime' => ...]
header('Content-Type: ' . $file['mime']);
header('X-Content-Type-Options: nosniff');
readfile($file['path']);
```

### گام ۳: حذف امن
```php
public function remove(string $id): void
{
    if (preg_match('/^[a-f0-9]{32}\.(png|jpg|pdf)$/', $id) !== 1) {
        throw new \InvalidArgumentException('bad id'); // فقط الگوی مجاز
    }
    $this->storage->delete($id); // داخل scaffold فقط با basename و داخل ریشهٔ storage
}
```

### گام ۴: شبیه‌سازی اجرا در CLI
```php
session_start();
$_SESSION['csrf'] = bin2hex(random_bytes(16));
$svc = new UploadService(new \Pure\Infra\FileStorage(__DIR__ . '/../storage/uploads'));
$id = $svc->accept([
    'tmp_name' => __DIR__ . '/sample.png',
    'size'     => filesize(__DIR__ . '/sample.png') ?: 0,
    'error'    => \UPLOAD_ERR_OK,
], $_SESSION['csrf']);
echo $svc->url($id, 60), PHP_EOL;
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/upload-demo.php
# خروجی انتظاری:
# /files?id=3f9c…&exp=1717240000&sig=8a1b…
# دسترسی با همان URL → محتوای فایل (با Content-Type درست)
# دستکاری یک کاراکتر sig یا انقضا → 403 expired or invalid signature
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- آنتی‌ویروس (مثل clamscan) نیازمند exec است که ممنوع است؛ فیلتر MIME جایگزین امنیت کامل نیست.
- در sandbox پردازش‌ها ephemeral هستند؛ فایل‌های آپلودی بین اجراها فقط در مسیر پروژه می‌مانند.
- درایور pdo_sqlite غایب است؛ متادیتای فایل را در MariaDB پورت 13306 یا فایل JSON نگه دارید.
- این Recipe برای CLI با bin/php شبیه‌سازی شده؛ در HTTP واقعی همان منطق با $_FILES اجرا می‌شود.
- readfile برای فایل‌های بزرگ سنگین است؛ سقف ۲MB در این سرویس تثبیت شده است.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (finfo، نام تصادفی با random_bytes، امضای HMAC و hash_equals، CSRF)
- [ ] مسیر ذخیره خارج از ریشهٔ عمومی و حذف مقاوم به Path Traversal است

## 10. منابع و ارجاعات (References)
- PHP: finfo — https://www.php.net/manual/book.fileinfo.php
- PHP: move_uploaded_file — https://www.php.net/manual/function.move-uploaded-file.php
- PHP: hash_hmac — https://www.php.net/manual/function.hash-hmac.php
- PHP: hash_equals — https://www.php.net/manual/function.hash-equals.php
