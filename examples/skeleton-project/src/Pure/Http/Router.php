<?php

declare(strict_types=1);

/**
 * Pure\Http\Router — روتر دستی PHP خالص (سند C-04)
 *
 * الگوهای مسیر:
 *   /users          مسیر ثابت
 *   /users/{id}     پارامتر (بخش واحد)
 *   /files/{path:*} پارامتر چندبخشی (greedy)
 *   /blog/{year:\d{4}}  پارامتر با regex اختصاصی
 */
namespace Pure\Http;

final class Route
{
    public function __construct(
        public readonly string $method,
        public readonly string $pattern,
        public readonly mixed $handler,          // callable یا [class, method]
        public readonly string $name = '',
        /** @var callable[] middlewareهای اختصاصی این مسیر */
        public readonly array $middleware = [],
        public readonly string $regex = '',       // پس از کامپایل
        /** @var string[] نام پارامترهای مسیر */
        public readonly array $paramNames = [],
    ) {}
}

final class Router
{
    /** @var array<string, Route[]> متد => مسیرها */
    private array $routes = [];
    /** @var array<string, Route> نام => Route برای reverse routing */
    private array $named = [];

    public function get(string $pattern, mixed $handler, string $name = '', array $mw = []): Route
    { return $this->map('GET', $pattern, $handler, $name, $mw); }
    public function post(string $p, mixed $h, string $n = '', array $mw = []): Route
    { return $this->map('POST', $p, $h, $n, $mw); }
    public function put(string $p, mixed $h, string $n = '', array $mw = []): Route
    { return $this->map('PUT', $p, $h, $n, $mw); }
    public function patch(string $p, mixed $h, string $n = '', array $mw = []): Route
    { return $this->map('PATCH', $p, $h, $n, $mw); }
    public function delete(string $p, mixed $h, string $n = '', array $mw = []): Route
    { return $this->map('DELETE', $p, $h, $n, $mw); }

    /** گروه: ثبت چند مسیر با prefix مشترک (سند C-04، بخش Design) */
    public function group(string $prefix, callable $registrar, array $mw = []): void
    {
        $registrar(new GroupRegistrar($this, rtrim($prefix, '/'), $mw));
    }

    public function map(string $method, string $pattern, mixed $handler, string $name = '', array $mw = []): Route
    {
        [$regex, $params] = self::compile($pattern);
        $route = new Route($method, $pattern, $handler, $name, $mw, $regex, $params);
        $this->routes[$method][] = $route;
        if ($name !== '') {
            $this->named[$name] = $route;
        }
        return $route;
    }

    /**
     * تطبیق مسیر. خروجی:
     *  - [Route, array<string,string> params] در صورت موفقیت
     *  - null اگر مسیر وجود نداشته باشد (=> 404)
     *  - 'method_not_allowed' اگر مسیر هست ولی متد غلط است (=> 405)
     */
    public function match(string $method, string $path): array|null|string
    {
        // رفع N4: HEAD باید مثل GET رفتار کند مگر مسیر HEAD صریح ثبت شده باشد؛
        // وگرنه HEAD / در نمونه‌ی اسکلت 404 می‌گرفت (RFC 9110 §9.3.2).
        if ($method === 'HEAD' && empty($this->routes['HEAD'])) {
            $method = 'GET';
        }
        $allowed = [];
        foreach ($this->routes as $m => $routes) {
            foreach ($routes as $route) {
                // $matches متغیر بیرونی $m را سایه نمی‌کند (رفع F11)
                if (preg_match($route->regex, $path, $matches)) {
                    if ($m === $method) {
                        $params = [];
                        foreach ($route->paramNames as $i => $name) {
                            $params[$name] = urldecode($matches[$i + 1] ?? '');
                        }
                        return [$route, $params];
                    }
                    $allowed[] = $m;
                }
            }
        }
        return $allowed ? 'method_not_allowed' : null;
    }

    /**
     * متدهای مجاز برای یک مسیر — برای هدر Allow در پاسخ 405 (رفع N4؛ RFC 9110 §15.5.5:
     * پاسخ 405 باید Allow داشته باشد). GET موجود ⇒ HEAD هم ضمناً مجاز است.
     * @return string[]
     */
    public function allowedMethodsFor(string $path): array
    {
        $allowed = [];
        foreach ($this->routes as $m => $routes) {
            foreach ($routes as $route) {
                if (preg_match($route->regex, $path)) { $allowed[] = $m; }
            }
        }
        if (in_array('GET', $allowed, true) && !in_array('HEAD', $allowed, true)) { $allowed[] = 'HEAD'; }
        return $allowed;
    }

    /** Reverse routing: تولید URL از نام مسیر (سند C-36) */
    public function url(string $name, array $params = [], array $query = []): string
    {
        $route = $this->named[$name] ?? throw new \InvalidArgumentException("route not found: {$name}");
        $url = $route->pattern;
        foreach ($params as $k => $v) {
            $url = str_replace("{{$k}}", rawurlencode((string) $v), $url); // پارامتر greedy {*k} هم پوشش داده می‌شود
        }
        return $query ? $url . '?' . http_build_query($query) : $url;
    }

    /** کامپایل الگو به regex امن + استخراج نام پارامترها */
    private static function compile(string $pattern): array
    {
        $params = [];
        $base = ($pattern === '/' || $pattern === '') ? '/' : rtrim($pattern, '/'); // مسیر ریشه نباید خالی شود
        $rx = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)(?::((?:[^{}])+))?\}/',
            function (array $m) use (&$params): string {
                $params[] = $m[1];
                // {id:\d+} => (\d+) ، {id} => ([^/]+) ، {path:*} => (.*)
                $inner = $m[2] ?? '[^/]+';
                $inner = $inner === '*' ? '.*' : $inner;
                return '(' . $inner . ')';
            },
            $base
        );
        return ['#^' . $rx . '$#', $params];
    }
}

/** ثبت‌کننده‌ی گروه با prefix مشترک */
final class GroupRegistrar
{
    public function __construct(
        private readonly Router $router,
        private readonly string $prefix,
        private readonly array $mw,
    ) {}

    public function get(string $pattern, mixed $h, string $name = '', array $mw = []): Route
    { return $this->router->map('GET', $this->prefix . $pattern, $h, $name, [...$this->mw, ...$mw]); }
    public function post(string $pattern, mixed $h, string $name = '', array $mw = []): Route
    { return $this->router->map('POST', $this->prefix . $pattern, $h, $name, [...$this->mw, ...$mw]); }
    public function put(string $pattern, mixed $h, string $name = '', array $mw = []): Route
    { return $this->router->map('PUT', $this->prefix . $pattern, $h, $name, [...$this->mw, ...$mw]); }
    public function delete(string $pattern, mixed $h, string $name = '', array $mw = []): Route
    { return $this->router->map('DELETE', $this->prefix . $pattern, $h, $name, [...$this->mw, ...$mw]); }
}
