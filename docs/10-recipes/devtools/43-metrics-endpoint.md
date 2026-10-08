# R-43 — Metrics Endpoint

## 1. هدف (Purpose)
انتشار شاخص‌های عددی کاربرد (شمارنده‌ها و Gaugeها) در قالب متنی Prometheus-مانند روی `GET /metrics` با ذخیره‌سازی سبک فایل‌محور و نوشتن اتمیک — بدون وابستگی به کتابخانه‌ی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای همه‌چیز با `bin/php` (ext-json و ext-pcre)
- scaffoldهای `scaffolds/router.php` و `scaffolds/response.php` برای ثبت مسیر
- قفل فایل (`flock`) برای افزایش اتمیک شمارنده‌ها
- تمام فایل‌ها با `declare(strict_types=1);`
- امنیت خط پایه: بدون `eval/exec/shell_exec/system/passthru/proc_open/popen`

## 3. مفهوم (Concept)
فرمت Prometheus متنی و ساده است: هر خط `metric_name value` و اختیاراً خطوط `# HELP` و `# TYPE`. دو نوع شاخص می‌سازیم:
- **Counter**: فقط افزایش (`requests_total`, `errors_total`)
- **Gauge**: مقدار لحظه‌ای (`memory_bytes`, `active_jobs`)
ذخیره‌سازی سبک: یک فایل JSON (نقشه‌ی نام→مقدار) در `var/metrics.json`؛ افزایش با قفل انحصاری و خواندن-نوشتن اتمیک انجام می‌شود. چون پردازش‌ها **ephemeral** هستند، state باید روی فایل باشد نه متغیر فرایند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| فایل JSON + flock | بدون وابستگی، ساده، قابل پشتیبان‌گیری | contention در concurrency بالا | ✅ انتخاب این Recipe |
| APCu | بسیار سریع | غیرقابل اتکا در فرایند ephemeral و CLI | ❌ |
| Redis/DB | مقیاس‌پذیر | وابستگی خارجی | ❌ |
| لاگ + تجمیع بعدی | تاریخچه دارد | تحلیل پیچیده‌تر | ⚠️ مکمل، نه جایگزین |

## 5. طراحی (Design)
- کلاس `Metrics` با متدهای `increment(name, by=1)`، `setGauge(name, value)` و `render(): string`.
- اعتبارسنجی نام متریک با whitelist: الگوی `[a-zA-Z_:][a-zA-Z0-9_:]*` (تضمین خروجی متنی سالم).
- `render()` برای هر متریک خط `# TYPE` و سپس مقدار می‌سازد.
- نام متریک هرگز از ورودی HTTP ساخته نمی‌شود؛ فقط کد داخلی نام می‌دهد و endpoint فقط `GET` است.

## 6. پیاده‌سازی (Implementation)

### گام ۱: کلاس Metrics — `src/Telemetry/Metrics.php`
```php
<?php
declare(strict_types=1);

namespace App\Telemetry;

final class Metrics
{
    public function __construct(private string $file) {}

    private function read(): array
    {
        if (!is_file($this->file)) return [];
        $raw = file_get_contents($this->file);
        return $raw === false ? [] : (json_decode($raw, true) ?: []);
    }

    /** اعتبارسنجی نام متریک با whitelist (تضمین خروجی متنی سالم) */
    private function validateName(string $name): void
    {
        if (preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*$/', $name) !== 1) {
            throw new \InvalidArgumentException('نام متریک نامعتبر است');
        }
    }

    /** خواندن-نوشتن اتمیک با قفل انحصاری */
    private function update(string $name, \Closure $fn): void
    {
        $fp = fopen($this->file . '.lock', 'c');
        if ($fp === false || !flock($fp, LOCK_EX)) {
            throw new \RuntimeException('قفل متریک ممکن نشد');
        }
        try {
            $data = $this->read();
            $data[$name] = $fn($data[$name] ?? null);
            file_put_contents($this->file, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public function increment(string $name, int $by = 1): void
    {
        $this->validateName($name);
        $this->update($name, fn ($v): int => (is_int($v) ? $v : 0) + $by);
    }

    public function setGauge(string $name, int|float $value): void
    {
        $this->validateName($name);
        $this->update($name, fn ($v): int|float => $value);
    }

    public function render(): string
    {
        $lines = [];
        foreach ($this->read() as $name => $value) {
            $lines[] = '# TYPE ' . $name . ' gauge';
            $lines[] = $name . ' ' . (is_int($value) || is_float($value) ? $value : 0);
        }
        return implode("\n", $lines) . "\n";
    }
}
```

### گام ۲: Endpoint — `public/metrics.php`
```php
<?php
declare(strict_types=1);

require __DIR__ . '/../src/Telemetry/Metrics.php';

use App\Telemetry\Metrics;

$m = new Metrics(__DIR__ . '/../var/metrics.json');
$m->setGauge('memory_bytes', memory_get_usage(true));
header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
echo $m->render();
```

### گام ۳: ثبت شمارنده در bootstrap (قبل از dispatch)
```php
<?php
declare(strict_types=1);

require __DIR__ . '/../src/Telemetry/Metrics.php';

use App\Telemetry\Metrics;

(new Metrics(__DIR__ . '/../var/metrics.json'))->increment('requests_total');
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S localhost:8080 public/index.php
curl -s localhost:8080/some-route
curl -s localhost:8080/metrics
```
خروجی انتظاری:
```
# TYPE requests_total gauge
requests_total 1
# TYPE memory_bytes gauge
memory_bytes 2097152
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- ذخیره‌سازی فایل با قفل برای concurrency بالا مناسب نیست؛ در ترافیک سنگین buffer یا sampling لازم می‌شود.
- پردازش‌ها ephemeral هستند؛ هیچ مقدار in-memory معنادار تلقی نمی‌شود.
- `pdo_sqlite` غایب است؛ اگر متریک را در DB می‌نویسید از MariaDB پورت 13306 استفاده کنید.
- endpoint متریک را از دید عمومی محدود کنید (توکن/شبکه‌ی داخلی)؛ داده‌های runtime افشاکننده هستند و بدون `flock` خواندن هم‌زمان مقدار نیمه‌نوشته می‌بیند.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (whitelist نام متریک، بدون اجرای ورودی کاربر)
- [ ] نوشتن اتمیک با flock انجام می‌شود

## 10. منابع و ارجاعات (References)
- php.net — `flock`: https://www.php.net/manual/en/function.flock.php
- php.net — `file_put_contents`: https://www.php.net/manual/en/function.file-put-contents.php
- php.net — `memory_get_usage`: https://www.php.net/manual/en/function.memory-get-usage.php
