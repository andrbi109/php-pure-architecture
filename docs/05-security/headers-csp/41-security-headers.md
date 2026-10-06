# S-41 — Security Headers

## 1. هدف (Purpose)
ارسال یکدست هدرهای امنیتی HTTP در همه‌ی پاسخ‌ها با یک Middleware مرکزی، تا خط‌مشی‌های مرورگر (CSP، HSTS، ضد Clickjacking و…) بدون اتکا به حافظه‌ی توسعه‌دهنده اعمال شوند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و کلاس‌های `Pure\Http\Request` / `Pure\Http\Response` (scaffolds/request.php، response.php).
- زنجیره‌ی Middleware در `scaffolds/pipeline.php`.
- HTTPS در Production برای اثر واقعی HSTS.

## 3. مفهوم (Concept)
هدرهای امنیتی خط‌مشی‌های مرورگر را اعلام می‌کنند: CSP منابع مجاز را می‌بندد، HSTS ارتقا به HTTPS را قفل می‌کند، X-Frame-Options جاسازی در iframe را می‌بندد، nosniff حدس زدن MIME را خاموش می‌کند، Referrer-Policy نشت URL را کم می‌کند و Permissions-Policy APIهای حساس مرورگر را می‌بندد. اعمال تکه‌تکه در کنترلرها «فراموش‌شدنی» است؛ لایه‌ی سراسری الزامی است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| هدرها فقط در وب‌سرور (Nginx/Apache) | سریع، بدون هزینه‌ی PHP | خارج از Code Review، ناهماهنگی محیط‌ها | 🔶 مکمل (S-46) |
| Middleware در اپ | با کد Version Control می‌شود، تست‌پذیر | هزینه‌ی اجرای PHP | ✅ انتخاب‌شده |
| هدرها در هر کنترلر | انعطاف کامل | فراموشی انسانی، تکرار | ❌ |

جایگزین: تعریف هدرها فقط در Nginx — پذیرفته نمی‌شود چون محیط توسعه (bin/php) هدرها را نمی‌بیند و تست‌پذیری از دست می‌رود؛ در S-46 به‌عنوان لایه‌ی دفاعی دوم تکرار می‌شوند.

## 5. طراحی (Design)
- Middleware سراسری در ابتدای Pipeline: همه‌ی پاسخ‌ها هدر می‌گیرند.
- HSTS فقط روی درخواست HTTPS صادر می‌شود.
- CSP به‌صورت خلاصه (`default-src 'self'`)؛ نسخه‌ی کامل با Nonce در S-42.
- در وب‌سرور معادلِ `always` استفاده شود تا پاسخ‌های خطا هم هدر بگیرند.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — پاسخ بدون هدرهای امنیتی:**
```php
echo $view->render($data); // فقط HTML؛ هدری اضافه نمی‌شود
```
دلیل ناامنی: صفحه در iframe قابل جاسازی است (Clickjacking)، MIME Sniffing فعال است و CSP پیش‌فرض مرورگر «باز کامل» است.

✅ **امن — Middleware کامل:**
```php
<?php
namespace Pure\Http;

final class SecurityHeadersMiddleware
{
    public function process(Request $req, Response $res): Response
    {
        $res->header('X-Content-Type-Options', 'nosniff');
        $res->header('X-Frame-Options', 'DENY');
        $res->header('Referrer-Policy', 'strict-origin-when-cross-origin');
        $res->header('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $res->header('Content-Security-Policy', "default-src 'self'"); // کامل در S-42
        if (($_SERVER['HTTPS'] ?? '') !== '') {
            $res->header('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        return $res;
    }
}

// ثبت در Pipeline (scaffolds/pipeline.php):
// $pipeline->pipe(new SecurityHeadersMiddleware());
```
دلیل امنیت: اعمال سراسری، پیش از خروجی، و مستقل از کنترلر؛ ترتیب ثابت و قابل تست.

### جدول هدرها با مثال

| هدر | مثال مقدار | اثر |
|---|---|---|
| Content-Security-Policy | `default-src 'self'` | بن‌بست بارگذاری منابع ناشناس (S-42) |
| Strict-Transport-Security | `max-age=31536000; includeSubDomains` | مرورگر یک سال فقط HTTPS |
| X-Frame-Options | `DENY` | بستن iframe و Clickjacking |
| X-Content-Type-Options | `nosniff` | خاموشی MIME Sniffing |
| Referrer-Policy | `strict-origin-when-cross-origin` | نشت URL کامل به سایت ثالث نمی‌رود |
| Permissions-Policy | `camera=(), microphone=(), geolocation=()` | خاموشی APIهای مرورگر |

## 7. مثال استفاده (Usage)
```bash
bin/php -r 'require "scaffolds/pipeline.php"; require "scaffolds/request.php"; require "scaffolds/response.php";
$res = \Pure\Http\Response::html("<h1>سلام</h1>");
(new \Pure\Http\SecurityHeadersMiddleware())->process(\Pure\Http\Request::fromGlobals(), $res); // در CLI سوپرگلوبال‌ها خالی‌اند؛ در وب از $_GET/$_POST پر می‌شود
echo $res->headers("X-Frame-Options");'
```
خروجی انتظاری: `DENY`؛ در اجرای کامل، هر ۶ هدر با `curl -I` قابل مشاهده است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- هدرها جای اعتبارسنجی ورودی و CSRF را نمی‌گیرند؛ دفاع در عمق هستند.
- HSTS با includeSubDomains دامنه‌های فرعی بی‌TLS را می‌شکند؛ قبل از انتشار ارزیابی کنید.
- برای CSP واقعی به S-42 نیاز دارید؛ `default-src 'self'` ممکن است اسکریپت inline موجود را بشکند.
- وب‌سرور نمی‌تواند جایگزین Middleware شود و برعکس؛ هر دو لایه لازم‌اند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (۶ هدر کلیدی در همه‌ی پاسخ‌ها)
- [ ] هدرها در پاسخ خطا (۴xx/۵xx) هم ارسال می‌شوند

## 10. منابع و ارجاعات (References)
- php.net: `header`
- OWASP: HTTP Security Response Headers Cheat Sheet (مرجع)
