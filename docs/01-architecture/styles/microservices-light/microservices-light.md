# A-13 — معماری Microservices سبک در PHP خالص

## 1. هدف (Purpose)

تقسیم برنامه به چند سرویس کوچک مستقل که هر یک **پروژه‌ی جداگانه‌ای با Front Controller خودش و API JSON** است و ارتباط بین آن‌ها فقط با HTTP خالص انجام می‌شود — بدون فریم‌ورک و بدون Service Mesh. در این سند دو سرویس Catalog و Orders را روی دو پورت مستقل (8011/8012) در sandbox اجرا می‌کنیم، ارتباط را با `scaffolds/http-client.php` (کلاس `Pure\Http\HttpClient` با retries و allowlist ضدSSRF) می‌سازیم و یک **Circuit Breaker ساده** اضافه می‌کنیم تا Orders هنگام افتادن Catalog با fail fast پاسخ دهد.

## 2. پیش‌نیازها (Prerequisites)

- PHP 8.x با `declare(strict_types=1)`؛ اجرای همه‌چیز با `bin/php`.
- `scaffolds/http-client.php` — `Pure\Http\HttpClient` + `Pure\Http\HttpResponse` (timeout، retries با backoff، `ssrfAllowlist`). الگوی Front Controller از A-16 برای نقطه‌ی ورود هر سرویس؛ آشنایی با A-09 (Modular Monolith) به‌عنوان جایگزین اصلی.

## 3. مفهوم (Concept)

- **سرویس = پروژه‌ی مستقل**: کد، پیکربندی و فرآیند اجرای خودش را دارد؛ تنها قرارداد مشترک، JSON روی HTTP است. هر سرویس با `php -S` روی پورت خودش (8011 و 8012) بالا می‌آید؛ در محیط واقعی همان دو سرویس پشت nginx (پورت 8080) قرار می‌گیرند.
- **محدودیت صریح مدل اجرای PHP**: در PHP-FPM هر Request در پروسه‌ی جداگانه اجرا می‌شود؛ بنابراین **هیچ state مشترک حافظه‌ای بین درخواست‌ها وجود ندارد**. هر وضعیتی که باید دوام بیاورد باید در فایل یا پایگاه‌داده باشد — Circuit Breaker این سند وضعیت خود را در فایل نگه می‌دارد. قواعد API: ورودی با `urlencode` پاک‌سازی و خروجی همیشه `json_encode` با `JSON_UNESCAPED_UNICODE` است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| HTTP هم‌زمان بین سرویس‌ها | ساده، دیباگ آسان، ابزار استاندارد | Latency زنجیره‌ای؛ قطعی راه‌دور منتقل می‌شود | خواندن داده‌ی راه‌دور با timeout کم |
| صف فایل‌محور مشترک (`FileQueue`) | بدون تلف‌شدن کار در قطعی؛ retry رسمی | Worker جدا لازم دارد؛ هماهنگی سخت‌تر | کارهای مؤخر مثل ایمیل |
| Modular Monolith (A-09) | فراخوانی درون-پروسه‌ای؛ تراکنش واحد | مرزها مستعد فرسایش؛ scale فقط کل برنامه | تیم کوچک و دامنه‌ی در حال تغییر |

**مقایسه‌ی صریح با نزدیک‌ترین جایگزین — Modular Monolith:**

| محور | Microservices سبک | Modular Monolith |
|---|---|---|
| مرز مؤلفه‌ها | شبکه (HTTP/JSON) | فراخوانی درون-پروسه‌ای |
| تراکنش پایگاه‌داده | توزیع‌شده و سخت (الگوی Saga) | یک تراکنش واحد |
| deploy و اجرا | هر سرویس جدا | کل برنامه یک‌جا |
| شبکه و شکست | قطعی راه‌دور محتمل است (Circuit Breaker لازم) | شبکه فقط در لبه‌ی برنامه |
| هزینه‌ی شناختی | قرارداد و نسخه‌بندی API | مالکیت ماژول‌ها در کد |

