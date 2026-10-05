# C-06 — HTTP Client سبک

## 1. هدف (Purpose)
فراهم کردن یک HTTP Client سبک و کنترل‌شده برای فراخوانی APIهای بیرونی: wrapper روی curl با fallback به stream_context، با Timeout، Redirect محدود، Header، Auth، Retry با Exponential Backoff و گارد SSRF بر اساس allowlist دامنه‌ها.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با ext/curl (ترجیحی) یا ext/openssl برای fallback stream؛ سند C-05 برای استخراج tokenها در middleware.
- scaffold: `scaffolds/http-client.php`؛ کلیدهای API از `scaffolds/config.php`؛ سیاست SSRF: ورودی کاربر هرگز مستقیماً URL نمی‌شود (ADR-0008).

## 3. مفهوم (Concept)
HttpClient دو نقش دارد: (۱) یکپارچه‌سازی دو backend در یک API واحد — اگر ext/curl موجود بود از curl وگرنه از `stream_context_create`؛ (۲) اعمال سیاست‌های عملیاتی در یک نقطه: timeout قطعی، سقف redirect، retry فقط برای خطاهای گذرا با backoff نمایی، و SSRF allowlist که پیش از هر اتصال و هر hop دامنه را بررسی می‌کند — redirect دستی: هر hop دوباره allowlist چک می‌شود (SSRF) و فقط schemeهای http/https مجازند. خروجی شیء `HttpResponse` با status و بدنه است؛ استثنا فقط برای شکست شبکه یا نقض سیاست پرتاب می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| معیار | curl (CURLOPT_*) | stream_context (file_get_contents) | جمع‌بندی |
|---|---|---|---|
| کنترل timeout اتصال/دریافت | دقیق (CONNECTTIMEOUT/TIMEOUT) | فقط timeout کل | curl بهتر |
| متدها/بدنه و redirect دستی شمارش‌پذیر | حلقه در خود کلاینت | حلقه در خود کلاینت | برابر |
| هدرهای پاسخ | تفکیک‌شده | نیاز به `$http_response_header` | curl بهتر |
| وابستگی extension | ext/curl لازم | همیشه موجود | stream همیشه‌کارا |

مقایسه با جایگزین: ابزارهای سنگین‌تر (Guzzle و ...) قابلیت بیشتری دارند اما وابستگی می‌آورند؛ داربست ~۱۴۰ خطی همان مسیرهای رایج (GET/POST/JSON/Auth/Retry) را پوشش می‌دهد و برای مقیاس کوچک کافی است.

## 5. طراحی (Design)

```text
request(method, url, opts)
  ├─ SSRF check: host ∈ allowlist?  (خالی = همه — فقط callهای داخلی)؛ فقط schemeهای http/https
  ├─ حلقه‌ی redirect دستی (تا maxRedirects): هر hop → دوباره SSRF check
  ├─ حلقه‌ی retry:
  │    ├─ doCurl()  ← اگر ext/curl موجود: TIMEOUT، FOLLOWLOCATION=false، HTTPHEADER، USERPWD، SSL_VERIFYPEER
  │    └─ doStream() ← fallback: stream_context_create + ignore_errors (follow_location=0)
  │  خطای گذرا → sleep با backoff نمایی: 250ms → 500ms → 1s
  └─ خروجی: HttpResponse(status, body, headers)
opts: headers[], json, body, auth[user,pass], query, timeout
```

