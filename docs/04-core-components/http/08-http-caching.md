# C-08 — HTTP Caching

## 1. هدف (Purpose)
استفاده از مکانیزم استاندارد HTTP Caching در سمت سرور: تولید ETag و Last-Modified، پاسخ به Conditional Requests با 304 بدون بدنه، و تنظیم درست سیاست Cache-Control — تا پهنای‌باند و CPU بدون هیچ وابستگی خارجی صرفه‌جویی شود.

## 2. پیش‌نیازها (Prerequisites)
- سند C-03 — افزودن هدرها با `withHeader`؛ سند C-05 — ETagMiddleware در زنجیره.
- scaffold: `scaffolds/response.php`، `scaffolds/pipeline.php`، `scaffolds/cache.php` (نگهداری مقدار محاسبه‌شده).

## 3. مفهوم (Concept)
کش HTTP قراردادی بین سرور و کش‌های میانی/کلاینت است: سرور در پاسخ `ETag` (شناسه‌ی نسخه‌ی بدنه، مثل هش محتوا) یا `Last-Modified` می‌فرستد؛ کلاینت در درخواست بعد `If-None-Match` یا `If-Modified-Since` می‌فرستد؛ اگر برابر بود، سرور فقط `304 Not Modified` بدون بدنه برمی‌گرداند. مقایسه‌ی مقدار کلاینت با سرور باید با `hash_equals()` انجام شود تا حمله‌ی زمان‌مبنا بی‌اثر باشد. middleware هوشمند این کار را بعد از تولید بدنه انجام می‌دهد؛ یعنی هسته‌ی برنامه از کش بی‌خبر است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی اعتبارسنجی | هزینه‌ی CPU | دقت | جمع‌بندی |
|---|---|---|---|
| ETag هش محتوا (sha256) | متوسط — هر بار هش | قطعی، ساده | انتخاب پیش‌فرض |
| ETag نسخه‌ی منطقی (rev) | کم | نیازمند نگهداری نسخه در DB | برای داده‌ی پرتغییر |
| Last-Modified از فایل/سطر | کمترین | یک‌ثانیه، حساس به clock | مکمل |

جدول مهم‌ترین Cache-Control directives:

| directive | معنا | کاربرد |
|---|---|---|
| `max-age=60` | عمر مجاز پاسخ (ثانیه) | APIهای با تحمل تاخیر |
| `no-cache` | کش ولی همیشه revalidate | پاسخ‌های ETag-دار |
| `no-store` | هیچ ذخیره‌سازی مجاز نیست | صفحات شامل داده‌ی حساس |
| `private` / `public` | فقط کش کلاینت / کش میانی هم مجاز | per-user / assets عمومی |
| `must-revalidate` | پس از انقضا الزاماً revalidate | داده‌ی حساس به‌روز |

مقایسه با جایگزین: کش سمت اپ (`scaffolds/cache.php`) CPU را می‌کاهد اما پهنای‌باند را نه؛ HTTP caching در صورت 304 هردو را کاهش می‌دهد — ترکیب هر دو بهترین نتیجه را می‌دهد.

## 5. طراحی (Design)

```text
Request ──If-None-Match/If-Modified-Since──> ETagMiddleware
   │ هسته اجرا می‌شود → Response (200، بدنه کامل)
   │ ETag = 'W/"' + substr(hash('sha256', body), 0, 32) + '"'
   ├─ If-None-Match == ETag (hash_equals، پشتیبانی از prefix W/) → 304، بدنه حذف
   └─ در غیر این‌صورت → 200 با بدنه کامل + هدرهای ETag و Cache-Control
FileCacheHelper: برای endpoints فایل‌محور با Last-Modified/If-Modified-Since
```