## 5. طراحی (Design)

```
                ┌───────────────── sandbox / nginx :8080 ─────────────────┐
  curl ────────►│  ┌────────────────────┐          ┌────────────────┐    │
                │  │ Catalog — 8011     │ ◄── HTTP │ Orders — 8012  │    │
                │  │ GET /?sku=… → JSON │ GET ?sku │ HttpClient     │    │
                │  │ بدون وابستگی راه‌دور │          │ CircuitBreaker │    │
                │  └────────────────────┘          └────────────────┘    │
                └─────────────────────────────────────────────────────────┘
```

ساختار:

```
services/
├── catalog/public/index.php   ← Front Controller کوچک + API JSON
├── orders/public/index.php    ← HttpClient + CircuitBreaker
└── shared/http-client.php     ← کپی از scaffolds/http-client.php
```

تصمیمات کلیدی:
1. هر سرویس `index.php` خودش را دارد؛ هیچ کد مشترک حافظه‌ای — فقط کپی فایل قراردادی (HttpClient).
2. Circuit Breaker فایل‌محور است؛ دلیلش همان نبود state حافظه‌ای در PHP-FPM است.
3. allowlist دامنه در HttpClient مدار به دامنه‌های داخل پروژه را قفل می‌کند (ضدSSRF، سند S-25)؛ خطای Catalog با 502/503 معنادار پاسخ می‌شود.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

