# A-16 — Front Controller

## 1. هدف (Purpose)

تمرکز کل چرخه‌ی ورود درخواست در **تنها نقطه‌ی ورود** (`public/index.php`): Bootstrap، خطاگیری سراسری، ساخت Request، Pipeline/Router و Dispatch همه در یک اسکریپت انجام می‌شود و هیچ URL مستقیماً به فایل برنامه نمی‌رسد. دستاوردها:

- یک نقطه برای اعمال امنیت پایه (هدرهای امنیتی، سیاست خطا، محدودسازی ورودی).
- نقشه‌ی کامل درخواست‌ها در Router؛ URL تمیز بدون اسکریپت‌های ورود متعدد.
- تست‌پذیری: کل برنامه با یک فراخوانی به handler قابل اجراست (بدون وب).
- **پیش‌نیاز بسیاری از معماری‌های دیگر**: Pipeline/Middleware (A-11)، MVC (A-02)، Layered (A-01)، Microservices سبک (A-13) و هر Dispatch متمرکز دیگر، همه روی یک نقطه‌ی ورود سوار می‌شوند.

## 2. پیش‌نیازها (Prerequisites)

- PHP 8.x با `declare(strict_types=1)`؛ اجرای همه‌چیز با `bin/php`.
- `templates/front-controller-template.php` — قالب آماده‌ی همین الگو در مخزن.
- Scaffoldهای HTTP: `scaffolds/request.php` (`Pure\Http\Request`)، `scaffolds/response.php` (`Pure\Http\Response`)، `scaffolds/router.php` (`Pure\Http\Router`)، `scaffolds/pipeline.php` (`Pure\Http\MiddlewarePipeline` + `TimingMiddleware` + `SecurityHeadersMiddleware`).
- `scaffolds/error-handler.php` — خطاگیری کامل‌تر (لاگ + صفحه‌ی خطا) برای پروژه‌ی واقعی.
- تنظیم وب‌سرور: همه‌ی مسیرهای ناشناخته به `public/index.php` بازنویسی شوند (nginx یا `php -S` با router script).

## 3. مفهوم (Concept)

- در Multi-entry Script هر فایل PHP یک نقطه‌ی ورود است؛ bootstrap تکرار می‌شود، URLها به شکل `user.php?id=5` زشت‌اند و هر فایل باید خودش امنیت را اعمال کند.
- در Front Controller، وب‌سرور **هر درخواست را به یک فایل** می‌فرستد؛ آنجا یک‌بار bootstrap انجام می‌شود، Request ساخته می‌شود و Router تصمیم می‌گیرد چه handlerی اجرا شود.
- ترتیب استاندارد اجرا در `public/index.php`: خطاگیری سراسری ← Bootstrap/Autoload ← `Request::fromGlobals()` ← تعریف مسیرها ← Pipeline (Middlewareها) ← Dispatch ← `Response::send()`.
- چون همه‌چیز از یک دروازه می‌گذرد، Middlewareها و قواعد امنیتی «یک‌بار نوشته، همیشه اعمال‌شده» هستند — همین ویژگی، شرط لازم سبک‌های Pipeline و Layered است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| Front Controller (این سند) | امنیت یک‌جا؛ URL تمیز؛ تست‌پذیری بالا؛ نقشه‌ی مسیر مرکزی | یک فایل حیاتی؛ نیاز به بازنویسی URL در وب‌سرور | پیش‌فرض همه‌ی پروژه‌های این مخزن |
| Multi-entry Script (هر صفحه یک فایل) | بدون بازنویسی URL؛ آشنایی قدیمی | Bootstrap تکراری؛ مسیرهای مستعد؛ تست سخت | اسکریپت‌های ابزاری تک‌فایلی |
| Microframework آماده | router و middleware بسته‌بندی‌شده | وابستگی خارجی؛ نقض سیاست مخزن | خارج از محدوده‌ی این پروژه |
| Router داخل CLI/Worker | بدون وب‌سرور | برای HTTP طراحی نشده | فقط صف و Cron |

**مقایسه‌ی صریح با نزدیک‌ترین جایگزین — Multi-entry Script:**

