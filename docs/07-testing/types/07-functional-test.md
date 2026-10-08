# T-07 — Functional / Feature Test

## 1. هدف (Purpose)
تست یک Use Case کامل «درون‌پردازشی» (بدون شبکه): از `Request::create` تا `Response` نهایی؛ شامل تست Routing و تست Middleware در همان چرخه.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01..T-06
- scaffold های `request.php`، `response.php`، `router.php`، `pipeline.php`
- قرارداد API واقعی scaffolds (رفع M2-class — نقد v1.3.0؛ قرارداد «فرضی» قبلی توهم API بود): `Request::create(string $method, string $path, array $options = [])` با کلیدهای `query/post/files/cookies/headers/body/ip/https`، متدهای `header()/queryStr()/postStr()` و پراپرتی‌های readonly `method/path/query/post` (Request تغییرناپذیر است — `withHeader` وجود ندارد، هدرها از options می‌آیند)؛ `new Response(int $status = 200, array $headers = [], string $body = '')` و سازنده‌های `text()/json()/empty()` با دسترسی‌های `status()/body()` (نه `getStatusCode/getBody`)؛ `Router::get(string $pattern, mixed $handler): Route` و `match(string $method, string $path): array|null|string` — سه‌حالته: `[$route, $params]` یا null یا `'method_not_allowed'` (متد `dispatch` وجود ندارد)؛ `MiddlewarePipeline::pipe(mixed $mw): self` و `handle(Request, callable $handler): Response` با قرارداد Middleware یعنی `handle(Request, callable $next): Response`

## 3. مفهوم (Concept)
- Functional Test کل «قطعه‌ی کار» را می‌سنجد اما هنوز in-process است: هیچ درخواست شبکه‌ای وجود ندارد.
- `Request::create` به‌جای `$_SERVER` درخواست مصنوعی deterministic می‌سازد؛ Router مسیرهای پارامتری (`/hello/{name}`) را به handler نگاشت می‌کند و Route ناشناس باید 404 بدهد.
- Middleware روی Pipeline زنجیر می‌شود و می‌تواند بدون رسیدن به handler پاسخ بدهد (مثلاً 401).

## 4. تحلیل گزینه‌ها (Trade-offs)

| رویکرد | شبکه | سرعت | خطاهای قابل کشف |
|---|---|---|---|
| Functional in-process (این سند) | خیر | بسیار سریع | منطق Route/Middleware/Controller |
| HTTP واقعی (سند T-08) | بله | کندتر | وب‌سرور، Header، encoding |
| Unit از Controller تنها | خیر | سریع | نقص نگاشت Route را نمی‌بیند |

**مقایسه با جایگزین:** تست HTTP واقعی stack کامل را می‌سنجد ولی کند است و به سرور در حال اجرا نیاز دارد؛ Functional لایه‌ی وب‌سرور را حذف می‌کند تا نقص منطقی سریع‌تر پیدا شود — ترکیب هر دو، پوشش مطلوب است.

## 5. طراحی (Design)
- یک `Router` تازه در `setUp` برای هر تست — بدون state مشترک.
- handler ها به‌صورت closure با امضای `Request → Response`.
- Middleware نمونه `AuthKeyMiddleware`: کلید هدر `X-Api-Key` را می‌سنجد؛ ناموفق → 401 بدون صدا زدن `$next`.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

use Pure\Http\MiddlewarePipeline;
use Pure\Http\Request;
use Pure\Http\Response;
use Pure\Http\Router;
use Pure\Testing\TestCase;

final class AuthKeyMiddleware
{
    public function __construct(private string $validKey) {}

    // قرارداد واقعی Middleware scaffold pipeline.php: handle(Request, callable $next): Response
    public function handle(Request $request, callable $next): Response
    {
        if ($request->header('X-Api-Key') !== $this->validKey) { return Response::text('unauthorized', 401); }
        return $next($request);
    }
}

