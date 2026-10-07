# T-08 — HTTP Test

## 1. هدف (Purpose)
تست واقعی HTTP: ارسال درخواست به سرور توسعه‌ی `bin/php -S` با `stream_context_create` و بررسی دقیق Status، Header و Body؛ شامل تست Cookie و Session در دو درخواست متوالی.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01..T-07
- سرور توسعه: `bin/php -S 127.0.0.1:8088 -t public/` (دستی، ترمینال جدا)
- نقاط پایانی فرضی در `public/index.php`: `GET /ping` → `pong`، `GET /cookie` → `Set-Cookie: sid=...`، `GET /session` → شمارنده‌ی `visits` مبتنی بر Session

## 3. مفهوم (Concept)
- این‌جا مرز شبکه واقعاً عبور می‌شود: TCP، Parse هدر و کد وضعیت HTTP همه درگیرند.
- `stream_context_create` گزینه‌های `method/header/content/timeout/ignore_errors` را می‌پذیرد؛ `ignore_errors=true` برای دیدن پاسخ 4xx/5xx ضروری است.
- `$http_response_header` پس از `file_get_contents` پر می‌شود؛ خط اول حاوی `HTTP/1.1 200 OK` است.
- تست Session دو درخواست می‌خواهد: اولین `Set-Cookie` می‌دهد، دومین همان کوکی را بازمی‌فرستد تا state حفظ شود.
- `bin/php -S` **تک‌نخی** است: درخواست‌های موازی یا تست موازی این‌جا معنا ندارد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| ابزار ارسال | وابستگی | کنترل | پیچیدگی |
|---|---|---|---|
| `stream_context_create` (این سند) | صفر | هدر/متد/timeout | کم |
| curl ext | ext-curl | کامل، کوکی‌jar | متوسط |
| fsockopen خام | صفر | کامل ولی دستی | زیاد |

**مقایسه با جایگزین:** curl قوی‌تر است اما ext-curl در برخی نصب‌ها غایب است؛ stream context بخشی از هسته‌ی PHP است و برای Status/Header/Body کاملاً کافی است.

## 5. طراحی (Design)
- متد کمکی `request()` خروجی ساخت‌یافته می‌دهد: `['status', 'headers', 'body']`.
- غیبت سرور → `markTestSkipped` با دستور دقیق راه‌اندازی؛ نه FAIL بی‌دلیل.
- کوکی به‌صورت رشته‌ی خام هدر منتقل می‌شود: `Cookie: sid=...`.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

use Pure\Testing\TestCase;

final class HttpSmokeTest extends TestCase
{
    private const BASE = 'http://127.0.0.1:8088';

    /** @return array{status:int, headers:array<string,string>, body:string} */
    private function request(string $method, string $path, array $headers = [], ?string $content = null): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $content,
            'timeout' => 5.0,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents(self::BASE . $path, false, $context);
        if ($body === false) {
            $this->markTestSkipped('سرور اجرا نیست: bin/php -S 127.0.0.1:8088 -t public/');
        }
        $status = 0;
        $responseHeaders = [];
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/[\d.]+\s+(\d+)#', $line, $m) === 1) { $status = (int) $m[1]; continue; }
            $parts = explode(':', $line, 2);
            $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1] ?? '');
        }
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => (string) $body];
    }

    public function testPingReturnsPong(): void
    {
        $result = $this->request('GET', '/ping');
        $this->assertSame(200, $result['status']);
        $this->assertSame('pong', trim($result['body']));
    }

    public function testCookieEndpointSetsSid(): void
    {
        $result = $this->request('GET', '/cookie');
        $this->assertSame(200, $result['status']);
        $this->assertArrayHasKey('set-cookie', $result['headers']);
        $this->assertStringContains('sid=', $result['headers']['set-cookie']);
    }

    public function testSessionPersistsAcrossTwoRequests(): void
    {
        $first = $this->request('GET', '/session');
        $this->assertSame(200, $first['status']);
        $cookie = 'Cookie: ' . $first['headers']['set-cookie'];
        $second = $this->request('GET', '/session', [$cookie]);
        $this->assertSame(200, $second['status']);
        $this->assertMatchesRegex('/visits[=:]\s*2/i', $second['body']);
    }
}
```

## 7. مثال استفاده (Usage)

```bash
bin/php -S 127.0.0.1:8088 -t public/ &   # ترمینال یا پس‌زمینه
bin/php scripts/test-runner.php tests/ --filter=HttpSmokeTest
```

خروجی انتظاری:

```
PASS  HttpSmokeTest::testPingReturnsPong
PASS  HttpSmokeTest::testCookieEndpointSetsSid
PASS  HttpSmokeTest::testSessionPersistsAcrossTwoRequests

3 passed, 0 failed, 0 skipped
```

اگر سرور روشن نباشد: سه خط `SKIP` با پیام راه‌اندازی و کد خروج `0`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `bin/php -S` تک‌نخی است؛ درخواست هم‌زمان باعث قفل رفتار می‌شود — اجرای ترتیبی الزامی است (متغیر محیطی `PHP_CLI_SERVER_WORKERS` در PHP 8.1+ گزینه‌ی کارگری دارد).
- `stream context` ریدایرکت‌ها را خودکار دنبال می‌کند (max_redirects) — برای تست دقیق Redirect این را صریح کنید.
- تست Session به Session storage واقعی سرور وابسته است؛ cleanup بین اجراها با `session_regenerate_id` سرور یا حذف فایل‌های session.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (بدون curl)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — فقط localhost و timeout کوتاه
- [ ] SKIP شفاف هنگام خاموش بودن سرور + بررسی Status/Header/Body

## 10. منابع و ارجاعات (References)
- stream_context_create — https://www.php.net/manual/en/function.stream-context-create.php
- $http_response_header — https://www.php.net/manual/en/reserved.variables.httpresponseheader.php
- Built-in web server — https://www.php.net/manual/en/features.commandline.webserver.php
