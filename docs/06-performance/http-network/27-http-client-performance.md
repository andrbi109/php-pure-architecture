# P-27 — HTTP Client Performance

## 1. هدف (Purpose)
بهینه‌سازی فراخوانی‌های HTTP خروجی: بازاستفاده‌ی اتصال (Keep-Alive با handle ثابت curl)، تنظیم دقیق Timeout، و موازی‌سازی درخواست‌های مستقل با `curl_multi` (جایگزین سبک: Fibers — ارجاع P-09). هدف عددی: کاهش زمان کل N فراخوانی مستقل از `N × latency` به تقریباً `max(latency)`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با اکستنشن `curl` (تأیید: `bin/php -m | grep curl`) و scaffold `http-client.php` (`Pure\Http\HttpClient`)
- آشنایی با P-09 (Fibers) و C-06 (HttpClient) — اجرا همیشه با `bin/php`

## 3. مفهوم (Concept)
سه اهرم اصلی عملکرد کلاینت HTTP:
1. **Reuse اتصال**: هر `curl_init` + `curl_close` یک اتصال TCP و در HTTPS یک Handshake کامل می‌سازد. با نگه‌داشتن همان handle برای درخواست بعدی به همان Host، libcurl اتصال را از Connection Cache برمی‌دارد و فقط هزینه‌ی خودِ درخواست پرداخت می‌شود.
2. **Timeout دو لایه**: `CURLOPT_CONNECTTIMEOUT_MS` برای برقراری اتصال و `CURLOPT_TIMEOUT_MS` برای کل عملیات؛ بدون آن‌ها یک سرویس خارجیِ کند، درخواست وب یا Worker ما دقیقه‌ها بلوکه می‌کند.
3. **موازی‌سازی**: سه API خارجیِ مستقل، ترتیبی `3 × latency` طول می‌کشد؛ با `curl_multi` هر سه هم‌زمان شروع می‌شوند و زمان کل به کندترین نزدیک می‌شود (Fibers هم همین الگو را می‌سازند — P-09).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | زمان N درخواست مستقل | پیچیدگی | مصرف حافظه | هزینه‌ی Handshake | مناسب برای |
|---|---|---|---|---|---|
| ترتیبی + handle تازه | `N × t` | خیلی کم | کم | N بار | ۱-۲ فراخوانی |
| ترتیبی + Reuse handle | `N × t` − صرفه‌ی Handshake | کم | کم | ۱ بار | چند درخواست به یک Host |
| `curl_multi` | ≈ `max(t)` | متوسط | N handle | موازی | N آدرس مستقل |
| Fibers + curl_multi (P-09) | ≈ `max(t)` | بیشتر | سبک | موازی | جریان‌های async پیچیده |

مقایسه با جایگزین: `stream_context` (fallback سند C-06) Connection Cache موثر و multi ندارد؛ برای عملکرد حداکثری curl ترجیح دارد. Guzzle/PSR-18 خارج از سیاست Zero-Dependency است (ADR-0001).

## 5. طراحی (Design)
- کلاس `ParallelClient` با دو متد: `getSequential()` (ترتیبی با یک handle بازاستفاده‌شونده) و `getMany()` (موازی با curl_multi)؛ Timeoutها در سازنده و `__destruct` اتصال Reuse را آزاد می‌کند.
- خروجی یکنواخت `['status','body','error']` برای هر شماره‌ی URL — بدون exception، تجزیه‌وتحلیل آسان.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Http;

/** کلاینت HTTP عملکرد‌گرا: موازی‌سازی با curl_multi + بازاستفاده‌ی اتصال */
final class ParallelClient
{
    /** handle بازاستفاده‌شونده برای درخواست‌های ترتیبی به یک Host */
    private ?\CurlHandle $reused = null;

    public function __construct(private readonly int $timeoutMs = 3000, private readonly int $connectTimeoutMs = 1000) {}