| محور | Front Controller | Multi-entry Script |
|---|---|---|
| امنیت | یک‌بار در دروازه برای همه‌ی مسیرها | هر فایل مسئول امنیت خودش؛ مستعد فراموشی |
| URL تمیز | `/user/5` | `user.php?id=5` |
| تست‌پذیری | برنامه = handler قابل فراخوانی؛ تست بدون وب | نیازمند شبیه‌سازی $_GET و include فایل |
| Bootstrap | یک‌بار در نقطه‌ی ورود | تکرار یا include دستی در هر فایل |
| نقشه‌ی درخواست | یک نگاه در Router | پراکنده در فایل‌سیستم |

## 5. طراحی (Design)

```
                       همه‌ی درخواست‌ها (هر URL)
                                │
                                ▼
              ┌─────────────────────────────────┐
              │       public/index.php           │ ← تنها نقطه‌ی ورود
              │  ۱) خطاگیری سراسری (error/exception) │
              │  ۲) Bootstrap: Autoload + scaffoldها │
              │  ۳) Request::fromGlobals()           │
              │  ۴) Pipeline: SecurityHeaders → Timing │
              │  ۵) Router → Dispatch (۴۰۴/۴۰۵ اینجا) │
              │  ۶) Response::send()                 │
              └─────────────────────────────────┘
                                │
        ┌──────────────┬────────┴────────┬───────────────┐
        ▼              ▼                 ▼               ▼
   GET / (HTML)   GET /api/health    GET /user/{id}    404 / 405
```

تصمیمات کلیدی:
1. خطاگیری **قبل از هر چیز** فعال می‌شود؛ استثناها و خطاها به ۵۰۰ با پیام عمومی تبدیل می‌شوند و جزئیات فقط در لاگ می‌رود.
2. هیچ echo مستقیم در برنامه نیست؛ خروجی فقط از طریق `Response::send()` — کنترل کامل هدر و وضعیت.
3. تصمیم ۴۰۴/۴۰۵ فقط در نقطه‌ی Dispatch گرفته می‌شود؛ handlerها همیشه با `(Request, array $params)` صدا زده می‌شوند.
4. `SecurityHeadersMiddleware` روی همه‌ی پاسخ‌ها اعمال می‌شود؛ `TimingMiddleware` زمان پاسخ را در هدر می‌گذارد (سند S-41).

## 6. پیاده‌سازی (Implementation)

```php
<?php

declare(strict_types=1);

use Pure\Http\MiddlewarePipeline;
use Pure\Http\Request;
use Pure\Http\Response;
use Pure\Http\Router;
use Pure\Http\SecurityHeadersMiddleware;
use Pure\Http\TimingMiddleware;

// ── ۱) خطاگیری سراسری — پیش از هر چیز دیگری ───────────────────────────
ini_set('display_errors', '0'); // جزئیات خطا هرگز به کاربر نمی‌رسد
error_reporting(E_ALL);
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    throw new ErrorException($msg, 0, $no, $file, $line); // خطاها هم استثنا می‌شوند
});
set_exception_handler(static function (Throwable $e): void {
    error_log('[fatal] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'خطای داخلی سرور'; // جزئیات فقط در لاگ
});

// ── ۲) Bootstrap: بارگذاری scaffoldهای کپی‌شده در پروژه ───────────────
require_once __DIR__ . '/../scaffolds/request.php';
require_once __DIR__ . '/../scaffolds/response.php';
require_once __DIR__ . '/../scaffolds/router.php';
require_once __DIR__ . '/../scaffolds/pipeline.php';

// ── ۳) Request تنها یک‌بار از سوپرگلوبال‌ها ساخته می‌شود ───────────────
$request = Request::fromGlobals();

// ── ۴) Router: نقشه‌ی کامل درخواست‌ها در یک نقطه ───────────────────────
$router = new Router();
$router->get('/', static function (Request $req): Response {
    $path = htmlspecialchars($req->path, ENT_QUOTES, 'UTF-8');
    return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'],
        "<h1>سلام از Front Controller</h1><p>مسیر: {$path}</p>");
});
$router->get('/api/health', static function (): Response {
    return new Response(200, ['Content-Type' => 'application/json; charset=utf-8'],
        json_encode(['status' => 'ok', 'time' => date('c')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
});
$router->get('/user/{id}', static function (Request $req, array $params): Response {
    $id = filter_var($params['id'] ?? '', FILTER_VALIDATE_INT);
    if ($id === false || $id < 1) {
        return new Response(422, ['Content-Type' => 'text/plain; charset=utf-8'], 'شناسه نامعتبر است');
    }
    return new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], "پروفایل کاربر {$id}");
});

// ── ۵) Pipeline: هدرهای امنیتی و زمان‌سنجی روی همه‌ی پاسخ‌ها ───────────
$pipeline = (new MiddlewarePipeline())
    ->pipe(new SecurityHeadersMiddleware())
    ->pipe(new TimingMiddleware());

// ── ۶) Dispatch و Emit — تصمیم ۴۰۴/۴۰۵ تنها در همین نقطه ──────────────
$response = $pipeline->handle($request, static function (Request $req) use ($router): Response {
    // نرمال‌سازی مسیر برای تطبیق مسیر ریشه (/) — scaffold ریشه را با رشته‌ی خالی کامپایل می‌کند
    $matched = $router->match($req->method, rtrim($req->path, '/'));
    return match (true) {
        $matched === null => new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], '۴۰۴ — مسیر یافت نشد'),
        $matched === 'method_not_allowed' => new Response(405, ['Content-Type' => 'text/plain; charset=utf-8'], '۴۰۵ — متد مجاز نیست'),
        default => ($matched[0]->handler)($req, $matched[1]), // فراخوانی closure ذخیره‌شده در پراپرتی
    };
});
$response->send();
```

