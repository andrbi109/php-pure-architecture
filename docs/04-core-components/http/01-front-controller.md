# C-01 — Front Controller و Bootstrap

## 1. هدف (Purpose)
تمام درخواست‌های HTTP باید از یک «نقطه‌ی ورود» واحد (Front Controller) عبور کنند تا bootstrap برنامه — autoload، خطاگیری سراسری، config، ثبت routes و dispatch — دقیقاً یک‌بار و با ترتیب قطعی اجرا شود. این سند فایل `public/index.php` را به‌عنوان تنها نقطه‌ی ورود پروژه‌ی PHP خالص مستند می‌کند و ترتیب بارگذاری اجزای آن را تثبیت می‌کند.

## 2. پیش‌نیازها (Prerequisites)
- اجرای PHP با `bin/php` (باینری استاتیک پروژه) و سرور توسعه: `bin/php -S 127.0.0.1:8000 -t public`.
- آشنایی با ADR-0003 (Front Controller به‌عنوان پیش‌فرض)، ADR-0004 (Autoloader دستی) و ADR-0010 (سرور توسعه در برابر سرور واقعی).
- scaffolds مرتبط: `scaffolds/autoloader.php`، `scaffolds/error-handler.php`، `scaffolds/config.php`، `scaffolds/router.php`، `scaffolds/pipeline.php`، `scaffolds/request.php`، `scaffolds/response.php`.
- قالب مرجع برای bootstrap: `templates/front-controller-template.php`.

## 3. مفهوم (Concept)
در الگوی Front Controller، وب‌سرور هر مسیری (`/users/1`، `/about`، `/api/items` و ...) را به یک فایل واحد هدایت می‌کند؛ مسیر واقعی از `REQUEST_URI` استخراج و توسط Router تطبیق داده می‌شود. مزیت کلیدی، «bootstrap قطعی» است: هر درخواست با همان ترتیب و همان تنظیمات شروع می‌شود و هیچ اسکریپت دیگری امکان دور زدن خطاگیری، Auth سراسری یا هدرهای امنیتی ندارد. این الگو همچنین تست‌پذیری را ساده می‌کند، چون کل چرخه‌ی درخواست/پاسخ تابعی خالص است: `Request → Pipeline → Response`.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| Front Controller واحد | bootstrap قطعی، Auth/Error سراسری، تست‌پذیری بالا | نیاز به rule برای مسیرهای استاتیک | انتخاب پروژه |
| چند اسکریپت (per-page) | بدون rewrite لازم | bootstrap تکراری، حفره‌ی امنیتی با هر فراموشی | رد |
| چند Front Controller برای ماژول‌ها | جداسازی استقرار | دو نقطه‌ی ورود = دو نقطه‌ی ابراز ضعف | رد در مقیاس کوچک |

مقایسه با جایگزین: در الگوی per-page هر فایل باید خودش خطاگیری و session را راه‌اندازی کند؛ یک فراموشی یعنی فاش شدن استک خطا یا دور زدن CSRF. Front Controller این «نقاط فراموشی» را حذف می‌کند؛ بهای آن، یک rule ساده‌ی rewrite است.

## 5. طراحی (Design)

```text
[Web Server] ── همه‌ی مسیرهای داینامیک ──> public/index.php (Front Controller)
   1) require autoloader            ← اول از همه
   2) ErrorHandler::register()      ← قبل از هر منطق برنامه
   3) (new Config())->load()         ← پیش از هر سرویس
   4) Router: ثبت routes            ← بدون اجرای handler
   5) Pipeline: MWهای سراسری        ← SecurityHeaders، Timing
   6) dispatch                      ← Request::fromGlobals → match → handler → Response::send
```

تصمیمات طراحی:
- assets استاتیک (`css/`، `js/`، `img/`) مستقیماً توسط وب‌سرور سرو می‌شوند و به PHP نمی‌رسند.
- هر خطای bootstrap پیش از ثبت error handler باید با خروج خالص و پیام عمومی مدیریت شود (بدون استک، بدون مسیرها).
- فقط یک نقطه‌ی خروجی وجود دارد: `Response::send()`. هیچ handler یا middleware مجاز به `echo` مستقیم نیست.
- در صورت نیاز به پایگاه‌داده، اتصال فقط از طریق `scaffolds/pdo-factory.php` ساخته می‌شود و همه‌ی کوئری‌ها Prepared Statement هستند.

