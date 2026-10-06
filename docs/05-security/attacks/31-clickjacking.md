# S-31 — Clickjacking

> پوشه‌ی حملات امنیتی · سطح خطر: متوسط (Medium) · OWASP A05:2021 — Security Misconfiguration

## 1. هدف (Purpose)
نشان‌گذاری همه‌ی پاسخ‌های HTML با هدرهای ضدقاب‌گذاری تا صفحه‌ی برنامه داخل iframe سایت دیگر رندر نشود و حملات «کلیک‌جکینگ» (فریب کاربر برای کلیک روی دکمه‌های نامرئی) خنثی شود.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولدها: `scaffolds/request.php` و `scaffolds/response.php` (`Pure\Http\Request/Response`)، `scaffolds/pipeline.php` (`Pure\Http\MiddlewarePipeline`).
- آشنایی با معماری Middleware (سند C-05).
- کوکی‌های حساس با `SameSite=Strict` (`Response::withCookie` پیش‌فرض امن دارد — سند S-40).

## 3. مفهوم (Concept)
در حمله‌ی clickjacking مهاجم صفحه‌ی برنامه را در یک iframe شفاف روی صفحه‌ی قلابی قرار می‌دهد؛ کلیک کاربر روی «دکمه‌ی نمایشی» عملاً روی دکمه‌ی خطرناک برنامه (حذف حساب، انتقال پول) می‌افتد. دو مکانیزم دفاعی مکمل‌اند:
- `X-Frame-Options` — هدر قدیمی‌تر: `DENY` یا `SAMEORIGIN` (مقدار `ALLOW-FROM` منسوخ شده است).
- `Content-Security-Policy: frame-ancestors 'none'` — استاندارد CSP Level 2 و برنده‌ی تضاد در مرورگرهای مدرن؛ وقتی حاضر است، XFO نادیده گرفته می‌شود.
دو هدر با هم ست می‌شوند تا مرورگرهای قدیمی هم پوشش بگیرند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | پوشش مرورگر | انعطاف | وضعیت |
|---|---|---|---|
| XFO: DENY + CSP: frame-ancestors 'none' | مدرن + قدیمی | هیچ embedding مجاز نیست | ✅ خط پایه (سایت‌های بدون iframe) |
| XFO: SAMEORIGIN + CSP: frame-ancestors 'self' | مدرن + قدیمی | embedding از خود دامنه مجاز | ✅ برای صفحاتی که درون برنامه قاب می‌شوند |
| CSP frame-ancestors با لیست دامنه | فقط مدرن | embedding از شریکان | ⚠️ با ADR و بازبینی امنیتی |
| دفاع JS (frame-busting) | ضعیف، قابل دورزدن با sandbox | — | ❌ دفاع اصلی نیست |
| بدون هدر | — | — | ❌ |

مقایسه با جایگزین: راه‌حل جاوااسکریپتی (`top !== self`) با `sandbox` حذف می‌شود و روی HTML های عمومی هم تضمین نیست؛ هدرهای HTTP در سطح پاسخ، پیش از اجرای هر JS اعمال می‌شوند.

## 5. طراحی (Design)
- دفاع در Middleware مرکزی اعمال می‌شود، نه در هر کنترلر؛ صفحات استثنا (اگر وجود داشت) با لیست سفید صریح و مقدار SAMEORIGIN.
- پاسخ‌های JSON/API نیز هدر را می‌گیرند: بی‌ضرر است و سطح پوشش را حداکثر می‌کند.
- جدول مقادیر:

| مقدار | اثر | کاربرد |
|---|---|---|
| `X-Frame-Options: DENY` | رندر در هر iframe ممنوع | خط پایه |
| `X-Frame-Options: SAMEORIGIN` | فقط دامنه‌ی خود | صفحات embed داخلی |
| `CSP: frame-ancestors 'none'` | هیچ دامنه‌ای قاب نمی‌کند | خط پایه (مدرن) |
| `CSP: frame-ancestors 'self'` | فقط دامنه‌ی خود | همراه SAMEORIGIN |

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — پاسخ بدون هدرهای ضدقاب
return Response::html($view->render('payment-confirm'));
// دلیل خطر: این صفحه در iframe دامنه‌ی مهاجم رندر می‌شود؛ کلیک/درگ کاربر
// روی عناصر نامرئی منتقل می‌شود (clickjacking و likejacking).
```

```php
// ✅ امن — Middleware کامل
use Pure\Http\Request;
use Pure\Http\Response;

final class ClickjackingMiddleware
{
    public function handle(Request $req, callable $next): Response
    {
        /** @var Response $res */
        $res = $next($req);
        return $res
            ->withHeader('X-Frame-Options', 'DENY')                          // مرورگرهای قدیمی
            ->withHeader('Content-Security-Policy', "frame-ancestors 'none'"); // مرورگرهای مدرن
    }
}
// دلیل امن بودن: هر پاسخ صرف‌نظر از مسیر، دو هدر ضدقاب می‌گیرد؛ مقدارها ثابت
// و از ورودی کاربر نیستند (سند S-28)؛ CSP از روی XFO هم برنده می‌شود.
```

## 7. مثال استفاده (Usage)
از ریشه‌ی پروژه با `bin/php`:
```bash
$ bin/php -r 'require "scaffolds/response.php";
require "scaffolds/request.php";
$mw = new ClickjackingMiddleware();
$res = $mw->handle(Pure\Http\Request::create("GET", "/payment"),
    fn($r) => Pure\Http\Response::html("<h1>ok</h1>"));
print_r($res->headers());'
Array
(
    [Content-Type] => text/html; charset=UTF-8
    [X-Frame-Options] => DENY
    [Content-Security-Policy] => frame-ancestors 'none'
)
```
خروجی انتظاری: هر دو هدر ضدقاب روی پاسخ ثبت می‌شوند؛ مرورگر رندر داخل iframe دامنه‌ی دیگر را مسدود می‌کند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `frame-ancestors` فقط روی پاسخ‌های document اثر دارد؛ در PDF/SVG مستقیم اثر ندارد — سرو این فایل‌ها را با `attachment` انجام دهید.
- اگر صفحه‌ای باید توسط شریک بیرونی embed شود، تصمیم در سطح ADR + لیست دامنه‌ی دقیق (بدون wildcard) گرفته می‌شود.
- هدرها به‌تنهایی از Drag&Drop jacking و حمله‌های UI-Redress بیرون از iframe کامل جلوگیری نمی‌کنند؛ `SameSite=Strict` و تأیید دوباره‌ی اکشن حساس مکمل است.
- مقدار ALLOW-FROM را هرگز استفاده نکنید (منسوخ و ناسازگار).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] همه‌ی مسیرهای HTML از Middleware ضدقاب عبور می‌کنند و استثناها مستندند

## 10. منابع و ارجاعات (References)
- MDN (مرجع فنی هدرها): https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-Frame-Options
- OWASP Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Clickjacking_Defense_Cheat_Sheet.html
- php.net (برای ست‌کردن هدرها در لایه Response): https://www.php.net/manual/en/function.header.php
