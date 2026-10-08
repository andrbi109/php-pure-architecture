<?php

declare(strict_types=1);

/**
 * templates/front-controller-template.php — قالب Front Controller (سند C-01)
 * کپی در public/index.php — تنها نقطه‌ی ورود HTTP.
 */

require __DIR__ . '/../src/autoload.php';

use Pure\Core\Config;
use Pure\Core\ErrorHandler;
use Pure\Http\Request;
use Pure\Http\Response;
use Pure\Http\Router;

// ---------- ۱) ترتیب بارگذاری: autoloader → error handler → config ----------
ErrorHandler::register(
    debug: false, // در production false؛ در dev true
    logFile: __DIR__ . '/../var/log/error.log',
);

$config = (new Config())
    ->loadEnv(__DIR__ . '/../.env')
    ->load(__DIR__ . '/../config/config.php');

// پیش‌فرض امن: اگر env ست نشده بود production فرض می‌شود (سند S-52)
$appEnv = (string) $config->get('app.env', 'production');
if ($appEnv === 'production') {
    ini_set('display_errors', '0');
    ini_set('expose_php', '0');
}

// ---------- ۲) Router + Middleware ----------
$router = new Router();
$pipeline = new Pure\Http\MiddlewarePipeline();
$pipeline->pipe(new Pure\Http\SecurityHeadersMiddleware()); // هدرهای امنیتی روی همه‌ی پاسخ‌ها

require __DIR__ . '/../src/routes.php'; // ثبت مسیرها در $router

// ---------- ۳) Dispatch ----------
$request = Request::fromGlobals();
$match = $router->match($request->method, $request->path);

$response = match (true) {
    $match === null => Response::json(['error' => 'not_found'], 404),
    $match === 'method_not_allowed' => Response::json(['error' => 'method_not_allowed'], 405)
        ->withHeader('Allow', 'GET, POST'),
    default => (function () use ($router, $pipeline, $request, $match): Response {
        [$route, $params] = $match;
        // handler => Response از نوع (Request, array): Response
        return $pipeline->handle($request, static fn (Request $r): Response => ($route->handler)($r, $params));
    })(),
};

$response->send();
