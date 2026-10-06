# C-56 — Debug Toolbar سبک

## 1. هدف (Purpose)
فراهم‌کردن نوار ابزار تشخیصی (Debug Toolbar) سبک و بدون وابستگی که در محیط Development به انتهای پاسخ‌های HTML تزریق می‌شود و در یک نگاه نشان می‌دهد: زمان اجرا، مصرف حافظه، تعداد و مدت Queryها و خلاصه Request/Response؛ با تضمین اینکه در Production به هیچ روشی قابل فعال‌سازی نیست (سیاست S-52).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و اجرای همه اسکریپت‌ها با `bin/php`
- scaffoldهای `request.php` (Pure\Http\Request)، `response.php` (Pure\Http\Response)، `logger.php` و `config.php`
- C-57 (Profiler سبک) برای منبع آمار زمان و Queryها
- سیاست تفکیک محیط‌ها در S-52

## 3. مفهوم (Concept)
Toolbar یک Middleware با گیت سه‌لایه است و هر سه شرط لازم‌اند:
1. **محیط**: مقدار environment باید دقیقاً `dev` باشد (مقایسه زمان‌ثابت با hash_equals).
2. **IP**: آدرس مشتری باید با لیست مجاز (دقیق یا prefix با `*`) بخواند؛ هدر `X-Forwarded-For` چون قابل جعل است نادیده گرفته می‌شود.
3. **نوع پاسخ**: تزریق فقط در `text/html`؛ برای JSON/API فقط یک هدر تشخیصی dev اضافه می‌شود.
خروجی Toolbar یک `<div>` کوچک فیکس‌شده در پایین صفحه است؛ همه مقادیر متغیر با `htmlspecialchars` escape می‌شوند تا XSS از مسیر URL یا Route نام ممکن نباشد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| تزریق HTML سبک در پاسخ | بدون وابستگی، قابل‌حذف با یک خط | فقط برای HTML؛ آمار ساده | ✅ انتخاب |
| صفحه Profiler جداگانه بیرونی | جزئیات کامل | وابستگی Composer + مسیر اضافه | ❌ مغایر معماری Pure |
| هدرهای X-Debug-* | کار برای JSON/API | احتمال نشت از طریق CORS | ⚠️ فقط در dev به‌عنوان مکمل |

مقایسه با جایگزین: Symfony Profiler و debugbarهای آماده قدرتمندند اما به بسته‌های بیرونی وابسته‌اند و ریسک ماندن در Production را بالا می‌برند؛ این نسخه عمداً «حداقلی» است.

## 5. طراحی (Design)
- `ToolbarMiddleware` با دو نقطه اتصال: قبل از Route (بازکردن Profiler) و بعد از Response (تزریق).
- `isEnabled(Request): bool` — گیت سه‌لایه؛ در fail کاملاً بی‌اثر و بدون ردپا (بدون لاگ، بدون هدر).
- `ToolbarView::render()` — تابع خالص: ورودی آرایه آمار، خروجی رشته HTML امن.
- مقایسه IP دقیق با `hash_equals`؛ prefix با `str_starts_with`؛ آمار از C-57 می‌آید.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

namespace Pure\Infra;

use Pure\Http\Request;
use Pure\Http\Response;

/** Toolbar تشخیصی سبک — فقط Development (S-52)؛ هرگز در Production. */
final class ToolbarMiddleware
{
    private const BODY_CLOSE = '</body>';

    /** @param list<string> $allowedIps آی‌پی‌های مجاز؛ پایان '*' یعنی prefix */
    public function __construct(
        private readonly string $environment,   // 'dev' | 'prod' | 'test'
        private readonly array $allowedIps = ['127.0.0.1', '::1', '192.168.*'],
    ) {}

    /** گیت سه‌لایه؛ نقض هر شرط یعنی Toolbar کاملاً خاموش. */
    public function isEnabled(Request $req): bool
    {
        // لایه ۱: محیط — قفل سخت؛ بدون استثنا و بدون fallback
        if (!hash_equals('dev', $this->environment)) {
            return false;
        }
        // لایه ۲: IP — بدون اعتماد به X-Forwarded-For (قابل جعل)
        $ip = $req->clientIp(); // از REMOTE_ADDR طبق scaffold request.php
        foreach ($this->allowedIps as $pattern) {
            if (str_ends_with($pattern, '*')) {
                if (str_starts_with($ip, substr($pattern, 0, -1))) { return true; }
            } elseif (hash_equals($pattern, $ip)) { return true; } // زمان‌ثابت
        }
        return false;
    }

