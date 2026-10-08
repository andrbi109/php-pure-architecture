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
ErrorHandler::register(
    debug: true,                                   // در production: false
    logFile: __DIR__ . '/../var/log/error.log',
);

// ---------- ۲) Router + Pipeline ----------
$router = new Router();
$pipeline = new MiddlewarePipeline();
// CSRF (رفع F12 — سند S-24): روی متدهای State-Changing اعتبارسنجی می‌شود؛
// Provider فقط وقتی توکن session موجود باشد null نمی‌دهد. بدون credential محیطی
// (session/cookie فعال)، حمله‌ی CSRF قابل‌استثمار نیست و درخواست عبور می‌کند.
$pipeline->pipe(new Pure\Http\CsrfMiddleware(static function (): ?string {
    if (session_status() !== PHP_SESSION_ACTIVE) { return null; }
    $tok = $_SESSION['_csrf_token'] ?? null;
    return is_string($tok) && $tok !== '' ? $tok : null;
}));
$pipeline->pipe(new Pure\Http\SecurityHeadersMiddleware()); // ۶ هدر خط پایه: CSP/HSTS هم (S-41)
$pipeline->pipe(new Pure\Http\TimingMiddleware());          // زمان پاسخ (P-28)

require __DIR__ . '/../src/routes.php'; // در این فایل $router پر می‌شود

// ---------- ۳) Dispatch ----------
$request = Request::fromGlobals();
$match = $router->match($request->method, $request->path);

$response = match (true) {
    $match === null => Response::json(['error' => 'not_found'], 404),
    $match === 'method_not_allowed' => Response::json(['error' => 'method_not_allowed'], 405),
    default => (function () use ($pipeline, $request, $match): Response {
        [$route, $params] = $match;
        return $pipeline->handle($request, static fn (Request $r): Response => ($route->handler)($r, $params));
    })(),
};

$response->send();
