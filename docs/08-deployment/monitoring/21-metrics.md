# D-21 — Metrics

## 1. هدف (Purpose)
فراهم کردن شمارنده‌های سبک (Request/Error/Duration) و Endpoint متنی سازگار Prometheus برای مانیتورینگ بیرونی، بدون وابستگی به سرویس تایم‌سریز و با هزینه نوشتن نزدیک صفر.
## 2. پیش‌نیازها (Prerequisites)
- پوشه `storage/metrics` با مجوز 750 (سند D-23)
- Middleware Pipeline (05-middleware-pipeline.md) و nginx با مسیر اختصاصی (سند D-24)
- مرجع مفهومی Health و Alerting (سند D-18)
## 3. مفهوم (Concept)
سه نوع سنجه پایه: **Counter** فقط افزایشی (`app_requests_total`، `app_errors_total`)، **Histogram** برای duration با bucketهای 0.05 تا 5 و +Inf، و **Gauge** لحظه‌ای (`queue_pending`).
ذخیره‌سازی یک فایل JSON با قفل LOCK_EX است و Endpoint آن را به text format Prometheus تبدیل می‌کند — نمونه: `app_requests_total{route="home",method="GET"} 1523`.
نقطه تصمیم: Middleware در پایان هر Request شمارش را به‌روز می‌کند؛ هزینه هر Request فقط یک نوشتار قفل‌شده فایل است.
## 4. تحلیل گزینه‌ها (Trade-offs)

| ذخیره‌سازی | دقت | هزینه نوشتن | عیب |
|---|---|---|---|
| فایل JSON + LOCK_EX (این سند) | تجمعی و روان | بسیار کم | رقابت فایل در ترافیک بسیار بالا |
| جدول SQLite برای metrics | دقیق‌تر و پرس‌وجوپذیر | متوسط | نوشتن DB در هر Request |
| APCu (در حافظه) | سریع‌ترین | صفر دیسک | گم‌شدن پس از Reload (سند D-15) |
| سرویس Prometheus بیرونی | کامل + history | زیرساخت + scrape | وابستگی خارجی |

مقایسه با جایگزین: Prometheus خودش scrape و history نگه می‌دارد؛ پس Endpoint ما فقط «لحظه» را می‌دهد و نیازی به نگهداری سری زمانی در اپ نیست — فایل JSON با سیاست صفر-وابستگی هم‌راستاست.

## 5. طراحی (Design)
- کلاس `MetricsStore`: `inc()`، `observeDuration()`، `renderText()` با نوشتن اتمی (قفل + ftruncate + بازنویسی)
- فایل `storage/metrics/metrics.json`: `{"counters": {"name{labels}": value}}`
- Label ثابت کم‌کاردینالیتی (route، method) — شناسه کاربر ممنوع؛ Endpoint هرگز برای اینترنت عمومی باز نشود (allow/deny در nginx)
## 6. پیاده‌سازی (Implementation)
`src/Pure/Infra/MetricsStore.php`:

```php
<?php
declare(strict_types=1);
namespace Pure\Infra;

final class MetricsStore
{
    private const BUCKETS = [0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0];
    public function __construct(private string $file) {}
    public function inc(string $name, array $labels = []): void
    {
        $this->mutate(static fn(array $d): array
            => self::bump($d, $name . self::key($labels), 1));
    }
    public function observeDuration(string $name, array $labels, float $sec): void
    {
        $this->mutate(static function (array $d) use ($name, $labels, $sec): array {
            $d = self::bump($d, $name . '_sum' . self::key($labels), $sec);
            foreach (self::BUCKETS as $b) {
                if ($sec <= $b) {
                    $d = self::bump($d, $name . "_bucket{le=\"{$b}\"}" . self::key($labels), 1);
                }
            }
            return self::bump($d, $name . '_bucket{le="+Inf"}' . self::key($labels), 1);
        });
    }
    private function mutate(\Closure $fn): void
    {
        $fh = fopen($this->file, 'c+');
        if ($fh === false || !flock($fh, LOCK_EX)) { return; }
        $raw = stream_get_contents($fh) ?: '{}';
        $d = $fn(json_decode($raw, true) ?: ['counters' => []]);
        ftruncate($fh, 0); rewind($fh);
        fwrite($fh, json_encode($d)); fflush($fh);
        flock($fh, LOCK_UN); fclose($fh);
    }
    private static function bump(array $d, string $k, float $delta): array
    {
        $d['counters'][$k] = ($d['counters'][$k] ?? 0) + $delta;
        return $d;
    }
    private static function key(array $labels): string
    {
        $pairs = [];
        foreach ($labels as $k => $v) { $pairs[] = "{$k}=\"{$v}\""; }
        return $labels === [] ? '' : '{' . implode(',', $pairs) . '}';
    }
    public function renderText(): string
    {
        $d = json_decode((string) @file_get_contents($this->file), true) ?: [];
        $out = '';
        foreach ($d['counters'] ?? [] as $k => $v) {
            $p = strpos($k, '{');
            [$name, $labels] = $p !== false
                ? [substr($k, 0, $p), substr($k, $p)] : [$k, ''];
            $type = str_ends_with($name, '_bucket') ? 'histogram' : 'counter';
            $out .= "# TYPE {$name} {$type}\n{$name}{$labels} {$v}\n";
        }
        return $out;
    }
}
```
Middleware اندازه‌گیری (پایان Pipeline) و Endpoint `public/metrics.php`:
```php
// در Middleware پس از تولید Response:
$store->inc('app_requests_total',
    ['route' => $route, 'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET']);
if ($status >= 500) { $store->inc('app_errors_total'); }
$store->observeDuration('app_request_duration_seconds', ['route' => $route],
    microtime(true) - ($_SERVER['APP_START_TS'] ?? microtime(true)));

// public/metrics.php:
require __DIR__ . '/../src/autoload.php';
$store = new Pure\Infra\MetricsStore(__DIR__ . '/../storage/metrics/metrics.json');
header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
header('Cache-Control: no-store');
echo $store->renderText();
```
nginx — Endpoint فقط برای مانیتورینگ داخلی:
```nginx
location = /metrics.php {
    allow 10.0.0.0/8; allow 127.0.0.1; deny all;
    include fastcgi_params; fastcgi_pass unix:/run/php/php-fpm.sock;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    access_log off;
}
```
## 7. مثال استفاده (Usage)

```bash
curl -s http://127.0.0.1:8080/metrics.php
# خروجی انتظاری:
# # TYPE app_requests_total counter
# app_requests_total{route="home",method="GET"} 1523
# app_request_duration_seconds_bucket{le="+Inf"} 1523
```

scrape نمونه Prometheus (مفهومی): `metrics_path: /metrics.php، scrape_interval: 15s`
## 8. محدودیت‌ها و هشدارها (Limitations)
- Counterها پس از حذف فایل صفر می‌شوند؛ Prometheus با `rate()` جبران می‌کند
- Label پرکاردینالیتی (user_id) ممنوع — انفجار حجم فایل
- در چندسروری هر Instance فایل خودش را دارد؛ تجمیع در scraper انجام می‌شود
- رقابت فایل بالای ~۱۰۰۰ req/s محسوس است؛ آن‌جا APCu بررسی شود
## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (فقط IP داخلی؛ بدون PII؛ نوشتن اتمی با قفل)
- [ ] فرمت خروجی با text format سازگار Prometheus است
## 10. منابع و ارجاعات (References)
- php.net/manual/en/function.flock.php
- nginx.org/en/docs/http/ngx_http_access_module.html
- مخزن: 05-middleware-pipeline.md، سندهای D-18 و D-24
