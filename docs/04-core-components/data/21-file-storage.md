# C-21 — File Storage Manager

## 1. هدف (Purpose)
یک abstraction «دیسک» برای ذخیره‌ی فایل‌های اپلیکیشن خارج از webroot: عملیات put/get/delete/exists، تولید URL عمومی، و URL موقت امضاشده با HMAC-SHA256 با انقضای زمانی. نتیجه: هیچ مسیر واقعی فایل به کاربر نشت نمی‌کند و سرو هر فایل از مسیر کنترل‌شده می‌گذرد. پیاده‌سازی مرجع: `scaffolds/file-storage.php` (کلاس `Pure\Infra\FileStorage`).

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/file-storage.php` در `src/Pure/Infra/FileStorage.php`.
- Secret امضا از env (`SIGNING_SECRET`) با سند S-43؛ هرگز داخل کد.
- دایرکتوری ذخیره خارج از `public/` با chmod 0770 (Security Baseline — ADR-0008).
- سرو فایل: یک route ساده که با `readfile` + headers درست ارسال می‌کند (§7).

## 3. مفهوم (Concept)
FileStorage دو مسئولیت دارد:
1. **مسیر امن**: هر مسیر نسبی با `cleanRel` پاک‌سازی می‌شود — حذف `..`، NUL بایت و `\` ویندوزی، فیلتر اجزای خالی و `.`؛ سپس join به `root`. نتیجه: خروج از root ناممکن است حتی با `../../etc/passwd`.
2. **امضا**: `tempUrl(path, ttl)` یک query با `expires` و `sig=HMAC(path|expires, secret)` می‌سازد؛ `verifyTempUrl` انقضا را می‌سنجد و امضا را با `hash_equals` مقایسه می‌کند (ضد timing attack). تغییر حتی یک کاراکتر مسیر یا زمان → امضای متفاوت → رد.

لایه‌ی abstraction دیسک (`Disk` interface) اجازه می‌دهد LocalDisk با S3-سبک یا درایورهای دیگر در آینده جایگزین شود؛ در این مخزن فقط LocalDisk رسمی است (سیاست صفر وابستگی).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه سرو فایل | مزیت | ریسک | تصمیم |
|---|---|---|---|
| symlink فایل‌ها داخل webroot | بدون کد PHP | نشت لیست؛ کنترل دسترسی سخت | رد |
| سرو با PHP controller + session check | کنترل کامل دسترسی | سربار PHP در هر فایل | انتخاب پیش‌فرض |
| URL موقت امضاشده (HMAC) | بدون session؛ cacheable؛ انقضا | Secret باید محفوظ بماند | انتخاب برای فایل‌های عمومی‌شونده |
| ذخیره در webroot مستقیم | ساده‌ترین | اجرای کد آپلودی؛ bypass | ممنوع (سند S-30) |

مقایسه با جایگزین کل: ذخیره در دیتابیس (BLOB) تراکنشی و متمرکز است اما backup/سرو سنگین می‌شود؛ دیسک محلی با مسیر امن + URL امضا برای sandbox و استقرارهای سبک بهترین نسبت پیچیدگی/امنیت را دارد.

## 5. طراحی (Design)
```
App (upload/download service)
   └─ FileStorage(root=/var/data, secret=env)
        ├─ put(relPath, bytes) ─ cleanRel ─► mkdir -p + file_put_contents(LOCK_EX)
        ├─ get / delete / exists(relPath)
        ├─ url(relPath)            ─► /storage/<rel> (بدون امضا)
        └─ tempUrl(relPath, ttl)   ─► /storage/<rel>?expires=…&sig=HMAC-SHA256
             └─ verifyTempUrl(rel, expires, sig) ─► expires>=now && hash_equals(sig)

Route دانلود (public/index.php)
   /storage/{rel}?expires&sig ─► FileStorage->verifyTempUrl ─► readfile + Content-Type
```
تصمیم‌ها: (۱) `cleanRel` روی هر مسیر ورودیِ هر متد اجرا می‌شود (خط دفاع واحد). (۲) امضا روی «مسیر پاک‌شده + expires» محاسبه می‌شود تا نسخه‌ی canonical امضا شود. (۳) TTL حداقل ۱ ثانیه و max جلوگیری با caller. (۴) ساخت root خودکار در constructor با پیام خطای صریح.

## 6. پیاده‌سازی (Implementation)
کد کامل در `scaffolds/file-storage.php`؛ هسته‌ی امنیتی:

```php
<?php
declare(strict_types=1);

namespace Pure\Infra;

use RuntimeException;

final class FileStorage
{
    public function __construct(
        private readonly string $root,
        private readonly string $signingSecret,
    ) {
        if (!is_dir($root) && !mkdir($root, 0770, true) && !is_dir($root)) {
            throw new RuntimeException('cannot create storage root: ' . $root);
        }
    }

    /** پاک‌سازی مسیر نسبی: بدون ..، بدون NUL، بدون جداکننده‌ی ویندوز */
    private function cleanRel(string $relPath): string
    {
        $parts = [];
        foreach (explode('/', str_replace(['\\', "\0", '..'], '/', $relPath)) as $part) {
            if ($part !== '' && $part !== '.') { $parts[] = $part; }
        }
        if ($parts === []) { throw new RuntimeException('empty storage path'); }
        return implode('/', $parts);
    }