    /** ساخت handle استاندارد با Timeout دو لایه و اجازه‌ی Keep-Alive */
    private function newHandle(string $url): \CurlHandle
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_CONNECTTIMEOUT_MS => $this->connectTimeoutMs, // برقراری اتصال
            CURLOPT_TIMEOUT_MS        => $this->timeoutMs,        // کل عملیات
            CURLOPT_FORBID_REUSE      => false,                   // Keep-Alive مجاز
        ]);
        return $ch;
    }

    /** ترتیبی برای چند URL از یک Host — یک اتصال، N درخواست */
    public function getSequential(array $urls): array
    {
        $out = [];
        foreach ($urls as $i => $url) {
            if ($this->reused === null) {
                $this->reused = $this->newHandle($url);
            } else {
                curl_setopt($this->reused, CURLOPT_URL, $url); // اتصال همان، آدرس جدید
            }
            $body = curl_exec($this->reused);
            $out[$i] = ['status' => (int) curl_getinfo($this->reused, CURLINFO_RESPONSE_CODE),
                'body' => is_string($body) ? $body : '', 'error' => curl_error($this->reused)];
        }
        return $out;
    }

    /** موازی برای N آدرس مستقل — زمان کل ≈ کندترین درخواست */
    public function getMany(array $urls): array
    {
        $mh  = curl_multi_init();
        $chs = [];
        foreach ($urls as $i => $url) {
            $chs[$i] = $this->newHandle($url); curl_multi_add_handle($mh, $chs[$i]);
        }
        do {
            $mstat = curl_multi_exec($mh, $active);
            if ($active > 0) {
                curl_multi_select($mh, 0.05); // صبر رویداد به‌جای busy-loop
            }
        } while ($active > 0 && $mstat === CURLM_OK);
        $out = [];
        foreach ($chs as $i => $ch) {
            $body = curl_multi_getcontent($ch);
            $out[$i] = ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                'body' => is_string($body) ? $body : '', 'error' => curl_error($ch)];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    public function __destruct()
    {
        if ($this->reused !== null) { curl_close($this->reused); } // آزادسازی اتصال Keep-Alive
    }
}
```

## 7. مثال استفاده (Usage)
اسکریپت benchmark نسبی (warmup الزامی + hrtime):
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/http-client.php';
$c = new Pure\Http\ParallelClient(timeoutMs: 5000);
$urls = ['http://127.0.0.1:8000/', 'http://127.0.0.1:8000/', 'http://127.0.0.1:8000/'];
$c->getMany($urls); // warmup — اولین اجرا DNS/TCP دارد و discard می‌شود
$t0 = hrtime(true);
$c->getSequential($urls); // پایه: ترتیبی با Reuse
$base = hrtime(true) - $t0;
$t1 = hrtime(true);
$c->getMany($urls); $rel = (hrtime(true) - $t1) / $base; // موازی
printf("sequential=%.2fx | parallel=%.2fx\n", 1.0, $rel);
```
خروجی انتظاری (نسبی — اعداد مطلق در sandbox بی‌معنا؛ فقط مقایسه معتبر است):

| پیاده‌سازی | زمان کل (نسبی به ترتیبی) |
|---|---|
| ترتیبی + Reuse | 1.00x (پایه) |
| `curl_multi` با ۳ URL | ≈ 0.35x |

## 8. محدودیت‌ها و هشدارها (Limitations)
- Reuse فقط برای یک Host در یک handle معتبر است؛ Hostهای متفاوت handle جدا می‌خواهند. موازی‌سازی روی یک سرور کوچک می‌تواند آن را فشار دهد (Rate Limit همسایه).
- در FPM هر درخواست وب یک فرایند است؛ سقف هم‌زمانی کل را FPM تعیین می‌کند (P-33). پاسخ‌های بزرگ در حافظه نگه داشته می‌شوند — برای دانلود فایل از streaming استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] Timeout دو لایه روی همه‌ی handleها اعمال شده

## 10. منابع و ارجاعات (References)
- php.net — curl_multi / curl_setopt / hrtime: https://www.php.net/manual/en/book.curl.php و https://www.php.net/manual/en/function.hrtime.php
- سند P-09 (Fibers) و C-06 (HttpClient) در همین مخزن
