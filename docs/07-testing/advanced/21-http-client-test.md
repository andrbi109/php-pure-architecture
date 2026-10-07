# T-21 — HTTP Client Test

## 1. هدف (Purpose)
تست منطق شبکه‌ای سرویس (Retry، Backoff، خطاها) بدون هیچ درخواست واقعی: کلاینت HTTP پشت interface انتزاع می‌شود و Fake HTTP Client سناریوهای Timeout و خطای شبکه را صف‌شده اجرا می‌کند. هدف: تست مقاومت شبکه در چند میلی‌ثانیه با قطعیت کامل.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- کلاینت واقعی در `scaffolds/http-client.php` — `Pure\Http\HttpClient` (سند C-06)

## 3. مفهوم (Concept)
`HttpClient` واقعی مستقیماً curl صدا می‌زند؛ تست آن یا به سرور نیاز دارد یا ناپایدار است. راه‌حل: کد دامنه فقط `HttpTransport` را می‌شناسد و در تست، `FakeHttpTransport` پاسخ‌ها و خطاها را از «سناریو» صف‌شده تحویل می‌دهد. با تزریق sleeper، Backoff در تست بی‌اثر می‌شود؛ retry پس از Timeout/خطای شبکه و عدم retry برای خطای HTTP قابل ادعا است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | سرعت | قطعیت | پوشش سناریو |
|---|---|---|---|
| Fake پشت interface | بسیار سریع | کامل | هر سناریوی اسکریپت‌شده |
| سرور localhost واقعی | متوسط | متوسط | شبیه‌سازی TCP وفادارتر |

مقایسه با جایگزین: سرور تست واقعی رفتار TCP را وفادارتر شبیه‌سازی می‌کند اما مدیریت چرخه حیات سرور در تست پیچیدگی اضافه دارد؛ Fake برای تست «منطق تصمیم» سرویس کافی و ترجیح داده می‌شود.

## 5. طراحی (Design)
- `interface HttpTransport` با متد `send` و خروجی `{status, body}`؛ `TransportException` با kind (timeout/network/http).
- `FakeHttpTransport`: صف سناریو + شمارنده `calls` برای ادعای تعداد تلاش.
- `ResilientApiClient`: retry فقط برای timeout/network؛ `sleep` تزریقی در تست بی‌عمل است.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
// tests/testing/T21HttpTransportTest.php — Fake HTTP Transport (سند T-21)
require_once __DIR__ . '/../../scaffolds/test-runner.php';
use Pure\Testing\TestCase;
interface HttpTransport
{
    public function send(string $method, string $url, array $opts = []): array;
}
final class TransportException extends \RuntimeException
{
    public function __construct(public readonly string $kind, string $msg) // timeout|network|http
    { parent::__construct($msg); }
}
/** Fake HTTP Client: سناریوها صف می‌شوند؛ هیچ شبکه‌ای در کار نیست */
final class FakeHttpTransport implements HttpTransport
{
    /** @var list<array{result?: array{status: int, body: string}, throw?: TransportException}> */
    private array $script = [];
    public int $calls = 0;
    public function queueResponse(array $resp): void { $this->script[] = ['result' => $resp]; }
    public function queueTimeout(): void { $this->script[] = ['throw' => new TransportException('timeout', 'curl timeout (fake)')]; }
    public function queueNetworkError(): void { $this->script[] = ['throw' => new TransportException('network', 'dns failure (fake)')]; }
    public function queueHttpStatus(int $code): void { $this->script[] = ['throw' => new TransportException('http', 'HTTP ' . $code . ' (fake)')]; }
    public function send(string $method, string $url, array $opts = []): array
    {
        $this->calls++;
        if ($this->script === []) { throw new TransportException('network', 'no scripted step'); }
        $step = array_shift($this->script);
        if (isset($step['throw'])) { throw $step['throw']; }
        return $step['result'];
    }
}
/** سرویس تحت تست: retry فقط برای timeout/network با Backoff تزریقی */
final class ResilientApiClient
{
    public function __construct(
        private readonly HttpTransport $transport,
        private readonly int $maxAttempts = 3,
        private readonly ?\Closure $sleep = null, // در تولید: usleep
    ) {}
    public function fetch(string $url): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->transport->send('GET', $url);
            } catch (TransportException $e) {
                if ($e->kind === 'http' || $attempt >= $this->maxAttempts) { throw $e; }
                if ($this->sleep !== null) { ($this->sleep)($attempt); }
            }
        }
    }
}
final class ResilientApiClientTest extends TestCase
{
    public function testRetriesAfterTimeoutThenSucceeds(): void
    {
        $t = new FakeHttpTransport();
        $t->queueTimeout(); $t->queueResponse(['status' => 200, 'body' => '{"ok":true}']);
        $client = new ResilientApiClient($t, sleep: static fn () => null);
        $this->assertSame(200, $client->fetch('https://api.example.test/v1/ping')['status']);
        $this->assertSame(2, $t->calls, 'پس از timeout یک retry رخ داده است');
    }
    public function testGivesUpAfterNetworkErrors(): void
    {
        $t = new FakeHttpTransport();
        $t->queueNetworkError(); $t->queueNetworkError(); $t->queueNetworkError();
        $client = new ResilientApiClient($t, maxAttempts: 3, sleep: static fn () => null);
        $this->assertThrows(TransportException::class, fn () => $client->fetch('https://api.example.test'));
        $this->assertSame(3, $t->calls);
    }
    public function testHttpErrorIsNotRetried(): void
    {
        $t = new FakeHttpTransport();
        $t->queueHttpStatus(404);
        $client = new ResilientApiClient($t);
        $this->assertThrows(TransportException::class, fn () => $client->fetch('https://api.example.test/x'));
        $this->assertSame(1, $t->calls);
    }
}
```

## 7. مثال استفاده (Usage)

```bash
bin/php scripts/test-runner.php tests/testing
```

خروجی انتظاری:

```
== ResilientApiClientTest
  PASS testRetriesAfterTimeoutThenSucceeds
  PASS testGivesUpAfterNetworkErrors
  PASS testHttpErrorIsNotRetried
--------------------------------------------------
Tests: 3 | Passed: 3 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- برای استفاده از `Pure\Http\HttpClient` واقعی، Adapter بنویسید که `HttpTransport` را پیاده و به `request()` کلاینت (سند C-06) برساند؛ توجه SSRF (سند S-25).
- Fake ترتیب پاسخ‌ها را صف می‌کند؛ سناریوهای هم‌زمانی واقعی را پوشش نمی‌دهد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ درخواست شبکه واقعی در تست زده نمی‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/book.curl.php
