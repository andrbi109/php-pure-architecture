# S-26 — Path Traversal

## 1. هدف (Purpose)
جلوگیری از خروج از ریشه‌ی ذخیره‌سازی (Path Traversal / Directory Escape) در تمام عملیات فایل: پاک‌سازی مسیر نسبی، `realpath` و whitelist — با ارجاع به scaffolds/file-storage.php با مسیر امن.

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/file-storage.php با `Pure\Infra\FileStorage` (root + پاک‌سازی مسیر)
- آشنایی با `realpath`، `basename`، `str_contains`
- قاعده: مسیر کاربر همیشه «نسبی به root» است؛ مسیر مطلق هرگز از ورودی نمی‌آید
- مجوزهای فایل سرور (کاربر وب فقط روی root خوانش/نوشت دارد)

## 3. مفهوم (Concept)
Path Traversal یعنی عبور از root با `..` یا مسیر مطلق: `GET /download?file=../../config/.env`. دفاع چندلایه: (۱) پاک‌سازی — حذف `..`، NUL byte (`\0` قدیم C-string terminator) و backslash ویندوز، و نگه‌داشتن segmentهای تمیز؛ (۲) ترکیب مسیر کامل و بررسی prefix با `realpath` — مسیر واقعی باید داخل root واقعی باشد (ضد symlink و به‌هم‌ریختگی)؛ (۳) whitelist — برای مسیرهایی با الگوی معلوم (مثل دانلود فقط از `uploads/` پیشوند مجاز). `basename($p)` هرگز به‌تنهایی کافی نیست چون `../../etc/passwd` به `passwd` تبدیل می‌شود اما محدودکردن به یک پوشه ممکن است کافی باشد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| دفاع | پوشش | ضعف | وضعیت |
|---|---|---|---|
| پاک‌سازی + realpath prefix (این سند) | کامل شامل symlink | نیاز به وجود فایل برای realpath | ✅ انتخاب‌شده |
| حذف `..` با str_replace | متوسط | `....//` بازسازی می‌کند | ⚠️ فقط لایه‌ی اول |
| basename فقط | ضعیف | ساختار پوشه از بین می‌رود | ⚠️ محدود به upload ساده |
| whitelist کامل مسیرها | قوی | نگهداشت با هر فایل جدید | ⚠️ مسیرهای ثابت |
| chroot/open_basedir | سطح OS/PHP | محیطی و سراسری | ✅ مکمل infra |

مقایسه با جایگزین: حذف ساده‌ی `..` با بازسازی الگو (`....//`) و encoding (`%2e%2e/` — اگر قبل از decode چک شود) دور زده می‌شود؛ مقایسه‌ی `realpath` روی مسیر نهایی، مستقل از شکل ورودی، درون‌بودن را تضمین می‌کند.

## 5. طراحی (Design)
- `cleanRel`: split با `/`، حذف `..`، `.`، `''`، `\0` و backslash → بازسازی امن (FileStorage::cleanRel)
- `fullPath`: `root . '/' . cleanRel` و سپس تایید `str_starts_with(realpath($full), realpath($root))`
- همه‌ی متدها (put/get/delete/url/tempUrl) فقط مسیر نسبی می‌پذیرند؛ ورودی مطلق reject
- نام فایل جدید تولیدی از سرور (`bin2hex(random_bytes)`) — نام اصلی فقط به‌عنوان metadata ذخیره شود
- URL امضاشده‌ی موقت (`tempUrl/verifyTempUrl`) برای دانلود عمومی — مسیر در امضاست، دستکاری نامعتبر

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Infra;

final class SafeDownload {
    public function __construct(
        private readonly string $root,
        private readonly \Pure\Infra\FileStorage $fs,
    ) {}
    /** تایید نهایی با realpath — ضد symlink و بازسازی مسیر */
    private function guard(string $rel): string {
        $full = rtrim($this->root, '/\\') . '/' . str_replace(['\\', "\0"], '/', $rel);
        if (str_contains($full, '..')) { throw new \RuntimeException('traversal attempt'); } // لایه‌ی ۱
        $real = realpath($full);
        $realRoot = realpath($this->root);
        if ($real === false || $realRoot === false || !str_starts_with($real, $realRoot . DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException('path outside storage root'); // لایه‌ی ۲
        }
        return $real;
    }
    public function download(string $rel): string {
        if (!str_starts_with($rel, 'uploads/')) { throw new \RuntimeException('area not allowed'); } // whitelist
        return $this->guard($rel) !== '' ? (string) $this->fs->get($rel) : '';
    }
}
```

❌ **ناامن:**
```php
$file = $_GET['file'];                         // ../../config/.env یا /etc/passwd
echo file_get_contents($_SERVER['DOCUMENT_ROOT'] . '/files/' . $file);
```
دلیل: ورودی مستقیماً به مسیر چسبانده می‌شود؛ `../..` به بالای root می‌رود و هر فایل سرور (env، کد) خوانده می‌شود.

✅ **امن:**
```php
$fs = new \Pure\Infra\FileStorage('/var/app-data', $secret);
$bytes = $fs->get('uploads/2024/' . basename($name)); // cleanRel + root ثابت داخل FileStorage
```
دلیل: FileStorage مسیر را پاک‌سازی، root را نقطه‌ی قفل می‌کند و خروج از root با `..`/مطلق/NUL ناممکن می‌شود.

## 7. مثال استفاده (Usage)
با scaffolds/file-storage.php:

```bash
bin/php -r '
require "scaffolds/file-storage.php";
$tmp = sys_get_temp_dir() . "/fsdoc-" . bin2hex(random_bytes(3));
$fs = new \Pure\Infra\FileStorage($tmp, "hmac-secret-32-bytes-xxxxxxxxxxxx");
$fs->put("uploads/a.txt", "سلام محتوا");
var_dump($fs->get("uploads/a.txt"));
var_dump($fs->get("../etc/passwd"));        // پاک‌سازی → خارج از root → null
var_dump($fs->get("uploads/../../secret")); // بازسازی مسیر → null
var_dump($fs->exists("uploads\\..\\..\\env")); // backslash ویندوزی → null
'
```

خروجی انتظاری:
```
string(19) "سلام محتوا"
NULL
NULL
NULL
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- realpath فقط برای فایل موجود جواب می‌دهد؛ برای مسیر نوشتنِ فایل جدید، check روی دایرکتوری والد انجام شود.
- پاک‌سازی `..` قبل از decode URL انجام شود؛ `%2e%2e` اگر بعداً decode شود باز هم cleanRel می‌گیردش اما ترتیب خط لوله مهم است.
- symlink داخل root می‌تواند به بیرون اشاره کند؛ realpath-guard این را می‌گیرد اما creating symlink توسط کاربر باید مسدود شود.
- open_basedir در php.ini مکمل خوبی است ولی رفتار اپ نباید به آن وابسته باشد.
- دانلود عمومی بدون امضا (url()) فقط برای فایل‌های واقعاً عمومی؛ حساس‌ها حتماً tempUrl با TTL.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ مسیر مطلقی از ورودی کاربر ساخته نمی‌شود (grep `fopen(.*\$_` / `file_get_contents(.*\$_`)
- [ ] تست traversal (`../`، مطلق، NUL، backslash، encoding) در مجموعه‌ی تست‌ها موجود است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.realpath.php
- https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html
- https://owasp.org/www-community/attacks/Path_Traversal
