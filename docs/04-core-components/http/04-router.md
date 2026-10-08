# C-04 — Router

## 1. هدف (Purpose)
تطبیق قطعی مسیرهای درخواست به handlerها با پشتیبانی از الگوهای static/param/regex/optional، متدهای HTTP، نام‌گذاری مسیر با reverse routing، گروه‌بندی با prefix، middleware اختصاصی هر مسیر و تشخیص صحیح 404/405 با پارامترهای تایپ‌دار — بدون هیچ وابستگی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- سند C-01 (Front Controller) — Router در گام ۴ bootstrap ثبت و در گام ۶ استفاده می‌شود.
- سند C-02 (Request Object) — ورودی match همیشه `$req->method` و `$req->path` است.
- scaffold: `scaffolds/router.php` (کلاس‌های `Router`، `Route`، `GroupRegistrar`).

## 3. مفهوم (Concept)
Router یک جدول مسیر است: هر مسیر از «متد + الگو + handler» تشکیل می‌شود. الگوها یک‌بار در زمان ثبت به regex امن کامپایل می‌شوند و پارامترهایشان استخراج می‌گردد:
- `/users` مسیر ثابت؛ `/users/{id}` پارامتر تک‌بخشی (پیش‌فرض `[^/]+`)؛ `/blog/{year:\d{4}}` پارامتر با regex اختصاصی (تایپ‌دار در سطح مسیر)؛ `/files/{path:*}` پارامتر چندبخشی greedy (`.*`).
- Reverse routing (`url()`) از نام مسیر URL می‌سازد تا در viewها هاردکد نکنید. نتیجه‌ی `match()` سه‌حالته است: جفت `[Route, params]`، یا `null` برای 404، یا رشته‌ی `method_not_allowed` برای 405.
- **HEAD (رفع N4)**: وقتی مسیر HEAD صریح ثبت نشده، درخواست HEAD مثل GET تطبیق داده می‌شود (بدنه در `Response::send()` حذف می‌شود — RFC 9110 §9.3.2)؛ و `allowedMethodsFor($path)` فهرست متدهای مجاز را می‌سازد تا پاسخ 405 هدر `Allow` داشته باشد (RFC 9110 §15.5.5).

## 4. تحلیل گزینه‌ها (Trade-offs)

| رویکرد | مثال الگو | سرعت تطبیق | قابلیت بازخوانی | جمع‌بندی |
|---|---|---|---|---|
| static جدول‌محور | `/about` | O(n) ساده | عالی | پایه |
| param ساده | `/users/{id}` | regex سبک | خوب | روزمره |
| param با regex | `/blog/{year:\d{4}}` | regex متوسط | عالی (تایپ در مسیر) | توصیه‌شده برای اعتبارسنجی زودهنگام |
| greedy | `/files/{path:*}` | regex باز | باید محدود شود | فقط برای catch-all |

مقایسه با جایگزین: توصیه‌ی عملی — هرجا می‌توانید، از regex اختصاصی (`{id:\d+}`) به‌جای `{id}` خالی استفاده کنید تا اعتبارسنجی زودهنگام انجام شود و در handler فقط Prepared Statement بنویسید، نه castهای پراکنده.

## 5. طراحی (Design)

```text
Router
  get/post/put/patch/delete(pattern, handler, name?, mw?) → Route
  map(method, ...)             → ثبت + کامپایل یک‌بار
  group(prefix, registrar, mw?) → GroupRegistrar با prefix و MW مشترک
  match(method, path)          → [Route,params] | 'method_not_allowed' | null
  url(name, params?, query?)   → reverse routing با rawurlencode
Route(readonly): method, pattern, handler, name, middleware, regex, paramNames
```

