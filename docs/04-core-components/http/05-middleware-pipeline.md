# C-05 — Middleware Pipeline

## 1. هدف (Purpose)
ساخت زنجیره‌ی پردازش درخواست با الگوی «پیاز»: هر middleware می‌تواند قبل و بعد از هسته‌ی برنامه کار کند، پاسخ را پیرایش کند، یا با short-circuit مسیر را زودهنگام قطع کند — با قرارداد ساده‌ی callable یا interface، به‌صورت سراسری و per-route.

## 2. پیش‌نیازها (Prerequisites)
- سند C-01 — Pipeline در گام ۵ bootstrap ساخته می‌شود؛ سند C-02/C-03 برای قرارداد ورودی/خروجی `(Request, next): Response`.
- scaffold: `scaffolds/pipeline.php` (`MiddlewarePipeline` + `TimingMiddleware` + `SecurityHeadersMiddleware`).
- برای نمونه‌های واقعی Auth/RateLimit: `scaffolds/session.php`، `scaffolds/csrf.php`، `scaffolds/rate-limiter.php`.

## 3. مفهوم (Concept)
Pipeline فهرستی از middlewareها را حول یک handler نهایی می‌پیچد: اولین pipe «خارج‌ترین لایه‌ی پیاز» است — اول اجرا می‌شود و آخر تمام. هر middleware دو فرصت دارد:
- **قبل از `$next`**: بررسی ورودی (Auth، CSRF، Rate limit) و در صورت لزوم short-circuit با پاسخ زودهنگام (مثلاً 401/429) بدون رسیدن به هسته.
- **بعد از `$next`**: پیرایش پاسخ (هدرهای امنیتی، اندازه‌گیری زمان، لاگ).
قرارداد دوقلو scaffold: یا `function (Request $req, callable $next): Response` یا کلاس با متد `handle(Request, callable): Response`. اگر خروجی از نوع `Response` نباشد، pipeline با `LogicException` شکست می‌خورد — خطای قرارداد زودتر از استقرار دیده می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| قرارداد middleware | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| callable خالص | بدون کلاس، مناسب MWهای کوچک | بدون type-hint داخلی | مجاز |
| کلاس با متد handle | تست‌پذیر، قابل تزریق وابستگی | کمی کد بیشتر | انتخاب برای MWهای جدی |
| PSR-15 MiddlewareInterface | استاندارد | نیازمند PSR-7 و delegate | رد (zero-dependency) |
| خط لوله بر پایه Event | decoupling | ترتیب نامطمئن، دیباگ سخت | رد |

مقایسه با جایگزین: در مدل «hook-based» ترتیب اجرا مخفی می‌شود؛ در پیاز، ترتیبِ آرایه‌ی pipeها قرارداد صریح است و با یک نگاه در Front Controller دیده می‌شود.

## 5. طراحی (Design)

```text
Request
  → SecurityHeadersMiddleware (خارج‌ترین)
      → RateLimitMiddleware ──(رد)──> Response 429 [short-circuit]
          → AuthMiddleware ──(رد)──> Response 401 [short-circuit]
              → TimingMiddleware → هسته‌ی برنامه (handler مسیر)
Response از داخل به بیرون برمی‌گردد؛ هر لایه می‌تواند آن را با with* پیرایش کند.
```

