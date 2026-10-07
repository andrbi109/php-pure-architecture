# P-25 — Static File Serving

## 1. هدف (Purpose)
واگذاری سروِ فایل‌های استاتیک به Web Server/CDN؛ در PHP فقط «تصمیم و مجوز» و
X-Sendfile/X-Accel-Redirect برای فایل‌های خصوصی. هدف: PHP از جریان بایت‌ها خارج شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`؛ Nginx در پروژه‌ی واقعی (`php -S` فقط dev است).
- سندهای مرتبط: C-21 (File Storage)، P-23 (assetهای precompressed)، C-26 (Path Traversal).

## 3. مفهوم (Concept)
فایل عمومی (css/js/img) باید مستقیماً توسط Nginx سرو شود؛ فایل خصوصی (فاکتور، بکاپ)
از ریشه‌ی وب خارج است: PHP دسترسی را بررسی می‌کند و به‌جای خواندن فایل، هدر
**X-Accel-Redirect** (Nginx) یا **X-Sendfile** (Apache) می‌فرستد تا وب‌سرور استریم کند
و worker سریع آزاد شود؛ assetهای عمومی با هدر cache طولانی به CDN سپرده می‌شوند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| روش | throughput نسبی | کنترل دسترسی | وابستگی |
|---|---|---|---|
| استریم در PHP (حلقه‌ی fread) | ۱× (خط پایه) | کامل در PHP | هیچ |
| X-Accel-Redirect (Nginx) | ~۳×–۸× | کامل (PHP تصمیم می‌گیرد) | Nginx |
| سرو مستقیم Nginx (عمومی) | ~۵×–۱۵× | بدون PHP | مسیر public |
| CDN | بسیار بالا (لبه) | عمومی یا URL امضاشده | DNS/cache |

جایگزین مقایسه‌شده: Signed URL — دسترسی را از PHP کاملاً جدا می‌کند و برای CDN مناسب است ولی منطق امضا جداگانه می‌خواهد.

## 5. طراحی (Design)
- `StaticFileController::serve()`: اعتبارسنجی مسیر با `realpath` داخل ریشه‌ی مجاز، سپس
  هدر X-Accel-Redirect؛ در نبود وب‌سرور پشتیبان، fallback استریم امن.
- مسیر خام کاربر هرگز مستقیم استفاده نمی‌شود؛ هدرهای امنیتی: mime + `nosniff`.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-25 — کنترلر فایل خصوصی با X-Accel-Redirect و fallback استریم امن */
final class StaticFileController
{
    public function __construct(
        private readonly string $internalRoot, // خارج از ریشه‌ی وب
        private readonly string $accelPrefix = '/protected-files', // location داخلی Nginx
    ) {}

    /** مسیر امن: جلوگیری صریح از path traversal */
    private function resolve(string $rel): ?string
    {
        $rel = str_replace(["\0", '\\'], ['', '/'], $rel);
        $base = realpath($this->internalRoot);
        $full = realpath($this->internalRoot . '/' . ltrim($rel, '/'));
        if ($base === false || $full === false || !str_starts_with($full, $base . DIRECTORY_SEPARATOR)) {
            return null; // ناموجود یا خروج از ریشه
        }
        return (is_file($full) && is_readable($full)) ? $full : null;
    }

    private function mime(string $path): string
    { return function_exists('mime_content_type') ? (mime_content_type($path) ?: 'application/octet-stream') : 'application/octet-stream'; }

    /** خروجی: [status, headers] — در پروژه به Pure\Http\Response تبدیل می‌شود */
    public function serve(string $rel, bool $authorized, bool $accelAvailable = true): array
    {
        if (!$authorized) { return [403, ['Content-Type' => 'text/plain; charset=utf-8']]; }
        $path = $this->resolve($rel);
        if ($path === null) { return [404, ['Content-Type' => 'text/plain; charset=utf-8']]; }

        if ($accelAvailable) {
            // Nginx فایل را استریم می‌کند؛ PHP فقط مجوز و مسیر داخلی را تصمیم می‌گیرد
            return [200, ['X-Accel-Redirect' => $this->accelPrefix . substr($path, strlen($this->internalRoot)),
                'Content-Type' => $this->mime($path), 'X-Content-Type-Options' => 'nosniff']];
        }
        // fallback: استریم امن در PHP (dev یا وب‌سرور بدون X-Accel)
        return [200, ['Content-Type' => $this->mime($path), 'Content-Length' => (string) filesize($path),
            'X-Content-Type-Options' => 'nosniff', '__stream_path' => $path]]; // سیگنال برای لایه‌ی Response
    }
}

// --- تست امنیت + benchmark نسبی ---
$root = sys_get_temp_dir() . '/p25-protected'; @mkdir($root, 0770, true);
file_put_contents($root . '/report.pdf', str_repeat('%PDF-', 100_000));
file_put_contents(dirname($root) . '/p25-secret.txt', 'top-secret'); // خارج از ریشه
$ctl = new StaticFileController($root);
var_dump($ctl->serve('../p25-secret.txt', true, false)[0]);               // 404 => رد شد
var_dump($ctl->serve('report.pdf', true, true)[1]['X-Accel-Redirect'] ?? null);

/** اندازه‌گیری با warmup — خروجی فقط نسبی */
function measure(callable $fn, int $warmup = 3, int $rounds = 10): float
{
    for ($w = 0; $w < $warmup; $w++) { $fn(); }
    $best = INF;
    for ($r = 0; $r < $rounds; $r++) { $t0 = hrtime(true); $fn(); $best = min($best, (hrtime(true) - $t0) / 1e6); }
    return $best;
}

$path = $root . '/report.pdf';
$phpStream = function () use ($path): void {
    $fh = fopen($path, 'rb'); ob_start();
    while (!feof($fh)) { echo fread($fh, 65536); } // chunk 64KB
    ob_end_clean(); fclose($fh);
};
$accel = function (): void { $h = 'X-Accel-Redirect: /protected-files/report.pdf'; }; // فقط هدر — PHP آزاد می‌شود
printf("php stream : 1.00x\n");
printf("x-accel    : %.3fx (هزینه‌ی سمت PHP)\n", measure($accel) / measure($phpStream));
```

