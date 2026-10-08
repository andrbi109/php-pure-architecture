# PT-02 — الگوهای یکپارچه‌سازی و انطباق

## 1. هدف (Purpose)
این سند الگوهای مرزی «سیستم ما ↔ سیستم بیرونی» را مستند می‌کند: Adapter و لایه‌ی ضدفساد (Anti-corruption Layer) برای مهار مدل vendor، Service Stub/Fake Gateway برای تست بدون شبکه، Retry با Backoff و Circuit Breaker روی `scaffolds/http-client.php`، و Timeout + Idempotency Key برای ایمنی عملیات نوشتن. هدف: خرابی بیرونی به دامنه نشت نکند و تست‌ها به شبکه وابسته نباشند.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 به‌صورت `bin/php` و اکستنشن curl (`bin/php -m`).
- `scaffolds/http-client.php` — `Pure\Http\HttpClient` با timeout و fallback stream (سند C-06؛ هشدار SSRF سند S-25)؛ الگوی Adapter پایه: PT-01 §6.7.

## 3. مفهوم (Concept)
مرز یکپارچه‌سازی جایی است که «قرارداد ما» با «قرارداد بیرونی» تفاوت دارد. Adapter این دو را می‌دوزد و Anti-corruption Layer (ACL) فراتر می‌رود: مدل بیرونی (کلیدهای ناهماهنگ، واحدهای متفاوت، منطق vendor) فقط در یک کلاس ترجمه می‌شود و هیچ‌جای دامنه خبری از آن نیست — اگر vendor عوض شود، فقط Adapter می‌شکند.

سمت اعتمادپذیری سه تکنیک مکمل داریم: Retry با Backoff نمایی برای خطاهای گذرا، Circuit Breaker برای fail-fast وقتی سرویس بیرونی سقوط کرده، و Idempotency Key برای اینکه تکرار ناخواسته‌ی عملیات نوشتن دوبار اجرا نشود. Timeout هم همیشه صریح تعریف می‌شود — در `HttpClient` این مخزن در دو سطح جدا (`CONNECTTIMEOUT` و `TIMEOUT`) تا هیچ درخواستی معلق نماند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| تکنیک | مسئله‌ای که حل می‌کند | اگر نباشد چه می‌شود | هزینه/دام |
|---|---|---|---|
| Adapter + ACL | نشت مدل vendor به دامنه | تغییر vendor = تغییر سراسری | یک کلاس ترجمه بیشتر |
| Service Stub/Fake | تست بدون شبکه و هزینه | تست‌های شکننده و آهسته | Fake باید قرارداد واقعی را حفظ کند |
| Retry + Backoff | خطاهای گذرای شبکه/۵xx | شکست کل عملیات برای خطای موقت | اجرای دوباره‌ی نوشتن → §6.4 |
| Circuit Breaker | fail-fast در سقوط بیرونی | هدر رفتن timeout در هر درخواست | حالت نیمه‌باز باید دقیق باشد |
| Timeout صریح | درخواست هرگز معلق نمی‌ماند | workerهای FPM قفل می‌شوند | عدد خیلی کم = شکست کاذب |
| Idempotency Key | تکرار عملیات بی‌خطر | دوبار پرداخت در retry | گیرنده باید کلید را ذخیره کند |

مقایسه با جایگزین کل: کتابخانه‌های resilience معادلِ آماده دارند اما وابستگی می‌آورند؛ نسخه‌ی ما ~۵۰ خط روی `HttpClient` مخزن با همان مکانیک (backoff نمایی، آستانه‌ی شکست، cooldown نیمه‌باز) است.

## 5. طراحی (Design)
```
دامنه (Product / PaymentGateway interface)
        ▲                                     ← قرارداد داخلی، بدون اثر بیرونی
SupplierAdapter ──► ResilientClient ──► HttpClient (C-06) ──► شبکه
      ACL                │ Retry×3 + Backoff       Timeout صریح
                         │ CircuitBreaker (threshold=3, cooldown=5s)
FakeGateway ── تست‌ها ───┘    Idempotency-Key روی هر نوشتن
```
تصمیم‌ها: (۱) دامنه فقط interface را می‌بیند؛ پیاده‌سازی واقعی/تستی در Boot سیم می‌شود (Port/Adapter — سند A-04). (۲) Retry پیش‌فرض فقط برای عملیات idempotent؛ POST فقط با Idempotency Key. (۳) Circuit Breaker per-client نگه داشته می‌شود نه global. (۴) خروجی Adapter همیشه Value Object دامنه است، نه آرایه‌ی خام vendor.

