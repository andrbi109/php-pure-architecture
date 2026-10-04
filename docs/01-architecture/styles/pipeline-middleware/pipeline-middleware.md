# A-11 — Pipeline / Middleware

## 1. هدف (Purpose)
پردازش درخواست HTTP به‌صورت زنجیره‌ای از لایه‌ها (الگوی پیاز / Onion): Request از میان middlewareها به Handler می‌رسد و Response از همان مسیر برمی‌گردد. هدف این سند: هسته‌ی زنجیره با Closure و `array_reduce` (هم‌راستا با `scaffolds/pipeline.php` و `Pure\Http\MiddlewarePipeline`)، تعریف short-circuit و پاسخ زودهنگام، تفکیک middlewareهای سراسری و per-route، و سه نمونه‌ی واقعی RateLimit / Auth / Logging به‌همراه تست با TestCase روی سناریوی سفارش‌های فروشگاه کوچک.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ (Closure، `fn`، `str_starts_with`، `hrtime`).
- `scaffolds/pipeline.php` — پیاده‌سازی آماده‌ی `Pure\Http\MiddlewarePipeline` با همین قرارداد.
- `scaffolds/request.php` و `scaffolds/response.php` — مدل HTTP درخواست/پاسخ (`Pure\Http\Request/Response`).
- `scaffolds/rate-limiter.php` — نسخه‌ی ماندگار RateLimiter برای تغذیه‌ی سیاست مجوز RateLimit.
- `scaffolds/logger.php` (`Pure\Logging\Logger`) و `scaffolds/test-runner.php` (`Pure\Testing\TestCase/TestRunner`).

## 3. مفهوم (Concept)
- **Middleware:** واحدی با امضای ثابت `fn(Request $r, callable $next): Response` که سه کار می‌کند: پردازش قبل از هندلر، بعد از هندلر، یا هر دو.
- **زنجیره (Chain):** ترتیب اجرا معنادار است؛ Logging بیرونی‌ترین، سپس RateLimit، سپس Auth نزدیک‌تر به Handler.
- **الگوی پیاز:** هر MW حول لایه‌های داخلی می‌پیچد؛ مسیر برگشتِ پاسخ از همان لایه‌ها عبور می‌کند.
- **short-circuit:** MW بدون صدا زدن `$next` پاسخ می‌دهد — ۴۰۱ در Auth، ۴۲۹ در RateLimit؛ درخواست هرگز به Handler نمی‌رسد.
- **سراسری vs per-route:** سراسری‌ها برای همه‌ی مسیرها (Logging، RateLimit)؛ per-route فقط یک مسیر (Auth روی /admin).
- **ترکیب تابعی:** handler نهایی با `array_reduce` روی آرایه‌ی معکوس‌شده ساخته می‌شود — بدون حلقه‌ی صریح و بدون کلاس تزئین‌گر اضافه.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| Pipeline با array_reduce | ترکیب تابعی تمیز؛ ترتیب با یک آرایه | برای تازه‌کارها غیرمستقیم است | پیش‌فرض HTTP در PHP خالص |
| Decorator کلاس‌محور | تایپ‌پشتی قوی؛ تست ساده‌ی هر لایه | برای هر تزئین یک کلاس و ترکیب دستی | تزئین‌های ثابت و کم‌تعداد |
| if/switch در Front Controller | ساده‌ترین حالت ممکن | با هر قاعده‌ی جدید شلوغ و شکننده | نمونه‌سازی سریع |
| رویداد (before/after hooks) | جداسازی کامل جریان از کارهای جانبی | جریان پاسخ صریح نیست؛ ردیابی سخت | هم‌زمانی کارهای غیرمسیر |

مقایسه‌ی صریح با جایگزین نزدیک: نزدیک‌ترین الگو Decorator است؛ در Decorator هر middleware کلاسی است که همان Interface را پیاده می‌کند و ترکیب با `new Auth(new RateLimit(new Handler()))` دستی انجام می‌شود؛ Pipeline همان ایده را با Closure ترکیب می‌کند تا ترتیب با یک آرایه‌ی ساده عوض شود و per-route افزودن لایه بی‌دردسر باشد. اگر تعداد لایه‌ها پویا و پیکربندی‌شده است Pipeline برتری دارد؛ اگر دو سه تزئین ثابت دارید، Decorator صریح‌تر و تایپ‌پشتی‌تر است.

## 5. طراحی (Design)
```
Request ──▶ Logging ──▶ RateLimit ──▶ Auth ──▶ Handler ──▶ Response
              │            │           │            ▲
              │            │ short     │ short      │
              │            ▼ 429       ▼ 401        │
              └────────────┴───────────┴────────────┘  ← پاسخ زودهنگام از همان لایه
```
ساختار فایل/کلاس:
- `scaffolds/pipeline.php` — هسته‌ی مرجع `Pure\Http\MiddlewarePipeline` (ارجاع، همین قرارداد).
- `src/Http/RoutePipeline.php` — ساخت زنجیره‌ی سراسری + per-route با array_reduce.
- `src/Http/Middleware/` — Logging.php، RateLimit.php، Auth.php.
- `tests/PipelineTest.php` — تست short-circuit با `Pure\Testing\TestCase`.
تصمیمات کلیدی:
1. امضای یکسان برای همه‌ی MWها؛ ترتیب آرایه = ترتیب اجرا (اولین = بیرونی‌ترین).
2. Handler پیش‌فرض انتهای زنجیره است؛ MWها همیشه از `$next` عبور می‌دهند مگر short-circuit آگاهانه.
3. per-route middlewareها بعد از سراسری‌ها اضافه می‌شوند (داخل‌تر) تا سیاست مسیر دقیق‌تر اجرا شود.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace App\Http;