// سرویس Catalog — فایل: services/catalog/public/index.php (پورت 8011) — مستقل و بدون وابستگی
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
$products = [
    ['sku' => 'SKU-1', 'title' => 'کتاب PHP خالص', 'price' => 250000],
    ['sku' => 'SKU-2', 'title' => 'کیبورد مکانیکی', 'price' => 1900000],
];
$sku = $_GET['sku'] ?? null;
if ($sku !== null) {
    $found = array_values(array_filter(
        $products,
        static fn (array $p): bool => $p['sku'] === $sku // مقایسه‌ی سخت‌گیرانه؛ بدون SQL
    ));
    if ($found === []) {
        http_response_code(404);
        echo json_encode(['error' => 'product not found'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode($found[0], JSON_UNESCAPED_UNICODE);
    exit;
}
echo json_encode($products, JSON_UNESCAPED_UNICODE);
```

```php
<?php
declare(strict_types=1);

// سرویس Orders — فایل: services/orders/public/index.php (پورت 8012) — Catalog را می‌خواند
require_once __DIR__ . '/../../shared/http-client.php'; // کپی از scaffolds/http-client.php

use Pure\Http\HttpClient;

/** CircuitBreaker ساده با state فایل‌محور: closed → open → half-open */
final class CircuitBreaker
{
    public function __construct(
        private readonly string $stateFile,
        private readonly int $threshold = 3,        // تعداد خطا تا باز شدن مدار
        private readonly int $cooldownSeconds = 15, // مدت باز ماندن مدار
    ) {}

    public function allow(): bool
    {
        if (!is_file($this->stateFile)) { return true; } // مدار بسته است
        $state = json_decode((string) file_get_contents($this->stateFile), true) ?: [];
        return (($state['open'] ?? false) === false)
            || ((time() - (int) $state['opened_at']) >= $this->cooldownSeconds); // half-open
    }

    public function success(): void
    {
        if (is_file($this->stateFile)) { unlink($this->stateFile); } // مدار بسته می‌شود
    }

    public function failure(): void
    {
        $raw = is_file($this->stateFile) ? (string) file_get_contents($this->stateFile) : '{}';
        $state = json_decode($raw, true) ?: ['fails' => 0];
        $state['fails'] = (int) ($state['fails'] ?? 0) + 1;
        if ($state['fails'] >= $this->threshold) {
            $state = ['open' => true, 'fails' => 0, 'opened_at' => time()];
        }
        file_put_contents($this->stateFile, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    }
}
header('Content-Type: application/json; charset=utf-8');
$breaker = new CircuitBreaker(sys_get_temp_dir() . '/orders-catalog-breaker.json');
if (!$breaker->allow()) {
    http_response_code(503); // fail fast: حتی تلاش نمی‌کنیم
    echo json_encode(['error' => 'catalog circuit open, try later'], JSON_UNESCAPED_UNICODE);
    exit;
}

$sku = (string) ($_GET['sku'] ?? 'SKU-1');
$client = new HttpClient(timeoutSeconds: 3, retries: 0, ssrfAllowlist: ['127.0.0.1']);
try {
    $res = $client->request('GET', 'http://127.0.0.1:8011/?sku=' . urlencode($sku));
    if (!$res->ok()) {
        throw new \RuntimeException('catalog responded ' . $res->status);
    }
    $product = $res->json(); // {sku, title, price}
    $breaker->success();
} catch (\Throwable) {
    $breaker->failure();
    http_response_code(502);
    echo json_encode(['error' => 'catalog unreachable'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode(['order_id' => 'ORD-' . bin2hex(random_bytes(4)),
    'sku' => (string) ($product['sku'] ?? $sku), 'price' => (int) ($product['price'] ?? 0)], JSON_UNESCAPED_UNICODE);
```

## 7. مثال استفاده (Usage)

```bash
# ۱) دو سرویس مستقل را روی دو پورت بالا می‌آوریم (هر کدام پروژه‌ی خودش)
bin/php -S 127.0.0.1:8011 -t services/catalog/public &
bin/php -S 127.0.0.1:8012 -t services/orders/public &
sleep 1
# ۲) سفارش: Orders از Catalog می‌خواند و قیمت را برمی‌گرداند
curl -s 'http://127.0.0.1:8012/?sku=SKU-1'
# خروجی انتظاری:
# {"order_id":"ORD-3f9a51c2","sku":"SKU-1","price":250000}
# ۳) سه خطای پشت‌سرهم مدار را باز می‌کند؛ درخواست چهارم 503 می‌گیرد
for i in 1 2 3 4; do curl -s -o /dev/null -w '%{http_code}\n' 'http://127.0.0.1:8012/?sku=NOPE'; done
# خروجی انتظاری:
# 502
# 502
# 502
# 503
```

## 8. محدودیت‌ها و هشدارها (Limitations)

- در PHP-FPM هر Request در پروسه‌ی جدا اجرا می‌شود؛ **هیچ state مشترک حافظه‌ای** نیست — هر وضعیت دوام‌دار باید فایل یا پایگاه‌داده باشد.
- `php -S` تک‌نخی است؛ برای تست هم‌زمانی اتکا نکنید و پردازش‌های sandbox هم **ephemeral** هستند.
- تراکنش توزیع‌شده نداریم؛ منطق چندسرویسی را با retry/صف یا الگوی Saga ساده طراحی کنید، نه با تراکنش مشترک.
- پورت‌های dev استاندارد این sandbox، سرور توسعه روی 8000 و nginx روی 8080 است؛ 8011/8012 فقط برای این آزمایش تخصیص شده و تونل `cloudflared` برای پیش‌نمایش عمومی موقتی است.

## 9. چک‌لیست کیفیت (Checklist)

- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (allowlist SSRF در HttpClient؛ urlencode ورودی؛ هدر nosniff؛ بدون افشای جزئیات خطا)
- [ ] هر سرویس در نبود سرویس دیگر با پاسخ معنادار (502/503) زنده می‌ماند

## 10. منابع و ارجاعات (References)

- php.net — cURL functions: https://www.php.net/manual/en/book.curl.php
- php.net — stream context (fallback بدون ext/curl): https://www.php.net/manual/en/context.http.php
- php.net — $_SERVER و سوپرگلوبال‌ها: https://www.php.net/manual/en/language.variables.superglobals.php