## 7. مثال استفاده (Usage)
اجرا: `bin/php` روی کد بخش ۶.
خروجی انتظاری:
```
int(404)
string(27) "/protected-files/report.pdf"
php stream : 1.00x
x-accel    : 0.001x (هزینه‌ی سمت PHP)
```
پیکربندی Nginx لازم:
```nginx
location /protected-files/ {
    internal;                       # فقط از طریق X-Accel-Redirect
    alias /var/app/storage/files/;  # ریشه‌ی خصوصی
}
location /assets/ {
    expires 30d;
    add_header Cache-Control "public, immutable";
    access_log off; # I/O کمتر برای استاتیک
}
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- X-Accel-Redirect فقط با Nginx است؛ در Apache از `mod_xsendfile` با هدر X-Sendfile استفاده کنید.
- `php -S` هدر X-Accel را پیاده‌سازی نمی‌کند — در dev مسیر fallback استریم فعال می‌شود.
- Content-Range (ادامه‌ی دانلود) در استریم ساده پشتیبانی نمی‌شود؛ برای دانلودهای بزرگ لازم است.
- مقدار `Content-Disposition` باید ASCII-safe/RFC 5987 باشد تا هدر نشکند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (realpath + چک prefix؛ location داخلی Nginx؛ nosniff)
- [ ] fallback استریم برای محیط بدون X-Accel وجود دارد

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.realpath.php
- https://www.php.net/manual/en/function.mime-content-type.php
- https://www.php.net/manual/en/function.fread.php
