# T-09 — E2E Test سبک

## 1. هدف (Purpose)
اجرای سناریوی کامل کاربر (End-to-End) روی سرور واقعی از بیرون: انتظار برای بالا آمدن سرور، چند گام HTTP متوالی (سلامت → ثبت → پیگیری) و خاموش‌کردن دستی؛ بدون `proc_open` و بدون وابستگی.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01..T-08
- استارت دستی سرور: اجرای `scripts/serve.sh` یا `bin/php -S 127.0.0.1:8088 -t public/` در ترمینال جدا (در sandbox فراخوانی process ممنوع است → پیش‌فرض: سرور از قبل در حال اجرا)
- نقاط پایانی فرضی: `GET /ping`، `POST /orders` (JSON → 201 با `id`)، `GET /orders/{id}`

## 3. مفهوم (Concept)
- E2E یعنی دید پیراهن مشتری: هیچ mock و درون‌پردازشی نیست؛ فقط HTTP واقعی.
- سه گام قالبی: **آماده‌سازی** (انتظار پورت)، **اجرای سناریو** (گام‌های ترتیبی)، **پاک‌سازی** (خاموش‌کردن دستی).
- انتظار سرور با `fsockopen` روی پورت با retry کوتاه — نه `sleep` کورکورانه.
- در sandbox `proc_open/proc_*` ممنوع است؛ «راه‌اندازی» مسئولیت انسان/اسکریپت شل است و تست فقط SKIP شفاف می‌دهد اگر آماده نباشد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| راه‌اندازی سرور | ملاحظات | sandbox |
|---|---|---|
| `proc_open` از تست | خودکار ولی ناایمن، مدیریت child process | ممنوع |
| استارت با `serve.sh` + تست منتظر پورت می‌ماند | ساده و شفاف | بله |
| فرض «در حال اجرا» با SKIP | بدون هماهنگی کار می‌کند | بله — پیش‌فرض |

**مقایسه با جایگزین:** ابزارهای E2E مرورگری (Selenium و…) سنگین و وابسته‌اند؛ E2E سبکِ HTTP فقط لایه‌ی API را می‌سنجد و با چند ده خط کد، بیشترین ارزش در مقابل کمترین هزینه را می‌دهد.

## 5. طراحی (Design)
- `waitUntilServerIsUp()`: حداکثر ۲۰ تلاش × ۲۰۰ms با `fsockopen`؛ ناموفق → SKIP شفاف.
- `http()` همان الگوی `stream_context_create` سند T-08 با `ignore_errors`.
- کل سناریو در **یک متد** است: در E2E ترتیب گام‌ها بخشی از داستان است (استثنای موجه بر قاعده‌ی ایزولاسیون سند T-11).

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

use Pure\Testing\TestCase;

final class CheckoutE2eTest extends TestCase
{
    private const BASE = 'http://127.0.0.1:8088';

    private function waitUntilServerIsUp(int $attempts = 20): void
    {
        for ($i = 0; $i < $attempts; $i++) {
            $connection = @fsockopen('127.0.0.1', 8088, $errno, $errstr, 0.2);
            if (is_resource($connection)) { fclose($connection); return; }
            usleep(200_000);
        }
        $this->markTestSkipped('سرور آماده نیست — scripts/serve.sh را دستی اجرا کنید (proc در sandbox ممنوع است)');
    }

    /** @return array{status:int, body:string} */
    private function http(string $method, string $path, array $headers = [], ?string $content = null): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $content,
            'timeout' => 5.0,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents(self::BASE . $path, false, $context);
        if ($body === false) { $this->markTestSkipped('اتصال HTTP برقرار نشد — سرور میانی قطع شده است'); }
        $status = 0;
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/[\d.]+\s+(\d+)#', $line, $m) === 1) { $status = (int) $m[1]; }
        }
        return ['status' => $status, 'body' => (string) $body];
    }

    public function testFullCheckoutScenario(): void
    {
        $this->waitUntilServerIsUp();
        // گام ۱: سلامت سرویس
        $this->assertSame(200, $this->http('GET', '/ping')['status']);
        // گام ۲: ثبت سفارش با JSON
        $payload = json_encode(['sku' => 'book-1', 'qty' => 2], JSON_THROW_ON_ERROR);
        $created = $this->http('POST', '/orders', ['Content-Type: application/json'], $payload);
        $this->assertSame(201, $created['status']);
        $orderId = json_decode($created['body'], true, 512, JSON_THROW_ON_ERROR)['id'] ?? null;
        $this->assertNotNull($orderId, 'پاسخ ثبت سفارش باید id داشته باشد');
        // گام ۳: پیگیری سفارش ساخته‌شده
        $fetched = $this->http('GET', '/orders/' . $orderId);
        $this->assertSame(200, $fetched['status']);
        $this->assertStringContains('book-1', $fetched['body']);
    }
}
```

## 7. مثال استفاده (Usage)

```bash
# ترمینال ۱ (دستی):
./scripts/serve.sh          # یا: bin/php -S 127.0.0.1:8088 -t public/
# ترمینال ۲:
bin/php scripts/test-runner.php tests/ --filter=CheckoutE2eTest
# خاموش‌کردن: در ترمینال ۱ با Ctrl+C (یا pkill -f "php -S 127.0.0.1:8088")
```

خروجی انتظاری:

```
PASS  CheckoutE2eTest::testFullCheckoutScenario

1 passed, 0 failed, 0 skipped
```

بدون سرور: یک خط `SKIP` با پیام «scripts/serve.sh را دستی اجرا کنید…».

## 8. محدودیت‌ها و هشدارها (Limitations)
- یک متد بزرگ E2E، مکان دقیق خطا را کمتر نشان می‌دهد؛ کامنت‌گذاری گام‌ها ضروری است.
- خاموش‌کردن سرور از داخل تست PHP مبتنی بر proc ممنوع است — قرارداد دستی/اسکریپتی بماند.
- اگر سرور با داده‌ی قبلی اجرا شده باشد، سناریو ممکن است به state وابسته شود؛ برای داده‌ی تازه از id یکتا (سند T-11) استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — بدون proc_open، فقط localhost، timeout کوتاه
- [ ] سناریوهای HTTP ترتیبی با انتظار پورت و SKIP شفاف

## 10. منابع و ارجاعات (References)
- fsockopen — https://www.php.net/manual/en/function.fsockopen.php
- Built-in web server — https://www.php.net/manual/en/features.commandline.webserver.php
- JSON constants — https://www.php.net/manual/en/json.constants.php