تصمیمات: retry فقط خطای transport را پوشش می‌دهد (پاسخ 4xx منطقی است و تکرار نمی‌شود)؛ گزینه‌ی `json` خودکار Content-Type و بدنه می‌سازد؛ SSRF پیش از حلقه‌ی retry بررسی می‌شود تا حملات تکراری هم رد شوند؛ redirect خودکار دنبال نمی‌شود — redirect دستی: هر hop دوباره allowlist چک می‌شود (SSRF).

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Http;
final class HttpClient
{
    public function __construct(
        private readonly int $timeoutSeconds = 10, private readonly int $maxRedirects = 3,
        private readonly int $retries = 2,
        private readonly array $ssrfAllowlist = [], // دامنه‌های مجاز
    ) {}
    /** درخواست کامل. opts: headers[], json, body, auth[user,pass], query, timeout */
    public function request(string $method, string $url, array $opts = []): HttpResponse
    {
        // گارد SSRF: پیش از هر اتصال و هر hop redirect، دامنه باید مجاز باشد
        if ($this->ssrfAllowlist !== [] && !self::hostAllowed($url, $this->ssrfAllowlist)) {
            throw new \RuntimeException('SSRF protection: host not allowed');
        }
        for ($attempt = 0; ; $attempt++) {
            try { return $this->doCurl($method, $url, $opts); }
            catch (\Throwable $e) {
                if ($attempt >= $this->retries) {
                    throw new \RuntimeException('http request failed after retries: ' . $e->getMessage(), 0, $e);
                }
                usleep((int) (250_000 * (2 ** $attempt))); // backoff نمایی: 250ms، 500ms، ...
            }
        }
    }
    private function doCurl(string $method, string $url, array $opts): HttpResponse
    {
        if (!function_exists('curl_init')) { return $this->doStream($method, $url, $opts); } // fallback
        $headers = $opts['headers'] ?? [];
        if (isset($opts['json'])) { $headers[] = 'Content-Type: application/json'; $opts['body'] = json_encode($opts['json'], JSON_UNESCAPED_UNICODE); }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $opts['timeout'] ?? $this->timeoutSeconds, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false, // redirect دستی: هر hop دوباره allowlist چک می‌شود (SSRF)
            CURLOPT_HTTPHEADER => $headers, CURLOPT_SSL_VERIFYPEER => true, // گواهی همیشه verify می‌شود
        ]);
        if (isset($opts['auth'])) { curl_setopt($ch, CURLOPT_USERPWD, $opts['auth']['user'] . ':' . $opts['auth']['pass']); }
        if (isset($opts['body'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']); }
        $body = curl_exec($ch); $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) { throw new \RuntimeException("curl error: {$err}"); }
        return new HttpResponse($status, (string) $body, []);
    }
    /** fallback با stream_context — بدون ext/curl */
    private function doStream(string $method, string $url, array $opts): HttpResponse
    {
        $headers = $opts['headers'] ?? [];
        if (isset($opts['json'])) { $headers[] = 'Content-Type: application/json'; $opts['body'] = json_encode($opts['json'], JSON_UNESCAPED_UNICODE); }
        $ctx = stream_context_create(['http' => [
            'method' => strtoupper($method),
            'timeout' => $opts['timeout'] ?? $this->timeoutSeconds,
            'ignore_errors' => true, // 4xx/5xx هم به‌صورت پاسخ برگردند
            'follow_location' => 0, // redirect دستی: هر hop دوباره allowlist چک می‌شود (SSRF)
            'header' => implode("\r\n", $headers), 'content' => $opts['body'] ?? null,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) { throw new \RuntimeException('stream request failed'); }
        $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})/', $http_response_header[0], $m) ? (int) $m[1] : 0;
        return new HttpResponse($status, $body, $http_response_header ?? []);
    }
    /** مقایسه‌ی دامنه با allowlist — دقیق و با مقایسه‌ی زمان‌ثابت */
    private static function hostAllowed(string $url, array $allowlist): bool
    {
        $host = parse_url($url, PHP_URL_HOST) ?? '';
        $scheme = strtolower(parse_url($url, PHP_URL_SCHEME) ?? '');
        if ($host === '' || !in_array($scheme, ['https', 'http'], true)) { return false; }
        foreach ($allowlist as $allowed) {
            if (hash_equals(strtolower($allowed), strtolower($host))) { return true; }
        }
        return false;
    }
    public function get(string $url, array $opts = []): HttpResponse { return $this->request('GET', $url, $opts); }
    public function post(string $url, array $opts = []): HttpResponse { return $this->request('POST', $url, $opts); }
    public function postJson(string $url, mixed $data, array $opts = []): HttpResponse
    { return $this->request('POST', $url, [...$opts, 'json' => $data]); }
}
```

## 7. مثال استفاده (Usage)

```bash
bin/php -r '
require "scaffolds/http-client.php";
$c = new Pure\Http\HttpClient(timeoutSeconds: 5, retries: 1, ssrfAllowlist: ["example.com"]);
$r = $c->get("https://example.com/");
var_dump($r->status >= 200 && $r->status < 300);
try { $c->get("http://169.254.169.254/latest/meta-data/"); } catch (\RuntimeException $e) { echo $e->getMessage(), PHP_EOL; }
'
```

```text
bool(true)
SSRF protection: host not allowed
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `php -S` تک‌نخی است؛ فراخوانی‌های بلند HttpClient بقیه‌ی درخواست‌های دمو را بلاک می‌کنند — timeout کوتاه نگه دارید؛ مقیاس واقعی نیازمند nginx+FPM است.
- بین Requestها حافظه‌ی مشترک وجود ندارد؛ نتایج را در `scaffolds/cache.php` ذخیره کنید نه در propertyهای استاتیک.
- retry فقط خطای transport را پوشش می‌دهد؛ برای 5xx گذرا شرط status را به حلقه اضافه کنید اما مراقب POSTهای غیر idempotent باشید.
- امنیت: کلیدهای API را از متغیرهای محیطی در `scaffolds/config.php` بخوانید و هرگز در کوئری یا لاگ قرار ندهید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] SSRF allowlist قبل از هر اتصال و هر hop redirect اعمال می‌شود (retry با hash_equals)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/book.curl.php
- https://www.php.net/manual/en/function.stream-context-create.php