تصمیمات:
- تفکیک مسیرها بر اساس متد (`routes[GET][...]`) — تطبیق سریع‌تر و تولید 405 دقیق با جمع‌آوری متدهای مجاز.
- پارامترها پس از تطبیق با `urldecode` باز می‌شوند؛ الگوها `rtrim('/')` می‌شوند تا `/users` و `/users/` یکی باشند و query string هرگز بخشی از الگو نیست.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// src/routes.php — تعریف مسیرها (در Front Controller require می‌شود)
use Pure\Http\Router; use Pure\Http\Request; use Pure\Http\Response;
return function (Router $r): void {
    // مسیر ثابت + نام‌گذاری برای reverse routing — escape امن با htmlspecialchars
    $r->get('/about', fn (Request $req): Response => Response::html(
        '<p>' . htmlspecialchars($req->query['lang'] ?? 'fa', ENT_QUOTES, 'UTF-8') . '</p>'
    ), 'about');
    // پارامتر با regex اختصاصی — اعتبارسنجی زودهنگام + مسیر optional
    $r->get('/users/{id:\d+}', fn (Request $_, string $id): Response
        => Response::json(['user_id' => (int) $id]), 'user.show');
    $r->get('/blog[/{year:\d{4}}]', fn (Request $_, ?string $y = null): Response
        => Response::json(['year' => $y]));
    // گروه با prefix + middleware مشترک (فقط مسیرهای این گروه)
    $r->group('/api', function (Pure\Http\GroupRegistrar $g): void {
        $g->get('/items', fn (): Response => Response::json(['items' => []]), 'api.items');
        $g->post('/items', fn (Request $req): Response => Response::json($req->json() ?? [], 201));
    });
    // fallback catch-all — همیشه آخر ثبت می‌شود
    $r->get('/files/{path:*}', fn (string $path): Response => Response::text('path=' . $path));
};
```

```php
<?php
// هسته‌ی تطبیق (خلاصه‌ی scaffold) — الگوریتم و 405
declare(strict_types=1);
namespace Pure\Http;
final class Router
{
    /** @var array<string, Route[]> */ private array $routes = [];
    /** @var array<string, Route> */ private array $named = [];
    public function map(string $method, string $pattern, mixed $handler, string $name = '', array $mw = []): Route
    {
        [$regex, $params] = self::compile($pattern);
        $route = new Route($method, $pattern, $handler, $name, $mw, $regex, $params);
        $this->routes[$method][] = $route;
        if ($name !== '') { $this->named[$name] = $route; }
        return $route;
    }
    public function match(string $method, string $path): array|null|string
    {
        $allowed = [];
        foreach ($this->routes as $m => $routes) {
            foreach ($routes as $route) {
                if (preg_match($route->regex, $path, $m2)) {
                    if ($m === $method) {
                        $params = [];
                        foreach ($route->paramNames as $i => $name) {
                            $params[$name] = urldecode($m2[$i + 1] ?? '');
                        }
                        return [$route, $params];
                    }
                    $allowed[] = $m; // مسیر هست ولی متد غلط
                }
            }
        }
        return $allowed ? 'method_not_allowed' : null;
    }
    /** تولید URL از نام مسیر با urlencoded پارامترها */
    public function url(string $name, array $params = [], array $query = []): string
    {
        $route = $this->named[$name] ?? throw new \InvalidArgumentException("route not found: {$name}");
        $url = $route->pattern;
        foreach ($params as $k => $v) { $url = str_replace("{{$k}}", rawurlencode((string) $v), $url); }
        return $query ? $url . '?' . http_build_query($query) : $url;
    }
}
```

## 7. مثال استفاده (Usage)

```bash
bin/php -r '
require "scaffolds/router.php";
$router = new Pure\Http\Router();
$router->get("/users/{id:\d+}", fn(string $id) => Pure\Http\Response::text("user $id"), "user.show");
var_dump($router->match("GET", "/users/42"));
var_dump($router->match("POST", "/users/42"));   // 405
var_dump($router->match("GET", "/users/x"));     // 404
var_dump($router->match("HEAD", "/users/42"));   // مثل GET تطبیق می‌شود (رفع N4)
print_r($router->allowedMethodsFor("/users/42")); // ['GET','HEAD'] — برای هدر Allow در 405
var_dump($router->url("user.show", ["id" => 7], ["tab" => "posts"]));
'
```

خروجی انتظاری:
```text
array(2) { [0]=> object(Pure\Http\Route)#2 (7) {...} [1]=> array(1) { ["id"]=> string(2) "42" } }
string(18) "method_not_allowed"
NULL
array(2) { [0]=> object(Pure\Http\Route)#2 (7) {...} [1]=> array(1) { ["id"]=> string(2) "42" } }   // HEAD مثل GET
array(2) { [0]=> string(3) "GET" [1]=> string(4) "HEAD" }
string(22) "/users/7?tab=posts"
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پارامترهای مسیر هرگز برای SQL امن نیستند؛ اتصال به پایگاه‌داده فقط با Prepared Statement (`scaffolds/pdo-factory.php`).
- الگوی greedy `{path:*}` می‌تواند regex باز داشته باشد؛ محدودیت طول مسیر را در سرور اعمال کنید و ترتیب ثبت را رعایت کنید (static قبل از catch-all).
- `url()` فقط جای‌گذاری رشته‌ای الگو را پوشش می‌دهد؛ برای مسیرهای optional باید پارامتر را نیز در `params` بدهید یا از الگوی `[...]` خارج کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] 404 و 405 از هم تفکیک شده‌اند و پارامترها همیشه urldecode می‌شوند
- [ ] HEAD مثل GET تطبیق می‌شود و 405 با هدر Allow پاسخ می‌دهد (رفع N4)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.preg-match.php
- https://www.php.net/manual/en/function.rawurlencode.php
- https://www.php.net/manual/en/function.http-build-query.php