## 7. مثال استفاده (Usage)

```bash
# کد بخش ۶ را در public/index.php ذخیره کنید و از ریشه‌ی مخزن اجرا کنید:
bin/php -S 0.0.0.0:8000 -t public
# (در sandbox پورت dev استاندارد 8000 است؛ nginx روی 8080 همان الگو را سرو می‌کند)

curl -i http://127.0.0.1:8000/api/health
# خروجی انتظاری:
# HTTP/1.1 200 OK
# X-Content-Type-Options: nosniff
# X-Frame-Options: DENY
# X-Response-Time-ms: 0.42
# {"status":"ok","time":"2025-01-01T10:00:00+00:00"}

curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/unknown      # 404
curl -s -X POST -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/api/health # 405
```

## 8. محدودیت‌ها و هشدارها (Limitations)

- quirk شناخته‌شده: `Router` مسیر ریشه را با رشته‌ی خالی کامپایل می‌کند؛ dispatch با `rtrim($req->path, '/')` نرمال می‌شود و همین به معنای «بی‌تفاوتی به / انتهایی» است.
- `php -S` تک‌نخی است و برای هم‌زمانی طراحی نشده؛ در sandbox فقط برای توسعه به‌کار می‌رود (پورت dev 8000، nginx روی 8080).
- بازنویسی URL اجباری است: اگر تنظیم nginx یا router script غلط باشد، فایل‌های داخلی در معرض دسترسی مستقیم قرار می‌گیرند.
- `error_log` در sandbox به stderr پروسه می‌رود و پردازش‌ها ephemeral هستند؛ برای لاگ دوام‌دار از `scaffolds/logger.php` استفاده کنید.
- تونل cloudflared برای پیش‌نمایش عمومی موقتی است؛ همان اعمال امنیتی دروازه را از تونل هم عبور می‌دهید (هدرها و ۴۰۴/۴۰۵ یکسان).
- در sandbox پایگاه‌داده با SQLite3 یا MariaDB فضای کاربر (پورت 13306) در دسترس است؛ `pdo_sqlite` غایب است و handlerها نباید به افزونه‌های ناموجود تکیه کنند.

## 9. چک‌لیست کیفیت (Checklist)

- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (display_errors خاموش؛ هدرهای SecurityHeadersMiddleware؛ escape خروجی HTML؛ بدون توابع اجرای فرمان)
- [ ] هیچ فایل PHP دیگری مستقیم قابل دسترسی نیست (همه‌ی مسیرها از public/index.php می‌گذرند)

## 10. منابع و ارجاعات (References)

- php.net — set_exception_handler: https://www.php.net/manual/en/function.set-exception-handler.php
- php.net — set_error_handler: https://www.php.net/manual/en/function.set-error-handler.php
- php.net — Built-in web server (php -S): https://www.php.net/manual/en/features.commandline.webserver.php
- php.net — header() و مدیریت پاسخ HTTP: https://www.php.net/manual/en/function.header.php
