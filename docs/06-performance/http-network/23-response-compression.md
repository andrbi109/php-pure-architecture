# P-23 — Response Compression

## 1. هدف (Purpose)
کاهش حجم پاسخ HTTP با فشرده‌سازی: gzip در PHP (`ob_gzhandler`/`gzencode`) در برابر
gzip/Brotli در Nginx؛ انتخاب لایه‌ی درست، سطح فشرده‌سازی (level) و هدرهای لازم (Vary).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php` (توابع zlib داخلی‌اند و نیاز به افزونه ندارند).
- در پروژه‌ی واقعی: Nginx با ماژول gzip (Brotli معمولاً ماژول جدا `ngx_brotli`).
- سندهای مرتبط: C-03 (Response) و P-20 (HTTP caching — هدر Vary).

## 3. مفهوم (Concept)
متن‌های تکراری (HTML/CSS/JSON) معمولاً ۶۰–۸۰٪ فشرده می‌شوند. دو لایه‌ی ممکن:
- **PHP (`ob_gzhandler`/`gzencode`)**: همه‌جا موجود؛ اما CPU را در پروسه‌ی PHP می‌سوزاند،
  کش شدن پاسخ در proxy را پیچیده می‌کند و با استریم/SSE ناسازگار است.
- **Nginx (gzip/brotli)**: فشرده‌سازی خارج از PHP، پاسخ‌های کش‌شده هم فشرده می‌شوند و
  با CDN سازگارتر است. **قاعده: PHP فقط وقتی فشرده کند که Nginx در دسترس نباشد.**
Brotli نسبت فشرده‌سازی بهتری (~۱۵–۲۰٪ کمتر از gzip) دارد ولی مرورگرها فقط روی HTTPS می‌پذیرند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | حجم نسبی | CPU PHP (نسبی) | سازگاری با کش | توصیه |
|---|---|---|---|---|
| بدون فشرده‌سازی | ۱× | ۱× | کامل | متن‌های خیلی کوچک |
| gzip در PHP (ob_gzhandler, level 6) | ~۰٫۲۵× | سنگین (در پروسه) | فقط با Vary | محیط بدون Nginx |
| gzip در Nginx (level 6) | ~۰٫۲۵× | ۱× (PHP آزاد) | کامل | توصیه‌شده |
| Brotli در Nginx (level 5) | ~۰٫۲۰× | ۱× (PHP آزاد) | کامل (HTTPS) | بهترین حجم |

جایگزین مقایسه‌شده: فشرده‌سازی از پیش‌انجام‌شده (precompressed `.gz`/`.br` برای assetها) —
کمترین CPU در زمان درخواست؛ برای static به سند P-25 رجوع کنید.

## 5. طراحی (Design)
- `GzipMiddleware`: مذاکره با `Accept-Encoding`؛ فشرده‌سازی فقط برای `text/*`، JSON و حجم > ۱KB.
- `gzencode($body, $level, FORCE_GZIP)` + هدرهای `Content-Encoding: gzip` و `Vary: Accept-Encoding`.
- benchmark نسبی: حجم و زمان CPU در سطح‌های ۱/۶/۹ با `hrtime(true)` و warmup.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-23 — فشرده‌سازی پاسخ در PHP (مسیر جایگزین) + benchmark نسبی سطوح gzip */
final class GzipMiddleware
{
    public function __construct(
        private readonly int $level = 6,
        private readonly int $minBytes = 1024,
    ) {}

    /** خروجی: [headers, body] — در پروژه روی Pure\Http\Response اعمال می‌شود */
    public function __invoke(array $reqHeaders, string $body, string $contentType): array
    {
        $accept = strtolower($reqHeaders['accept-encoding'] ?? '');
        $compressible = str_starts_with($contentType, 'text/') || str_contains($contentType, 'json');
        if (!$compressible || strlen($body) < $this->minBytes || !str_contains($accept, 'gzip')) {
            return [['Content-Type' => $contentType], $body]; // بدون فشرده‌سازی
        }
        $gz = gzencode($body, $this->level, FORCE_GZIP);
        if ($gz === false) { return [['Content-Type' => $contentType], $body]; }
        return [
            [
                'Content-Type' => $contentType,
                'Content-Encoding' => 'gzip',
                'Vary' => 'Accept-Encoding', // شرط درست بودن کش پروکسی (سند P-20)
            ],
            $gz,
        ];
    }
}

