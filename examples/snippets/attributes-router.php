<?php

declare(strict_types=1);

/**
 * attributes-router.php — کشف مسیرها با Attribute #[Route] + Reflection (کاملاً خودکفا)
 * اجرا: bin/php examples/snippets/attributes-router.php
 */

#[Attribute(Attribute::TARGET_METHOD)]
final class Route
{
    /** @param list<string> $methods */
    public function __construct(public string $path, public array $methods = ['GET']) {}
}
// دو Action واقعی به سبک ADR (ADR-0007) — هر مسیر یک کلاس Action
final class ListUsersAction
{
    #[Route('/api/users', ['GET'])]
    public function __invoke(array $params = []): array
    { return ['users' => [['id' => 1, 'name' => 'سارا'], ['id' => 2, 'name' => 'رضا']], 'count' => 2]; }
}
final class CreateUserAction
{
    #[Route('/api/users', ['POST'])]
    public function __invoke(array $params = []): array
    { return ['created' => true, 'id' => 3, 'name' => $params['name'] ?? 'بی‌نام']; }
}
// --- کشف مسیرها با ReflectionAttribute (بدون هیچ فریم‌ورک) ---
$routes = [];
foreach ([ListUsersAction::class, CreateUserAction::class] as $class) {
    $ref = new ReflectionClass($class);
    foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        foreach ($method->getAttributes(Route::class) as $attr) {
            $route = $attr->newInstance();          // ساخت Attribute با آرگومان‌های واقعی
            foreach ($route->methods as $verb) {
                $routes["{$verb} {$route->path}"] = [$class, $method->getName()];
            }
        }
    }
}
// --- دمو: dispatch با match ساده ---
$request = ['POST /api/users', ['name' => 'نیما']];
[$class, $method] = match ($request[0]) {
    'GET /api/users'  => $routes['GET /api/users'],
    'POST /api/users' => $routes['POST /api/users'],
    default           => throw new RuntimeException("404 — مسیر ناشناخته: {$request[0]}"),
};
$result = (new $class())->{$method}($request[1]);
echo 'مسیرهای کشف‌شده:', PHP_EOL;
foreach ($routes as $key => $handler) {
    echo "  {$key} → {$handler[0]}::{$handler[1]}", PHP_EOL;
}
echo 'درخواست: ', $request[0], ' | پاسخ: ', json_encode($result, JSON_UNESCAPED_UNICODE), PHP_EOL;

// خروجی نمونه:
// مسیرهای کشف‌شده: GET /api/users → ListUsersAction::__invoke | POST /api/users → CreateUserAction::__invoke
// درخواست: POST /api/users | پاسخ: {"created":true,"id":3,"name":"نیما"}
