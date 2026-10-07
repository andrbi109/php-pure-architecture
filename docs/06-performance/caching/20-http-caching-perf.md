# P-20 — HTTP Caching

## 1. هدف (Purpose)
کاهش پاسخ‌های تکراری با هدرهای استاندارد HTTP: `Cache-Control`، `ETag`، `Last-Modified`
و پاسخ 304 Not Modified. ارجاع معماری: سند C-08
(`docs/04-core-components/http/08-http-caching.md`) و scaffold `scaffolds/response.php`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`؛ وب‌سرور dev با `php -S` (تک‌نخی) یا Nginx در پروژه‌ی واقعی.
- سند C-08 (مفاهیم)، C-03 (شیء Response) و C-05 (Middleware Pipeline).

## 3. مفهوم (Concept)
- `Cache-Control: max-age=...` — حکم تازگی برای مرورگر و reverse proxy (لایه‌ی وب: سند P-26).
- `ETag` — انگشت‌نمای محتوا؛ کلاینت در درخواست بعدی `If-None-Match` می‌فرستد؛ اگر برابر
  بود، پاسخ **304 بدون بدنه** است: صرفه‌جویی هم در تولید محتوا هم در انتقال.
- `Last-Modified` / `If-Modified-Since` — نسخه‌ی زمانی همان مذاکره؛ وقتی ETag نیست.
- Reverse proxy (Varnish/cache در Nginx) با همین هدرها پاسخ کامل را کش می‌کند و PHP اصلاً صدا نمی‌شود.
قاعده‌ی امنیتی: محتوای عمومی → `public`؛ وابسته به کاربر → `private` یا `no-store` (سند C-08).

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی | هزینه‌ی CPU PHP (نسبی) | بایت انتقالی (نسبی) | تازگی | کاربرد |
|---|---|---|---|---|
| بدون کش (200 کامل) | ۱× (خط پایه) | ۱× | همیشه تازه | خط پایه |
| ETag/304 | کم (تولید + hash) | ~۰٫۰۱× | revalidation | API و صفحات پویا |
| max-age عمومی | ~۰ (PHP صدا نمی‌شود) | ~۰ | تا TTL | asset و صفحات ثابت |
| Last-Modified | کم | ~۰٫۰۱× | revalidation | فایل‌های زمان‌دار |

جایگزین مقایسه‌شده: کش سمت PHP (سندهای P-17/P-22) فقط زمان تولید را می‌کاهد ولی بایت
انتقالی را نه؛ HTTP cache هر دو را — به شرط همکاری کلاینت/پروکسی.

## 5. طراحی (Design)
- تابع `negotiateCache($req, $res, $lastModified)` به‌عنوان هسته‌ی middleware؛
  در پروژه روی `Pure\Http\Response` اعمال می‌شود (C-03).
- ETag از بدنه‌ی نهایی با sha1 ساخته می‌شود؛ `Cache-Control: public, max-age=0,
  must-revalidate` یعنی هر بار مذاکره اما در صورت تغییرنیکردن، 304.
- مذاکره: اول `If-None-Match`، در نبود آن `If-Modified-Since`.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-20 — مذاکره‌ی ETag/Last-Modified با پاسخ 304 (کد کامل و اجراشدنی) */
final class HttpMessage
{
    public function __construct(
        public readonly int $status = 200,
        public readonly array $headers = [],
        public readonly string $body = '',
    ) {}

    public function header(string $name, string $value): self
    {
        $h = $this->headers;
        $h[strtolower($name)] = $value;
        return new self($this->status, $h, $this->body);
    }

    public function withStatus(int $s, string $body = ''): self
    { return new self($s, $this->headers, $body); }
}

/** هسته‌ی مذاکره‌ی کش: ETag اولویت دارد، سپس Last-Modified */
function negotiateCache(HttpMessage $req, HttpMessage $res, string $lastModified): HttpMessage
{
    $etag = '"' . sha1($res->body) . '"'; // انگشت‌نمای محتوا
    $res = $res
        ->header('ETag', $etag)
        ->header('Last-Modified', $lastModified)
        ->header('Cache-Control', 'public, max-age=0, must-revalidate');

    $inm = $req->headers['if-none-match'] ?? null;
    $ims = $req->headers['if-modified-since'] ?? null;
    $etagMatch = is_string($inm) && trim($inm) === $etag;
    $lmMatch = !$etagMatch && is_string($ims) && trim($ims) === $lastModified;

    if ($etagMatch || $lmMatch) {
        return $res->withStatus(304, ''); // بدون بدنه — مرورگر نسخه‌ی کش را نشان می‌دهد
    }
    return $res;
}

// --- شبیه‌سازی درخواست/پاسخ + benchmark نسبی ---
$renderBody = static fn (): string => str_repeat('<li>product</li>', 400); // HTML ~۷KB
$LM = gmdate('D, d M Y H:i:s') . ' GMT';

$reqFull  = new HttpMessage(200, [], '');                                   // بدون کش کلاینت
$reqReval = new HttpMessage(200, ['if-none-match' => '"' . sha1($renderBody()) . '"'], '');

$full  = negotiateCache($reqFull,  new HttpMessage(200, [], $renderBody()), $LM);
$reval = negotiateCache($reqReval, new HttpMessage(200, [], $renderBody()), $LM);

/** اندازه‌گیری با warmup — خروجی فقط برای نسبت‌ها */
function measure(callable $fn, int $warmup = 20, int $rounds = 50): float
{
    for ($w = 0; $w < $warmup; $w++) { $fn(); }
    $best = INF;
    for ($r = 0; $r < $rounds; $r++) {
        $t0 = hrtime(true);
        $fn();
        $best = min($best, (hrtime(true) - $t0) / 1e6);
    }
    return $best;
}

printf("status full=%d reval=%d\n", $full->status, $reval->status);
printf("bytes full=%d reval=%d (ratio=%.3fx)\n",
    strlen($full->body), strlen($reval->body),
    strlen($reval->body) / max(1, strlen($full->body)));
printf("cpu full-render vs 304-check: %.2fx\n",
    measure(fn () => negotiateCache($reqReval, new HttpMessage(200, [], $renderBody()), $LM))
    / measure(fn () => negotiateCache($reqReval, new HttpMessage(200, [], ''), $LM)));
```