    /** تزریق بلوک امن پیش از </body> در پاسخ‌های HTML. */
    public function decorate(Request $req, Response $res, array $stats): Response
    {
        if (!$this->isEnabled($req)) { return $res; } // Production: بدون تغییر و ردپا
        $ct = $res->getHeaderLine('Content-Type');
        if ($ct !== '' && !str_contains($ct, 'text/html')) {
            return $res->withHeader('X-Debug-Dev', 'toolbar-html-only'); // فقط dev
        }
        $block = ToolbarView::render($stats);
        $body = $res->body();
        $body = str_contains($body, self::BODY_CLOSE)
            ? str_replace(self::BODY_CLOSE, $block . self::BODY_CLOSE, $body)
            : $body . $block;
        return $res->withBody($body);
    }
}

/** نمای Toolbar — تابع خالص؛ تمام مقادیر escape می‌شوند. */
final class ToolbarView
{
    /** @param array{time_ms:float,memory_kb:int,queries:int,query_time_ms:float,route:string,status:int} $s */
    public static function render(array $s): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $cells = [
            'time ' . number_format($s['time_ms'], 2) . 'ms',
            'mem ' . number_format($s['memory_kb'] / 1024, 1) . 'MB',
            'queries ' . (int) $s['queries'] . ' (' . number_format($s['query_time_ms'], 1) . 'ms)',
            'route ' . $e($s['route']),
            'status ' . (int) $s['status'],
        ];
        $html = implode(' &middot; ', $cells);
        // استایل inline تا بدون asset اضافه کار کند
        return '<div dir="ltr" style="all:initial;position:fixed;bottom:0;left:0;right:0;z-index:99999;'
             . 'background:#101010;color:#00e676;font:12px/1.6 monospace;padding:4px 10px;'
             . 'border-top:1px solid #333;opacity:.94">DEBUG&nbsp;|&nbsp;' . $html . '</div>';
    }
}
```

## 7. مثال استفاده (Usage)
فایل `bin/demo-toolbar.php`:
```php
<?php
declare(strict_types=1);
use Pure\Http\{Request, Response};
use Pure\Infra\ToolbarMiddleware;

$req = Request::fromGlobals();
$env = getenv('APP_ENV') ?: 'dev';
$mw  = new ToolbarMiddleware($env);
$res = new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<html><body><p>سلام</p></body></html>');
$stats = ['time_ms' => 12.34, 'memory_kb' => 2048, 'queries' => 3,
          'query_time_ms' => 2.5, 'route' => '/home', 'status' => 200];
echo $mw->decorate($req, $res, $stats)->body();
```
اجرا: `APP_ENV=dev bin/php bin/demo-toolbar.php`
خروجی انتظاری (از 127.0.0.1):
```
<html><body><p>سلام</p><div dir="ltr" ...>DEBUG&nbsp;|&nbsp;time 12.34ms &middot; mem 2.0MB &middot; ...</div></body></html>
```
اجرا با `APP_ENV=prod` → همان HTML ساده، بدون div و بدون هدر اضافه.

## 8. محدودیت‌ها و هشدارها (Limitations)
- ⚠️ **هرگز در Production فعال نیست** — گیت محیط قفل سخت دارد؛ نشت آمار، نقشه حمله می‌دهد (ارجاع S-52).
- به پاسخ streaming/chunked تزریق نمی‌شود؛ پاسخ باید رشته کامل باشد.
- آمار فقط از Profiler سبک (C-57) می‌آید؛ دقت زیر میلی‌ثانیه تضمین نمی‌شود.
- لیست IP دستی نگه‌داری می‌شود؛ تغییر شبکه بدون به‌روزرسانی، Toolbar را خاموش می‌کند (سمت امن).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (escape کامل، hash_equals، بدون توابع ممنوعه)
- [ ] گیت سه‌لایه محیط / IP / Content-Type
- [ ] در Production صفرِ ردپا (بدون هدر، بدون لاگ، بدون HTML)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-equals.php — مقایسه زمان‌ثابت
- https://www.php.net/manual/en/function.htmlspecialchars.php — escape خروجی
- https://www.php.net/manual/en/function.str-contains.php — جست‌وجوی رشته
- ارجاع درونی: S-52 (تفکیک محیط)، C-57 (Profiler)، scaffolds/request.php و response.php