## 6. پیاده‌سازی (Implementation)

### 6.1) ResilientClient — Retry + Backoff + Circuit Breaker (کد کامل)
```php
<?php declare(strict_types=1);
/** ResilientClient — Retry با Backoff + Circuit Breaker ساده روی scaffolds/http-client.php */
require __DIR__ . '/http-client.php';            // Pure\Http\HttpClient + HttpResponse
final class ResilientClient
{
    private int $failures = 0;                    // شمارش شکست‌های متوالی
    private float $openedAt = 0.0;                // لحظه‌ی باز شدن مدار
    public function __construct(
        private readonly Pure\Http\HttpClient $http = new Pure\Http\HttpClient(timeoutSeconds: 5, retries: 0),
        private readonly int $threshold = 3,      // ۳ شکست متوالی → مدار باز
        private readonly float $cooldown = 5.0,   // پس از ۵ ثانیه → نیمه‌باز
    ) {}
    public function getJson(string $url): array {
        return $this->send(fn (): Pure\Http\HttpResponse => $this->http->get($url));
    }
    /** نوشتن بیرونی — همیشه با Idempotency-Key (§6.4) */
    public function postJson(string $url, array $payload, string $idempotencyKey): array {
        return $this->send(fn (): Pure\Http\HttpResponse => $this->http->request('POST', $url, [
            'json' => $payload,
            'headers' => ["Idempotency-Key: {$idempotencyKey}"],
        ]));
    }
    /** هسته‌ی تاب‌آوری: ۳ تلاش با backoff نمایی + شمارش شکست برای مدار */
    private function send(\Closure $op): array {
        if ($this->isOpen()) { throw new \RuntimeException('circuit open — fail fast'); }
        $attempt = 0; $last = null;
        while ($attempt <= 2) {
            try {
                $resp = $op();
                if (!$resp->ok()) { throw new \RuntimeException("HTTP {$resp->status}"); }
                $this->failures = 0;              // موفقیت → مدار بسته می‌ماند
                return $resp->json();
            } catch (\Throwable $e) {
                $last = $e; $attempt++;
                if ($attempt <= 2) { usleep((int) (100_000 * (2 ** ($attempt - 1)))); } // 100ms → 200ms
            }
        }
        $this->recordFailure();
        throw new \RuntimeException('after retries: ' . ($last?->getMessage() ?? 'unknown'), 0, $last);
    }
    private function isOpen(): bool {
        if ($this->failures < $this->threshold) { return false; }
        if (hrtime(true) / 1e9 - $this->openedAt < $this->cooldown) { return true; }  // باز
        $this->failures = $this->threshold - 1;   // نیمه‌باز: یک فرصت آزمایشی
        return false;
    }
    private function recordFailure(): void {
        if (++$this->failures === $this->threshold) { $this->openedAt = hrtime(true) / 1e9; }
    }
}
```

### 6.2) Adapter + Anti-corruption Layer
```php
<?php declare(strict_types=1);
/** ACL: مدل vendor (کلیدهای name_k/price_t، واحد تومان) فقط اینجا ترجمه می‌شود */
final class Product {   // Value Object دامنه — هیچ اثری از vendor ندارد
    public function __construct(
        public readonly string $sku,
        public readonly string $title,
        public readonly int $priceCents,
    ) {}
}
final class SupplierAdapter {
    public function __construct(private readonly ResilientClient $client, private readonly string $baseUrl) {}
    public function findProduct(string $sku): Product {              // تنها نقطه‌ی ترجمه
        $raw = $this->client->getJson($this->baseUrl . '/items/' . rawurlencode($sku));
        return new Product(
            sku: $sku,
            title: trim((string) ($raw['name_k'] ?? '')),            // کلید vendor
            priceCents: (int) round(((float) ($raw['price_t'] ?? 0)) * 100), // تومان → cents
        );
    }
}
```