// --- benchmark نسبی: حجم و CPU در سطح‌های مختلف ---
$html = implode('', array_map(
    fn (int $i): string => "<tr><td>Item {$i}</td><td>توضیح نمونه {$i}</td></tr>",
    range(1, 2000)
));

/** اندازه‌گیری با warmup اجباری — خروجی فقط برای نسبت‌ها */
function bench(callable $fn, int $warmup = 3, int $rounds = 5): array
{
    for ($w = 0; $w < $warmup; $w++) { $fn(); }
    $best = INF;
    for ($r = 0; $r < $rounds; $r++) {
        $t0 = hrtime(true);
        $out = $fn();
        $best = min($best, (hrtime(true) - $t0) / 1e6);
    }
    return [$best, strlen((string) $out)];
}

$sizeRaw = strlen($html);
printf("raw         : size 1.00x\n");
$cpuL1 = null;
foreach ([1, 6, 9] as $lvl) {
    [$ms, $b] = bench(fn () => gzencode($html, $lvl, FORCE_GZIP));
    $cpuL1 ??= $ms; // CPU نسبت به سریع‌ترین سطح (level 1) گزارش می‌شود
    printf("gzip level %d: size %.2fx | cpu %.2fx (نسبت به level 1)\n", $lvl, $b / $sizeRaw, $ms / $cpuL1);
}

// استفاده از middleware
$mw = new GzipMiddleware(6);
[$headers, $body] = $mw(['accept-encoding' => 'gzip'], $html, 'text/html; charset=utf-8');
printf("middleware  : %s (%d bytes)\n", $headers['Content-Encoding'] ?? 'identity', strlen($body));
```

## 7. مثال استفاده (Usage)
اجرا: `bin/php` روی کد بخش ۶.
خروجی انتظاری (نسبی — جابجایی بین ماشین‌ها طبیعی است):
```
raw         : size 1.00x
gzip level 1: size 0.28x | cpu 1.00x (نسبت به level 1)
gzip level 6: size 0.22x | cpu 2.90x (نسبت به level 1)
gzip level 9: size 0.21x | cpu 7.50x (نسبت به level 1)
middleware  : gzip (25110 bytes)
```
پیکربندی Nginx معادل (لایه‌ی توصیه‌شده):
```nginx
gzip on;
gzip_comp_level 6;
gzip_types text/html text/css application/json application/javascript;
gzip_min_length 1024;
gzip_vary on;               # معادل Vary: Accept-Encoding
# Brotli با ماژول ngx_brotli:
# brotli on; brotli_comp_level 5; brotli_types text/html application/json;
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پاسخ فشرده‌شده در PHP فقط با `Vary: Accept-Encoding` با کش پروکسی سازگار است؛ وگرنه
  پاسخ gzip ممکن است به کلاینت بدون پشتیبانی برسد.
- پس از فشرده‌سازی، `Content-Length` باید به اندازه‌ی بدنه‌ی فشرده بازمحاسبه شود.
- `ob_gzhandler` با استریم/SSE (سند P-24) تعارض دارد؛ در مسیرهای استریمی خاموشش کنید.
- فشرده‌سازی زنده‌ی PHP، پروسه‌ی worker را مشغول می‌کند؛ در بار بالا اولویت با Nginx است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (فقط محتوای متن‌محور؛ بدون فشرده‌سازی پاسخ‌های حساس کهنه‌شونده)
- [ ] هدر Vary: Accept-Encoding در مسیر فشرده ست می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.gzencode.php
- https://www.php.net/manual/en/function.ob-gzhandler.php
- https://www.php.net/manual/en/function.hrtime.php