use Pure\Http\Request;
use Pure\Http\Response;

// هسته‌ی زنجیره — هم‌راستا با scaffolds/pipeline.php (Pure\Http\MiddlewarePipeline)
final class RoutePipeline
{
    /** ساخت handler نهایی از middlewareها با array_reduce — الگوی پیاز */
    public static function build(array $middlewares, callable $handler): callable
    {
        // از انتهای آرایه به ابتدا می‌پیچیم تا اولین MW بیرونی‌ترین لایه شود
        return array_reduce(
            array_reverse($middlewares),
            fn(callable $next, callable $mw) => fn(Request $req) => $mw($req, $next),
            fn(Request $req) => $handler($req),   // هسته‌ی داخلی: خودِ Handler
        );
    }
}

// MW نمونه‌ی ۱: لاگ — بیرونی‌ترین لایه؛ همیشه عبور می‌دهد و زمان را می‌سنجد
final class Logging
{
    public function __construct(private \Pure\Logging\Logger $log) {}

    public function __invoke(Request $req, callable $next): Response
    {
        $start = hrtime(true);
        $res = $next($req);
        $this->log->info('درخواست', ['path' => $req->path, 'ms' => intdiv(hrtime(true) - $start, 1_000_000)]);
        return $res;
    }
}

// MW نمونه‌ی ۲: احراز هویت با short-circuit — ۴۰۱ بدون رسیدن به Handler
final class Auth
{
    public function __invoke(Request $req, callable $next): Response
    {
        $token = $req->header('Authorization') ?? '';
        if (!str_starts_with($token, 'Bearer shop-')) {
            return new Response('دسترسی غیرمجاز', 401);   // پاسخ زودهنگام
        }
        return $next($req);
    }
}

// MW نمونه‌ی ۳: محدودسازی نرخ با short-circuit — ۴۲۹ وقتی سقف پر شد
final class RateLimit
{
    /** @param \Closure(string): bool $allow سیاست مجوز — در عمل از scaffolds/rate-limiter.php */
    public function __construct(private \Closure $allow) {}

    public function __invoke(Request $req, callable $next): Response
    {
        $key = 'api:' . ($req->header('X-Client') ?? 'anon');
        if (!($this->allow)($key)) {
            return new Response('تعداد درخواست بیش از حد', 429);  // short-circuit
        }
        return $next($req);
    }
}

// تست زنجیره با scaffolds/test-runner.php — short-circuit باید ۴۰۱ بدهد
final class PipelineTest extends \Pure\Testing\TestCase
{
    public function testAuthShortCircuit(): void
    {
        $chain = RoutePipeline::build([new Auth()], fn($req) => new Response('ok', 200));
        $res = $chain(new Request('GET', '/orders', []));
        $this->assertSame(401, $res->getStatusCode());
    }
}
```
Use Case کامل: درخواست POST /orders با توکن معتبر از سه لایه عبور می‌کند و Handler سفارش را با ۲۰۱ ثبت می‌کند؛ همان درخواست بدون توکن در لایه‌ی Auth با ۴۰۱ قطع می‌شود و هرگز به Handler نمی‌رسد — لاگ با این حال ثبت شده است (لایه‌ی بیرونی).

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "scaffolds/autoloader.php";
$allow = fn(string $key) => true;   // در عمل: scaffolds/rate-limiter.php
$chain = App\Http\RoutePipeline::build(
    [new App\Http\Logging(new Pure\Logging\Logger("logs/app.log")), new App\Http\RateLimit($allow), new App\Http\Auth()],
    fn($req) => new Pure\Http\Response("سفارش ثبت شد", 201)
);
echo $chain(new Pure\Http\Request("POST", "/orders", ["Authorization" => "Bearer shop-1"]))->getStatusCode() . PHP_EOL;
echo $chain(new Pure\Http\Request("POST", "/orders", []))->getStatusCode() . PHP_EOL;
'
# خروجی انتظاری:
# 201
# 401

bin/php scaffolds/test-runner.php tests/PipelineTest.php
# خروجی انتظاری:
# OK — 1 test, 1 assertion
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- pdo_sqlite در بیلد استاتیک sandbox غایب است → SQLite3 یا MariaDB کاربر-فضا روی پورت 13306.
- php -S تک‌نخی است؛ RateLimit درون‌حافظه‌ای فقط برای یک فرآیند معتبر است — برای ماندگاری از scaffolds/rate-limiter.php استفاده کنید.
- پردازش‌ها در هر نشست دوباره استارت می‌شوند؛ شمارنده‌ها و لاگ‌ها بین نشست‌ها در حافظه نمی‌مانند.
- اجرای همه‌چیز فقط با bin/php؛ eval/exec/system/passthru/proc_open/popen ممنوع.
- ترتیب middlewareها باگ‌های منطقی می‌سازد (مثلاً Auth بعد از Handler هیچ فایده ندارد)؛ ترتیب را تست کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون توابع اجرای فرمان؛ توکن فقط مقایسه‌ی پیشوندی و بدون eval)
- [ ] short-circuitها تست‌شده‌اند (۴۰۱/۴۲۹ پیش از Handler)

## 10. منابع و ارجاعات (References)
- php.net/manual/en/function.array-reduce.php — ترکیب تابعی زنجیره‌ی middlewareها
- php.net/manual/en/functions.arrow.php — Closureهای تک‌خطی برای پیچیدن لایه‌ها
- php.net/manual/en/closure.examples.php — Closure به‌عنوان handler قابل‌فراخوانی