تصمیمات: ETag از بدنه‌ی نهایی محاسبه می‌شود (etag-on-response) تا هر handler بدون آگاهی از کش پوشش داده شود؛ 304 بدون `Content-Length` و با بدنه‌ی خالی است؛ برای صفحات حاوی داده‌ی شخصی `Cache-Control: private, no-cache` تنظیم می‌شود نه `public`.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Http;
/** Middleware کش HTTP: ETag/If-None-Match + Cache-Control (سند C-08) */
final class ETagMiddleware
{
    public function __construct(
        private readonly string $cacheControl = 'private, no-cache', // پیش‌فرض محافظه‌کارانه
    ) {}
    public function handle(Request $req, callable $next): Response
    {
        $res = $next($req); // اول هسته را اجرا کن؛ کش تصمیم بعدی است
        if (($req->method !== 'GET' && $req->method !== 'HEAD') || $res->status() !== 200 || $res->body() === '') {
            return $res;
        }
        // ETag از بدنه‌ی نهایی: weak prefix + بخش اول هش
        $etag = 'W/"' . substr(hash('sha256', $res->body()), 0, 32) . '"';
        $clientTag = trim($req->header('If-None-Match'));
        $clientTag = str_starts_with($clientTag, 'W/') ? substr($clientTag, 2) : $clientTag;
        // مقایسه‌ی زمان‌ثابت با مقدار کلاینت — hash_equals اجباری
        if ($clientTag !== '' && hash_equals($etag, $clientTag)) {
            return (new Response(304))->withHeader('ETag', $etag)
                ->withHeader('Cache-Control', $this->cacheControl);
        }
        return $res->withHeader('ETag', $etag)->withHeader('Cache-Control', $this->cacheControl);
    }
}
/** helper برای endpoints مبتنی بر فایل: Last-Modified/If-Modified-Since */
final class FileCacheHelper
{
    /** @return Response|null 304 در صورت عدم تغییر */
    public static function maybe304(Request $req, string $filePath): ?Response
    {
        if (!is_file($filePath)) { return null; }
        $mtime = filemtime($filePath) ?: 0;
        $lm = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';
        $since = trim($req->header('If-Modified-Since'));
        // مقایسه‌ی زمان با محافظت زمان‌ثابت روی رشته‌ی نرمال‌شده
        if ($since !== '' && hash_equals($lm, $since)) {
            return (new Response(304))->withHeader('Last-Modified', $lm);
        }
        return null; // caller ادامه می‌دهد و Last-Modified را می‌فرستد
    }
}
```

نمونه‌ی endpoint استفاده‌کننده از helper:

```php
<?php
declare(strict_types=1);
$report = function (Pure\Http\Request $req): Pure\Http\Response {
    $path = __DIR__ . '/storage/report.json';
    if ($r304 = Pure\Http\FileCacheHelper::maybe304($req, $path)) { return $r304; }
    $mtime = filemtime($path) ?: 0;
    return Pure\Http\Response::json(['cached_at' => $mtime, 'data' => json_decode((string) file_get_contents($path), true)])
        ->withHeader('Last-Modified', gmdate('D, d M Y H:i:s', $mtime) . ' GMT')
        ->withHeader('Cache-Control', 'private, no-cache');
};
```

## 7. مثال استفاده (Usage)

```bash
bin/php -S 127.0.0.1:8000 -t public
# نخست: پاسخ کامل 200 با ETag
curl -si http://127.0.0.1:8000/report | head -n 8
# دوم: همان ETag در If-None-Match → انتظار 304 بدون بدنه
ETAG=$(curl -si http://127.0.0.1:8000/report | awk -F'"' '/^ETag/{print $2}')
curl -si -H "If-None-Match: W/\"$ETAG\"" http://127.0.0.1:8000/report | head -n 3
```

خروجی انتظاری:
```text
HTTP/1.1 200 OK
ETag: W/"3f7a...d1"
Cache-Control: private, no-cache
HTTP/1.1 304 Not Modified
ETag: W/"3f7a...d1"
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- در 304 بدنه‌ی محاسبه‌شده دور ریخته می‌شود اما هزینه‌ی تولید قبلاً پرداخته شده؛ برای حذف هزینه‌ی تولید، کش اپ (`scaffolds/cache.php`) را پیش از handler به‌کار ببرید.
- بین Requestها حافظه‌ی مشترک وجود ندارد؛ ETag هر بار از بدنه محاسبه می‌شود (در nginx+FPM هم همین قرارداد برقرار است).
- 304 فقط برای GET/HEAD معنا دارد؛ POST/PUT را کش نکنید و برای پاسخ‌های حاوی token/PII حتماً `no-store` تنظیم کنید.
- `php -S` تک‌نخی است؛ صرفه‌جویی کش روی هم‌زمانی واقعی فقط با nginx+FPM + کش میانی کامل می‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] مقایسه‌ی ETag/If-Modified-Since با hash_equals انجام می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-equals.php
- https://www.php.net/manual/en/function.hash.php
- https://www.php.net/manual/en/function.gmdate.php
