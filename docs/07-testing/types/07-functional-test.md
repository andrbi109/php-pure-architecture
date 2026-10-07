# T-07 — Functional / Feature Test

## 1. هدف (Purpose)
تست یک Use Case کامل «درون‌پردازشی» (بدون شبکه): از `Request::create` تا `Response` نهایی؛ شامل تست Routing و تست Middleware در همان چرخه.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01..T-06
- scaffold های `request.php`، `response.php`، `router.php`، `pipeline.php`
- قرارداد فرضی API: `Request::create(string $method, string $uri, array $query = [], array $body = [])`، متدهای `param()`، `parsedBody()`، `header()`، `withHeader()`؛ `new Response(int $status, array $headers, string $body)` با `getStatusCode()/getBody()`؛ `Router::add(string $m, string $path, callable $h)` و `dispatch(Request): Response`؛ `Pipeline::pipe(object $middleware)` و `handle(Request): Response`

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

use Pure\Http\Request;
use Pure\Http\Response;
use Pure\Http\Router;
use Pure\Http\Pipeline;
use Pure\Testing\TestCase;

final class AuthKeyMiddleware
{
    public function __construct(private string $validKey) {}

    public function handle(Request $request, callable $next): Response
    {
        if ($request->header('X-Api-Key') !== $this->validKey) { return new Response(401, [], 'unauthorized'); }
        return $next($request);
    }
}

final class GreetFlowTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
        $this->router->add('GET', '/hello/{name}', static fn (Request $r): Response => new Response(200, [], 'Hello ' . $r->param('name')));
        $this->router->add('POST', '/users', static function (Request $r): Response {
            return array_key_exists('email', $r->parsedBody()) ? new Response(201, [], 'created') : new Response(422, [], 'email required');
        });
    }

    public function testHelloRouteReturns200WithBody(): void
    {
        $response = $this->router->dispatch(Request::create('GET', '/hello/ali'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Hello ali', $response->getBody());
    }

    public function testUnknownRouteReturns404(): void
    {
        $response = $this->router->dispatch(Request::create('GET', '/nope'));
        $this->assertSame(404, $response->getStatusCode());
    }

    public function testPostWithoutEmailIsUnprocessable(): void
    {
        $response = $this->router->dispatch(Request::create('POST', '/users', [], []));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContains('email', $response->getBody());
    }

    public function testMiddlewareBlocksRequestWithoutKey(): void
    {
        $pipeline = (new Pipeline())->pipe(new AuthKeyMiddleware('secret'));
        $response = $pipeline->handle(Request::create('GET', '/hello/ali'));
        $this->assertSame(401, $response->getStatusCode());
    }

    public function testMiddlewarePassesValidRequestToRoute(): void
    {
        $pipeline = (new Pipeline())->pipe(new AuthKeyMiddleware('secret'));
        $request = Request::create('GET', '/hello/ali')->withHeader('X-Api-Key', 'secret');
        $response = $pipeline->handle($request);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Hello ali', $response->getBody());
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
5 passed, 0 failed, 0 skipped
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- اگر امضای scaffold ها (مثلاً نام متد `param`) متفاوت است، فقط نام‌ها را هم‌گام کنید. وب‌سرور، Keep-Alive و Header های وب‌سرور این‌جا دیده نمی‌شوند — سند T-08.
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