    private function fullPath(string $relPath): string
    { return rtrim($this->root, '/\\') . '/' . $this->cleanRel($relPath); }

    public function put(string $relPath, string $content): bool
    {
        $path = $this->fullPath($relPath);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) { return false; }
        return file_put_contents($path, $content, LOCK_EX) !== false;
    }

    public function get(string $relPath): ?string
    { $d = @file_get_contents($this->fullPath($relPath)); return $d === false ? null : $d; }

    public function delete(string $relPath): bool
    { return @unlink($this->fullPath($relPath)); }

    public function exists(string $relPath): bool
    { return is_file($this->fullPath($relPath)); }

    /** URL عمومی (بدون امضا) — فقط برای فایل‌های عمومی */
    public function url(string $relPath): string
    { return '/storage/' . $this->cleanRel($relPath); }

    /** URL موقت: expires + امضای HMAC روی مسیر پاک‌شده */
    public function tempUrl(string $relPath, int $ttlSeconds = 300): string
    {
        $expires = time() + max(1, $ttlSeconds);
        return $this->url($relPath) . '?expires=' . $expires . '&sig=' . $this->signature($relPath, $expires);
    }

    public function verifyTempUrl(string $relPath, int $expires, string $sig): bool
    {
        if ($expires < time()) { return false; }
        return hash_equals($this->signature($relPath, $expires), $sig); // ضد timing attack
    }

    private function signature(string $relPath, int $expires): string
    { return hash_hmac('sha256', $this->cleanRel($relPath) . '|' . $expires, $this->signingSecret); }
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "src/autoload.php";
use Pure\Infra\FileStorage;
$fs = new FileStorage("data/storage", getenv("SIGNING_SECRET") ?: "dev-only-secret");
$fs->put("uploads/2025/a.txt", "سلام");
echo "exists=", $fs->exists("uploads/2025/a.txt") ? "true" : "false", "\n";
$url = $fs->tempUrl("uploads/2025/a.txt", 60);
echo "url=", $url, "\n";
parse_str(parse_url($url, PHP_URL_QUERY), $q);
echo "verify=", $fs->verifyTempUrl("uploads/2025/a.txt", (int) $q["expires"], $q["sig"]) ? "true" : "false", "\n";
echo "tamper=", $fs->verifyTempUrl("uploads/2025/b.txt", (int) $q["expires"], $q["sig"]) ? "true" : "false", "\n";
try { $fs->get("../../etc/passwd"); } catch (RuntimeException $e) { echo "traversal blocked\n"; }
'
```
خروجی انتظاری: `exists=true`، URL شبیه `/storage/uploads/2025/a.txt?expires=1735…&sig=…`، سپس `verify=true`، `tamper=false` (امضا برای مسیر دیگر معتبر نیست) و `traversal blocked` (مسیر به `etc/passwd` داخل root پاک‌سازی می‌شود یا خطای «empty path» اگر فقط نقطه بماند).

## 8. محدودیت‌ها و هشدارها (Limitations)
- `cleanRel` مسیر را «بازنویسی» می‌کند نه رد؛ اگر می‌خواهید مسیر نامعتبر خطا بدهد، پس از پاک‌سازی، مسیر بازگشتی را با ورودی مقایسه و در عدم برابری استثنا بدهید.
- فقط درایور Local رسمی است؛ S3/HTTP Disk در این مخزن نیست و enqueue شدن آن یعنی وابستگی خارجی.
- سرو با `readfile` برای فایل‌های بزرگ stream نیست؛ برای ویدیو/بزرگ، X-Accel-Redirect یا streaming chunked لازم است.
- در sandbox مسیر `data/storage` ماندگار است؛ URLهای امضاشده بعد از restart پردازش MariaDB بی‌ربط‌اند (مربوط به فایل است نه DB) و Secret باید ثابت بماند وگرنه همه‌ی امضاها می‌شکنند.
- امنیت: Secret از env؛ بدون `..`؛ `hash_equals`؛ توابع ممنوع استفاده نشده‌اند؛ فایل اجرایی (`php`, `phtml`, …) را در whitelist سرو نکنید (سند C-22).
- SQLite/DB دخالتی ندارد؛ این لایه مستقل از پایگاه‌داده است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (پاک‌سازی مسیر ضد traversal، HMAC امضا، hash_equals، ذخیره خارج از webroot)
- [ ] URL موقت با انقضا و مقایسه‌ی امن تست شده

## 10. منابع و ارجاعات (References)
- php.net/manual/function.hash-hmac.php — امضای URL موقت
- php.net/manual/function.hash-equals.php — مقایسه‌ی امن زمانی
- php.net/manual/function.rename.php و file_put_contents — نوشتن با قفل
- php.net/manual/function.finfo-open.php — ارجاع به سند C-22 برای MIME فایل‌ها
- `scaffolds/file-storage.php` — پیاده‌سازی کامل
- سند C-22 (آپلود امن)، سند S-30، ADR-0008 (Security Baseline)