### 6.3) Service Stub / Fake Gateway برای تست
```php
<?php declare(strict_types=1);
/** قرارداد مشترک — تولید و تست از این مرز عبور می‌کنند */
interface PaymentGateway { public function charge(string $orderId, int $amountCents): array; }

final class HttpGateway implements PaymentGateway {              // پیاده‌سازی واقعی
    public function __construct(private readonly ResilientClient $client, private readonly string $baseUrl) {}
    public function charge(string $orderId, int $amountCents): array {
        return $this->client->postJson("{$this->baseUrl}/charge",
            ['order' => $orderId, 'amount' => $amountCents], 'charge:' . $orderId); // §6.4
    }
}
final class FakeGateway implements PaymentGateway {              // Service Stub — بدون شبکه
    public array $calls = [];
    public function charge(string $orderId, int $amountCents): array {
        return $this->calls['charge:' . $orderId] ??= ['status' => 'ok', 'amount' => $amountCents];
    }
}
```

### 6.4) Timeout و Idempotency Key
```php
<?php declare(strict_types=1);
/** Timeout دو سطحی از HttpClient: CONNECTTIMEOUT=5 و TIMEOUT=5 — هیچ درخواستی معلق نمی‌ماند */
final class Idempotency {
    /** کلید باید «پایدار بین تلاش‌ها» باشد: عملیات + شناسه؛ random = بی‌اثر شدن idempotency */
    public static function key(string $operation, string $entityId): string {
        return $operation . ':' . $entityId;        // مثلاً charge:ORD-1
    }
}
// قواعد: کلید در سمت گیرنده ذخیره می‌شود؛ درخواست دوم با همان کلید = همان پاسخ قبلی، بدون اجرای دوباره.
// GET پیش‌فرض idempotent است؛ کلید فقط برای عملیات نوشتن (charge/cancel/transfer) الزامی.
```

## 7. مثال استفاده (Usage)
```bash
# سرور محلی که همیشه 500 می‌دهد — برای دیدن Retry و باز شدن مدار:
mkdir -p /tmp/pt02srv && printf '<?php http_response_code(500); echo "boom";' > /tmp/pt02srv/index.php
PHP_CLI_SERVER_WORKERS=2 bin/php -S 127.0.0.1:8079 -t /tmp/pt02srv &
sleep 1
bin/php /tmp/pt02-demo.php     # FakeGateway + سه call واقعی + call چهارم
# خروجی انتظاری:
# fake: status=ok amount=1500           ← تست بدون شبکه
# after retries: HTTP 500               ← call 1: تلاش ×3 با backoff 100/200ms
# after retries: HTTP 500 (×2)          ← call 2 و 3 → failures=3 → مدار باز شد
# circuit open — fail fast              ← call 4: بدون هیچ درخواست شبکه
kill %1
```
مسیر end-to-end: در Boot، Container، interface `PaymentGateway` را به `HttpGateway` bind می‌کند؛ در تست‌ها همان interface به `FakeGateway` — Controller و سرویس دامنه تغییر نمی‌کنند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Circuit Breaker این نسخه per-process است؛ در PHP-FPM بین درخواست‌ها شمارش صفر می‌شود — برای حالت پایدار شمارش را در cache مشترک یا Worker صف نگه دارید (سند C-08).
- Retry روی عملیات نوشتن بدون Idempotency Key ممنوع است؛ در غیر این صورت دوبار پرداخت ممکن می‌شود.
- Backoff اینجا ثابت کوتاه است؛ jitter تصادفی برای جلوگیری از thundering herd افزوده شود.
- FakeGateway رفتار خطا را شبیه‌سازی نمی‌کند مگر آنکه صریحاً به آن داده شود؛ قرارداد در تست هم پوشش شود.
- URL ساخته‌شده از ورودی کاربر باید با whitelist دامنه بررسی شود (SSRF — سند S-25)؛ threshold/cooldown ثابت کد شده‌اند — برای هر vendor جدا بسازید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هر نوشتن بیرونی Idempotency Key پایدار دارد و Adapter تنها نقطه‌ی ترجمه‌ی مدل vendor است

## 10. منابع و ارجاعات (References)
- cURL و CURLOPT_TIMEOUT: https://www.php.net/manual/en/function.curl-setopt.php
- curl_multi و non-blocking: https://www.php.net/manual/en/function.curl-multi-init.php
- hrtime (اندازه‌گیری دقیق): https://www.php.net/manual/en/function.hrtime.php — usleep: https://www.php.net/manual/en/function.usleep.php
- Closureها (انتقال عملیات): https://www.php.net/manual/en/class.closure.php
