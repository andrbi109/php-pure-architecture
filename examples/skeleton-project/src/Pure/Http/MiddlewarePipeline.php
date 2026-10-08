<?php

declare(strict_types=1);

/**
 * Pure\Http\MiddlewarePipeline — زنجیره‌ی Middleware با الگوی «پیاز» (سند C-05، A-11)
 *
 * قرارداد Middleware (هر دو شکل مجاز):
 *   1) callable: function (Request $req, callable $next): Response
 *   2) object با متد handle(Request, callable): Response
 *
 * ترتیب: اولین pipe خارج‌ترین لایه‌ی پیاز است (اول اجرا می‌شود، آخر تمام می‌شود).
 */
namespace Pure\Http;

final class MiddlewarePipeline
{
    /** @var array<mixed> */
    private array $middlewares = [];

    public function pipe(mixed $middleware): self
    {
        $this->middlewares[] = $middleware;
        return $this;
    }

    /** @param callable(Request): Response $handler هسته‌ی اپ (مقصد نهایی) */
    public function handle(Request $request, callable $handler): Response
    {
        // build از انتها به ابتدا: هر middleware، $next را می‌بیند
        $next = function (Request $req) use ($handler): Response {
            return $handler($req);
        };
        foreach (array_reverse($this->middlewares) as $mw) {
            $nextFn = $next; // capture
            $next = function (Request $req) use ($mw, $nextFn): Response {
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

// ---------------------------------------------------------------------
// Middlewareهای آماده‌ی رایج (کپی‌پذیر در پروژه‌ها)
// ---------------------------------------------------------------------

/** Auth/CSRF/Logging مثال: Middleware لاگ‌زنی زمان پاسخ */
final class TimingMiddleware
{
    public function handle(Request $req, callable $next): Response
    {
        $t0 = hrtime(true);
        $res = $next($req);
        $ms = (hrtime(true) - $t0) / 1e6;
        $res = $res->withHeader('X-Response-Time-ms', number_format($ms, 2, '.', ''));
        return $res;
    }
}

/**
 * Middleware امنیتی: هدرهای خط پایه روی همه‌ی پاسخ‌ها (سند S-41، RULES.json security_baseline.headers).
 * رفع F17: حالا ۶ هدر از ۶ — CSP و HSTS (فقط روی https) هم اضافه شدند.
 * رفع N5: حذف X-Powered-By — افشای نسخه‌ی PHP انگشت‌نگاری (fingerprint) سرور را آسان
 * می‌کند و با روایت «خط پایه‌ی امنیتی ۶/۶» سازگار نبود (سند S-46).
 * CSP پیش‌فرض محتاط است؛ در پروژه‌های واقعی per-scope تنظیم کنید (سند S-42).
 */
final class SecurityHeadersMiddleware
{
    public function __construct(
        private readonly string $csp = "default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:",
        private readonly string $hsts = 'max-age=31536000; includeSubDomains',
    ) {}

    public function handle(Request $req, callable $next): Response
    {
        // رفع N5: افشای نسخه‌ی PHP حذف شود (expose_php در ini سیستم است)؛
        // headers_sent: در CLI/بعد از خروجی، header_* no-op با Warning است — تمیز رد شو
        if (!headers_sent()) { header_remove('X-Powered-By'); }
        $res = $next($req)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->withHeader('Content-Security-Policy', $this->csp);
        if ($req->https) {
            $res = $res->withHeader('Strict-Transport-Security', $this->hsts);
        }
        return $res;
    }
}

/**
 * Middleware CSRF (رفع F12 — سند S-24): روی متدهای State-Changing، توکن HMAC-signed را
 * با hash_equals بررسی می‌کند. سازگار با scaffolds/csrf.php (فیلد _csrf + هدر X-CSRF-Token).
 *
 * @param callable(): ?string $tokenProvider توکن معتبر فعلی را برمی‌گرداند یا null اگر
 *   هیچ credential محیطی (session/cookie) فعال نیست. سیاست OWASP: بدون auth محیطی،
 *   حمله‌ی CSRF قابل‌استثمار نیست؛ در آن حالت درخواست عبور می‌کند (مثلاً API کلیدمحور).
 *   قرارداد رفع N9: اگر session فعال است، provider هرگز null برنگرداند — توکن را همان‌جا
 *   generate-on-first-request تولید کند تا لبه‌ی «session فعال ولی بی‌توکن» بسته شود.
 */
final class CsrfMiddleware
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(
        private readonly \Closure $tokenProvider,
        private readonly string $fieldName = '_csrf',
    ) {}

    public function handle(Request $req, callable $next): Response
    {
        if (in_array($req->method, self::SAFE_METHODS, true)) { return $next($req); }
        $expected = ($this->tokenProvider)();
        if ($expected === null || $expected === '') {
            return $next($req); // بدون session فعال — سطح حمله CSRF وجود ندارد
        }
        $token = $req->header('X-CSRF-Token') ?? ($req->post[$this->fieldName] ?? '');
        $token = is_string($token) ? $token : '';
        if ($token === '' || !hash_equals($expected, $token)) {
            return Response::json(['error' => 'csrf_token_missing_or_invalid'], 419);
        }
        return $next($req);
    }
}