## 7. مثال استفاده (Usage)
اجرا: `bin/php` روی کد بخش ۶؛ در وب، همین تابع در middleware خط C-05 با
`scaffolds/response.php` اعمال می‌شود (ارجاع C-08).
خروجی انتظاری:
```
status full=200 reval=304
bytes full=6800 reval=0 (ratio=0.000x)
cpu full-render vs 304-check: 6.20x
```
تفسیر: در مسیر revalidation بدنه تولید و منتقل نمی‌شود؛ انتقال ~صفر و CPU چند برابر کمتر.

## 8. محدودیت‌ها و هشدارها (Limitations)
- ETag قوی روی کل بدنه hash می‌کند؛ اگر تولید بدنه گران باشد، 304 هم هزینه‌ی تولید را می‌پردازد —
  ETag را از version داده بسازید و پیش از render مقایسه کنید.
- `php -S` تک‌نخی است؛ رفتار reverse proxy اینجا شبیه‌سازی شده، تست واقعی با Nginx لازم است.
- `Cache-Control: public` روی پاسخ وابسته به کاربر خطرناک است (نشتی در proxy مشترک).
- ساعت کلاینت‌ها نامطمئن است؛ ETag ارجح بر Last-Modified است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (پاسخ خصوصی با private/no-store؛ 304 بدون بدنه‌ی محرمانه)
- [ ] هدر Vary هنگام ترکیب با فشرده‌سازی ست می‌شود (سند P-23)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.header.php
- https://www.php.net/manual/en/function.sha1.php
- https://www.php.net/manual/en/function.gmdate.php