تصمیمات: MWهای امنیت پایه (SecurityHeaders، Timing) سراسری و MWهای دامنه‌ای (Auth، RateLimit) per-route یا per-group با `$r->group('/api', ..., $mw)`؛ build زنجیره از انتها به ابتدا انجام می‌شود تا هر middleware `$next` درست را ببیند؛ پاسخ زودهنگام یعنی بازگشت Response بدون فراخوانی `$next`.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Http;
final class MiddlewarePipeline
{
    /** @var array<mixed> */ private array $middlewares = [];
    public function pipe(mixed $middleware): self { $this->middlewares[] = $middleware; return $this; }
    /** @param callable(Request): Response $handler هسته‌ی اپ */
    public function handle(Request $request, callable $handler): Response
    {
        // build از انتها به ابتدا: هر middleware، $next صحیح را می‌بیند
        $next = fn (Request $req): Response => $handler($req);
        foreach (array_reverse($this->middlewares) as $mw) {
            $nextFn = $next; // capture
            $next = function (Request $req) use ($mw, $nextFn): Response {
                // قرارداد دوقلو: کلاس با handle() یا callable
                $response = is_object($mw) && method_exists($mw, 'handle')
                    ? $mw->handle($req, $nextFn)
                    : $mw($req, $nextFn);
                if (!$response instanceof Response) {
                    throw new \LogicException('middleware must return Pure\Http\Response');
                }
                return $response;
            };
        }
        return $next($request);
    }
}
/** نمونه‌ی کامل Auth: short-circuit با 401 بر اساس سشن */
final class AuthMiddleware
{
    public function __construct(private readonly string $loginPath) {}
    public function handle(Request $req, callable $next): Response
    {
        // نشست خالی یا ناقص = احراز نشده؛ قبل از رسیدن به هسته رد می‌شود
        if (!isset($_SESSION['user_id']) || $_SESSION['user_id'] <= 0) {
            return Response::redirect($this->loginPath . '?next=' . rawurlencode($req->path), 302);
        }
        if (!hash_equals((string) ($_SESSION['token'] ?? ''), (string) ($_COOKIE['st'] ?? ''))) { return Response::json(['error' => 'forbidden'], 403); } // مقایسه‌ی زمان‌ثابت
        return $next($req); // ادامه‌ی پیاز
    }
}
/** نمونه‌ی کامل RateLimit: قفل با 429 + هدر Retry-After */
final class RateLimitMiddleware
{
    /** @var array<string, array{count:int, window:int}> */ private array $buckets = [];
    public function __construct(
        private readonly int $maxRequests = 30,
        private readonly int $windowSeconds = 60,
    ) {}
    public function handle(Request $req, callable $next): Response
    {
        $key = $req->ip . '|' . $req->path;
        $now = time();
        $bucket = $this->buckets[$key] ?? ['count' => 0, 'window' => $now];
        if ($bucket['window'] + $this->windowSeconds < $now) {
            $bucket = ['count' => 0, 'window' => $now]; // پنجره‌ی جدید
        }
        $bucket['count']++;
        $this->buckets[$key] = $bucket;
        $remaining = max(0, $this->maxRequests - $bucket['count']);
        if ($bucket['count'] > $this->maxRequests) {
            $retry = (string) max(1, $bucket['window'] + $this->windowSeconds - $now);
            return Response::json(['error' => 'rate_limited'], 429)->withHeader('Retry-After', $retry);
        }
        return $next($req)->withHeader('X-RateLimit-Remaining', (string) $remaining);
    }
}
```

نکته: نگاشت درون-حافظه فقط برای دمو کافی است؛ در استقرار واقعی شمارنده را از `scaffolds/rate-limiter.php` (فایل/کش) بخوانید تا بین پردازش‌ها باقی بماند.

## 7. مثال استفاده (Usage)

```bash
bin/php -r '
require "scaffolds/request.php"; require "scaffolds/response.php"; require "scaffolds/pipeline.php";
$mw = new class {
    public function handle(Pure\Http\Request $r, callable $n): Pure\Http\Response {
        if ($r->header("Authorization") === "") { return Pure\Http\Response::json(["error" => "unauthorized"], 401); }
        return $n($r)->withHeader("X-Auth", "ok"); // پیرایش پاسخ پس از هسته
    }
};
$pipe = (new Pure\Http\MiddlewarePipeline())->pipe($mw);
$noAuth = Pure\Http\Request::create("GET", "/api/secret");
$ok = Pure\Http\Request::create("GET", "/api/secret", ["headers" => ["Authorization" => "Bearer t"]]);
var_dump($pipe->handle($noAuth, fn() => Pure\Http\Response::text("secret"))->status());
var_dump($pipe->handle($ok, fn() => Pure\Http\Response::text("secret"))->headers()["X-Auth"]);
'
```

خروجی انتظاری:
```text
int(401)
string(2) "ok"
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- بین Requestها حافظه‌ی مشترک وجود ندارد؛ هر state middleware (مثل شمارنده‌ی RateLimit) باید در فایل/کش ذخیره شود وگرنه در هر درخواست ریست می‌شود.
- `php -S` تک‌نخی است؛ race روی buckets دیده نمی‌شود اما در nginx+FPM حتماً از قفل/مکانیزم اتمیک استفاده کنید.
- ترتیب pipeها قرارداد است: امنیت‌ها (CSRF/Auth) قبل از MWهای سنگین بیایند تا short-circuit ارزان باشد؛ middleware هرگز `echo` نمی‌کند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] short-circuit و پاسخ زودهنگام بدون فراخوانی هسته کار می‌کند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/functions.anonymous.php
- https://www.php.net/manual/en/function.array-reverse.php