final class GreetFlowTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
        // API واقعی Router: get() با الگوی پارامتری؛ امضای handler واقعی: (Request, array $params)
        $this->router->get('/hello/{name}', static fn (Request $r, array $p): Response => Response::text('Hello ' . (string) $p['name']));
        $this->router->post('/users', static fn (Request $r, array $p): Response => $r->postStr('email') !== ''
            ? Response::text('created', 201)
            : Response::text('email required', 422));
    }

    /** dispatch واقعی = match سه‌حالته + فراخوانی handler — همان کاری که Front Controller می‌کند (سند C-01) */
    private function dispatch(Request $request): Response
    {
        $match = $this->router->match($request->method, $request->path);
        if ($match === null) { return Response::empty(404); }
        if ($match === 'method_not_allowed') { return Response::empty(405); }
        [$route, $params] = $match;
        return ($route->handler)($request, $params);
    }

    public function testHelloRouteReturns200WithBody(): void
    {
        $response = $this->dispatch(Request::create('GET', '/hello/ali'));
        $this->assertSame(200, $response->status());
        $this->assertSame('Hello ali', $response->body());
    }

    public function testUnknownRouteReturns404(): void
    {
        $response = $this->dispatch(Request::create('GET', '/nope'));
        $this->assertSame(404, $response->status());
    }

    public function testPostWithoutEmailIsUnprocessable(): void
    {
        // body مصنوعی از options سازنده می‌آید (Request::create با کلید post)
        $response = $this->dispatch(Request::create('POST', '/users', ['post' => []]));
        $this->assertSame(422, $response->status());
        $this->assertSame('email required', $response->body());
    }

    public function testMiddlewareBlocksRequestWithoutKey(): void
    {
        $pipeline = (new MiddlewarePipeline())->pipe(new AuthKeyMiddleware('secret'));
        $response = $pipeline->handle(
            Request::create('GET', '/hello/ali'),
            static fn (Request $r): Response => Response::text('Hello ali'),
        );
        $this->assertSame(401, $response->status());
        $this->assertSame('unauthorized', $response->body());
    }

    public function testMiddlewarePassesValidRequestToRoute(): void
    {
        $pipeline = (new MiddlewarePipeline())->pipe(new AuthKeyMiddleware('secret'));
        // Request تغییرناپذیر است (readonly) — هدرها از options سازنده می‌آیند، نه متد withHeader
        $request = Request::create('GET', '/hello/ali', ['headers' => ['X-Api-Key' => 'secret']]);
        $response = $pipeline->handle($request, static fn (Request $r): Response => Response::text('Hello ali'));
        $this->assertSame(200, $response->status());
        $this->assertSame('Hello ali', $response->body());
    }
}
```

## 7. مثال استفاده (Usage)

اجرا:

```bash
bin/php scripts/test-runner.php tests/ --filter=GreetFlowTest
```

خروجی انتظاری:

```
PASS  GreetFlowTest::testHelloRouteReturns200WithBody
PASS  GreetFlowTest::testUnknownRouteReturns404
PASS  GreetFlowTest::testPostWithoutEmailIsUnprocessable
PASS  GreetFlowTest::testMiddlewareBlocksRequestWithoutKey
PASS  GreetFlowTest::testMiddlewarePassesValidRequestToRoute
Tests: 5 | Passed: 5 | Failed: 0 | Skipped: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- همه‌ی امضاها مستقیماً از scaffolds/ آمده‌اند (رفع M2-class)؛ اگر scaffold را ویرایش می‌کنید، این سند را هم هم‌گام کنید. وب‌سرور، Keep-Alive و Header های وب‌سرور این‌جا دیده نمی‌شوند — سند T-08.
- هدرهای پارامتری مسیر باید با Regex پشتیبانی شوند؛ وگرنه dispatch از `/nope` به‌جای 404 استثنا می‌دهد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — بدون socket و بدون ورودی واقعی کاربر
- [ ] پوشش مسیر موفق، مسیر خطا (404/422) و زنجیره‌ی Middleware

## 10. منابع و ارجاعات (References)
- Callable — https://www.php.net/manual/en/language.types.callable.php
- preg_match — https://www.php.net/manual/en/function.preg-match.php
- Arrow Functions — https://www.php.net/manual/en/functions.arrow.php
