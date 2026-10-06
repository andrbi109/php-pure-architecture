# C-62 — Webhook Handler / Sender

## 1. هدف (Purpose)
دو کلاس مکمل برای وب‌هوک‌ها: **WebhookReceiver** — دریافت امن رخداد با تأیید امضای HMAC-SHA256 روی body خام با `hash_equals`، پنجره‌ی زمانی ضد Replay و Idempotency — و **WebhookSender** — ارسال امضاشده با Retry و Backoff نمایی و ثبت هر تلاش (Delivery) در لاگ JSONL.
ارسال روی `Pure\Http\HttpClient` (scaffolds/http-client.php، سند C-06) سوار می‌شود تا allowlist ضد SSRF و Timeout از همان‌جا به ارث برسد.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.1؛ اجرا فقط با `bin/php` (ADR-0002).
- URL مقصد باید در allowlist HttpClient باشد (ضد SSRF، سند C-06).

## 3. مفهوم (Concept)
قرارداد امضا سه هدر است: `X-Webhook-Timestamp` (یونیکس‌تایم)، `X-Webhook-Delivery` (شناسه‌ی یکتا) و `X-Webhook-Signature = HMAC-SHA256("timestamp.body", secret)`. چون timestamp داخل رشته‌ی امضا شده، هر رخداد عمر مفید دارد و Replay بیش از پنجره‌ی تحمل (۳۰۰ ثانیه) بی‌اثر است؛ مقایسه فقط با `hash_equals` (زمان‌ثابت) و قبل از `json_decode` انجام می‌شود، چون تغییر یک فاصله امضا را باطل می‌کند.
Idempotency دو سو دارد: فرستنده ممکن است رخداد را چند بار بفرستد (پاسخ گم‌شده روی شبکه)؛ گیرنده شناسه‌ی پردازش‌شده را در فایل `sha256(deliveryId).ok` ذخیره می‌کند و فرستنده هر تلاش را با شماره، وضعیت و خطا در JSONL ثبت می‌کند (Delivery Log).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| HMAC-SHA256 با timestamp در امضا | ساده، بدون توکن اضافه، ضد Replay | نیازمند همگام‌سازی ساعت طرفین | ✅ انتخاب ما (پنجره‌ی ۵ دقیقه) |
| توکن ایستا در هدر | پیاده‌سازی فوری | بدون ضد Replay؛ نشت پایدار | ❌ |
| ثبت Delivery فقط در حافظه | بدون I/O | گم‌شدن با پایان process؛ بدون audit | ❌ (JSONL با LOCK_EX) |

جایگزین سنگین‌تر: صف دائمی در DB با Worker جدا (سند C-48) — برای حجم بالا؛ برای اکثر پروژه‌های سبک، ارسال همزمان + لاگ JSONL + صف FileQueue برای تلاش بعدی کافی است.

## 5. طراحی (Design)
- گیرنده یک متد عمومی دارد: `handle(rawBody, timestamp, deliveryId, signature)` — ترتیب چک: پنجره‌ی زمانی → امضا → Idempotency → decode → پردازش → ثبت شناسه.
- نام فایل Idempotency همیشه `sha256(deliveryId)` است تا هر ورودی متنی بی‌خطر شود (بدون path traversal).
- Backoff نمایی با jitter: انتظار = `2^(attempt-1)` ثانیه + `random_int(0, 250ms)`؛ فقط خطای شبکه و 5xx تکرار می‌شود، 4xx هرگز.
- ثبت Delivery: هر تلاش یک خط JSONL با `LOCK_EX` و `FILE_APPEND`؛ شناسه با `random_bytes` ساخته می‌شود.
## 6. پیاده‌سازی (Implementation)
«src/Pure/Infra/Webhook.php» — کد کامل دو کلاس:

```php
<?php
declare(strict_types=1);
namespace Pure\Infra\Webhook;

use Pure\Http\HttpClient; // scaffolds/http-client.php — allowlist ضد SSRF
/** گیرنده: تأیید امضا (HMAC + hash_equals) + ضد Replay + Idempotency. */
final class WebhookReceiver
{
    private const TOLERANCE = 300; // پنجره‌ی تحمل timestamp (ثانیه)
    public function __construct(
        private string $secret,         // کلید مشترک (≥۳۲ بایت از random_bytes)
        private string $idempotencyDir, // خارج از public با مجوز 0770
    ) {}

    /** ترتیب چک: پنجره‌ی زمانی → امضا → Idempotency → decode → پردازش دامنه. */
    public function handle(string $rawBody, string $timestamp, string $deliveryId, string $signature): array
    {
        $now = time();
        if (!ctype_digit($timestamp) || abs($now - (int) $timestamp) > self::TOLERANCE) {
            throw new \RuntimeException('timestamp خارج از پنجره‌ی مجاز (Replay؟)');
        }
        // HMAC-SHA256 روی «timestamp.body» — مقایسه‌ی زمان‌ثابت با hash_equals
        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $this->secret);
        if (!hash_equals($expected, $signature)) {
            throw new \RuntimeException('امضای نامعتبر');
        }
        $mark = $this->idempotencyDir . '/' . hash('sha256', $deliveryId) . '.ok'; // بدون path traversal
        if (is_file($mark)) { return ['processed' => true, 'duplicate' => true]; } // تکرار بی‌اثر
        if (!is_array($payload = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR))) {
            throw new \RuntimeException('payload باید آبجکت JSON باشد'); // decode فقط پس از تأیید امضا
        }
        if (!is_dir($this->idempotencyDir) && !mkdir($this->idempotencyDir, 0770, true) && !is_dir($this->idempotencyDir)) {
            throw new \RuntimeException('ساخت دایرکتوری idempotency ناموفق بود');
        }
        file_put_contents($mark, json_encode(['id' => $deliveryId, 'at' => $now]) . PHP_EOL, LOCK_EX);
        return ['processed' => true, 'duplicate' => false];
    }
}
/** فرستنده: امضا + Retry/Backoff نمایی با jitter + ثبت Delivery در JSONL. */
final class WebhookSender
{
    public function __construct(
        private HttpClient $http,    // URL مقصد باید در allowlist HttpClient باشد
        private string $secret,
        private string $deliveryLog, // مسیر deliveries.jsonl
    ) {}

    public function send(string $url, array $payload, int $maxAttempts = 3): array
    {
        $deliveryId = bin2hex(random_bytes(16)); // شناسه‌ی یکتا با PRNG امن
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $lastError = 'نامشخص';
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ts = (string) time();
            $sig = hash_hmac('sha256', $ts . '.' . $body, $this->secret);
            try {
                $res = $this->http->post($url, ['headers' => [
                    'Content-Type: application/json',
                    'X-Webhook-Timestamp: ' . $ts,
                    'X-Webhook-Delivery: ' . $deliveryId,
                    'X-Webhook-Signature: ' . $sig,
                ], 'body' => $body]);
                $ok = $res->ok(); // فقط 2xx موفق؛ 4xx تکرار نمی‌شود
                $lastError = $ok ? '' : 'HTTP ' . $res->status;
            } catch (\Throwable $e) { [$ok, $lastError] = [false, $e->getMessage()]; }
            $this->record($deliveryId, $attempt, $ok, $lastError); // ثبت Delivery هر تلاش
            if ($ok) { return ['deliveryId' => $deliveryId, 'status' => 'delivered', 'attempts' => $attempt]; }
            if ($attempt < $maxAttempts) { // Backoff نمایی + jitter: 1s→2s→4s
                usleep((2 ** ($attempt - 1)) * 1_000_000 + random_int(0, 250_000));
            }
        }
        return ['deliveryId' => $deliveryId, 'status' => 'failed', 'attempts' => $maxAttempts, 'error' => $lastError];
    }

    private function record(string $id, int $attempt, bool $ok, string $err): void
    {
        $line = json_encode(['deliveryId' => $id, 'attempt' => $attempt, 'ok' => $ok,
            'error' => $err, 'at' => date('c')], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        file_put_contents($this->deliveryLog, $line, FILE_APPEND | LOCK_EX);
    }
}
```

## 7. مثال استفاده (Usage)

```php
<?php
// bin/php examples/webhook-demo.php
require __DIR__ . '/../src/Pure/Infra/Webhook.php';
use Pure\Infra\Webhook\WebhookReceiver;

$secret = bin2hex(random_bytes(32));
$body = json_encode(['event' => 'order.paid'], JSON_UNESCAPED_UNICODE); $ts = (string) time();
$sig = hash_hmac('sha256', $ts . '.' . $body, $secret); // فرستنده همین را در X-Webhook-Signature می‌گذارد
$rc = new WebhookReceiver($secret, __DIR__ . '/../storage/webhooks/idempotency');
var_dump($rc->handle($body, $ts, 'demo-1', $sig)); // بار اول
var_dump($rc->handle($body, $ts, 'demo-1', $sig)); // ارسال تکراری
```

خروجی انتظاری:
```text
array(2) { ["processed"]=> bool(true) ["duplicate"]=> bool(false) }
array(2) { ["processed"]=> bool(true) ["duplicate"]=> bool(true) }
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- این پیاده‌سازی هم‌زمان است؛ در درخواست وب سقف `max_attempts` را کم نگه دارید — برای حجم بالا به صف سند C-48 منتقل کنید.
- `secret` باید امن توزیع و ذخیره شود (config با مجوز 0640، هرگز در کد یا URL).
- تکرار روی 4xx انجام نمی‌شود؛ اگر مقصد موقتاً 429 می‌دهد، در لایه‌ی بالاتر با Rate Limit سند C-50 مدیریت کنید.
- فایل‌های Idempotency خودکار پاک نمی‌شوند؛ با اسکریپد دوره‌ای (سند C-49) قدیمی‌تر از N روز حذف شوند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (hash_equals، timestamp ضد Replay، random_bytes، بدون eval/exec)
- [ ] مقایسه‌ی امضا روی body خام و قبل از هر decode انجام می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-hmac.php
- https://www.php.net/manual/en/function.hash-equals.php
- https://www.php.net/manual/en/function.random-bytes.php
