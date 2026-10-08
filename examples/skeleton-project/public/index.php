<?php

declare(strict_types=1);

/**
 * Front Controller (سند C-01) — تنها نقطه‌ی ورود HTTP
 * اجرا: bin/php -S 127.0.0.1:8000 -t public
 */

require __DIR__ . '/../src/autoload.php';

use Pure\Core\ErrorHandler;
use Pure\Http\MiddlewarePipeline;
use Pure\Http\Request;
use Pure\Http\Response;
use Pure\Http\Router;
use Pure\Logging\Logger;

// ---------- ۱) خطاگیری سراسری (سند C-45) ----------
// رفع N8: پیش‌فرض امن — debug فقط با متغیر محیطی APP_DEBUG روشن می‌شود (در serve.sh توسعه‌ای = ۱).
// در production بدنه‌ی 500 عمومی است («internal error, id») و جزئیات فقط در لاگ می‌رود (سند S-47)؛
// درز متن SQLSTATE در پاسخ — همان چیزی که نقد v1.1.0 در POST زنده دید — دیگر رخ نمی‌دهد.
ErrorHandler::register(
    debug: (bool) getenv('APP_DEBUG'),             // توسعه: APP_DEBUG=1 | production: unset (پیش‌فرض امن)
    logFile: __DIR__ . '/../var/log/error.log',
);

// ---------- ۲) Router + Pipeline ----------
$router = new Router();
$pipeline = new MiddlewarePipeline();
// CSRF (رفع F12 — سند S-24): روی متدهای State-Changing اعتبارسنجی می‌شود؛
// Provider فقط وقتی هیچ credential محیطی (session/cookie) فعال نیست null می‌دهد.
// رفع N9: اگر session فعال است ولی هنوز توکنی ندارد (لبه‌ی fixation پیش از اولین GET)،
// توکن همان‌جا تولید می‌شود (generate-on-first-request) تا provider هرگز «nullِ session-دار» برنگرداند؛
// یعنی POST با sessionِ بی‌توکن دیگر عبور نمی‌کند (419) و سطح حمله‌ی CSRF واقعاً پوشیده می‌شود.
$pipeline->pipe(new Pure\Http\CsrfMiddleware(static function (): ?string {
    if (session_status() !== PHP_SESSION_ACTIVE) { return null; }
    $tok = $_SESSION['_csrf_token'] ?? null;
    if (!is_string($tok) || $tok === '') {
        $_SESSION['_csrf_token'] = $tok = bin2hex(random_bytes(32)); // CSPRNG فقط (RULES.json)
    }
    return $tok;
}));
$pipeline->pipe(new Pure\Http\SecurityHeadersMiddleware()); // ۶ هدر خط پایه + حذف X-Powered-By (S-41، رفع N5)
$pipeline->pipe(new Pure\Http\TimingMiddleware());          // زمان پاسخ (P-28)

require __DIR__ . '/../src/routes.php'; // در این فایل $router پر می‌شود

// ---------- ۳) Dispatch ----------
$request = Request::fromGlobals();
$match = $router->match($request->method, $request->path);

// رفع N4: 404/405 هم از pipeline عبور می‌کنند — پرترافیک‌ترین پاسخ‌های خطا هم باید
// خط پایه‌ی امنیتی (S-41) را بگیرند؛ 405 با هدر Allow طبق RFC 9110 §15.5.5.
$httpError = static function () use ($router, $request, $match): Response {
    if ($match === 'method_not_allowed') {
        return Response::json(['error' => 'method_not_allowed'], 405)
            ->withHeader('Allow', implode(', ', $router->allowedMethodsFor($request->path)));
    }
    return Response::json(['error' => 'not_found'], 404);
};

$response = match (true) {
    $match === null, $match === 'method_not_allowed' => $pipeline->handle($request, $httpError),
    default => (function () use ($pipeline, $request, $match): Response {
        [$route, $params] = $match;
        return $pipeline->handle($request, static fn (Request $r): Response => ($route->handler)($r, $params));
    })(),
};

$response->send();