## 6. پیاده‌سازی (Implementation)

```php
<?php
// public/index.php — تنها نقطه‌ی ورود برنامه (Front Controller)
declare(strict_types=1);

// 1) Autoload — قبل از هر چیز، تا همه‌ی کلاس‌ها loadable باشند
require __DIR__ . '/../scaffolds/autoloader.php';

// 2) خطاگیری سراسری — هر خطا/استثنا به Response امن تبدیل می‌شود
\Pure\Core\ErrorHandler::register();

// 3) Config — مقادیر محیطی پیش از ساختن هر سرویس (Config instance است؛ load آرگومان فایل می‌گیرد — سند C-28)
$config = (new \Pure\Core\Config())->load(__DIR__ . '/../config/app.php');

// 4) Routes — تعریف مسیرها؛ handlerها اینجا اجرا نمی‌شوند
$router = new \Pure\Http\Router();
require __DIR__ . '/../src/routes.php';

// 5) Pipeline سراسری — ترتیب: امنیت، سپس اندازه‌گیری زمان
$pipeline = new \Pure\Http\MiddlewarePipeline();
$pipeline->pipe(new \Pure\Http\SecurityHeadersMiddleware());
$pipeline->pipe(new \Pure\Http\TimingMiddleware());

// 6) Dispatch — ساخت Request از سوپرگلوبال‌ها و تطبیق مسیر
$request = \Pure\Http\Request::fromGlobals();
$matched = $router->match($request->method, $request->path);

$response = match (true) {
    $matched === null => \Pure\Http\Response::json(['error' => 'not_found'], 404),
    $matched === 'method_not_allowed' => \Pure\Http\Response::json(['error' => 'method_not_allowed'], 405),
    default => $pipeline->handle(
        $request,
        fn ($req): \Pure\Http\Response => ($matched[0]->handler)($req, ...array_values($matched[1]))
    ),
};
$response->send(); // تنها نقطه‌ی خروجی برنامه
```

نکته‌ی امنیتی: در HTML هرگز مقادیر ورودی کاربر را خام چاپ نکنید؛ همیشه با `htmlspecialchars($value, ENT_QUOTES, 'UTF-8')` escape کنید و خروجی JSON را فقط با `Response::json()` بفرستید.

## 7. مثال استفاده (Usage)

```bash
bin/php -S 127.0.0.1:8000 -t public
```

```bash
curl -i http://127.0.0.1:8000/hello
curl -i -X DELETE http://127.0.0.1:8000/hello
curl -i http://127.0.0.1:8000/nope
```

خروجی انتظاری (خلاصه):
- درخواست اول: `HTTP/1.1 200 OK`، هدرهای `X-Content-Type-Options`، `X-Response-Time-ms` و بدنه‌ی JSON.
- درخواست دوم: `HTTP/1.1 405 Method Not Allowed` (مسیر هست، متد مجاز نیست).
- درخواست سوم: `HTTP/1.1 404 Not Found`.
- تست CLI بدون وب‌سرور: `bin/php -r "echo 'bootstrap ok';"` برای اطمینان از سالم بودن باینری و مسیرها.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `php -S` تک‌نخی است؛ برای دمو و توسعه کافی است اما concurrency واقعی نیازمند nginx+FPM است (ADR-0010).
- بین Requestها حافظه‌ی مشترک وجود ندارد؛ هر global در bootstrap فقط برای همان درخواست معتبر است.
- خطاهای سطح bootstrap (مثل نبود فایل autoloader) قبل از ثبت ErrorHandler رخ می‌دهند؛ `display_errors` در ini باید خاموش و لاگ فعال باشد.
- در وب‌سرور واقعی، rule rewrite باید دقیقاً «فقط مسیرهای داینامیک» را به index.php بفرستد تا DOS روی اسکریپت‌های استاتیک ایجاد نشود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] فقط یک نقطه‌ی ورود و تنها خروجی برنامه `Response::send()` است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/reserved.variables.server.php
- https://www.php.net/manual/en/features.commandline.webserver.php
- https://www.php.net/manual/en/function.set-exception-handler.php
- https://www.php.net/manual/en/function.set-error-handler.php
