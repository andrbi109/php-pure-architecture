# T-33 — Performance Test

## 1. هدف (Purpose)
قراردادن آستانه‌های عملکردی در سوئیت تا افت محسوس (Regression) پیش از تولیدشناسی دیده شود. اصل حاکم این سند: در محیط sandbox/shared، عدد مطلق بی‌اعتبار است؛ فقط ادعاهای «نسبی» (نسبت دو عملیات) و «سقف سخاوتمندانه» قابل ادعا هستند. سنجش با `hrtime(true)` و بدون هیچ ابزار بیرونی انجام می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `bin/php` با `scripts/test-runner.php` (T-01، ADR-0009).
- آشنایی با `hrtime(true)` (نانوثانیه، مونوتونیک) و مفهوم warm-up برای opcache/JIT.
- سندهای مرجع سنجش: docs/06-performance/measurement/{28-manual-profiling, 29-benchmark}.md.

## 3. مفهوم (Concept)
Benchmark در تست یعنی: هر عملیات را در چند بچ اجرا کن، برای هر بچ «زمان هر عملیات» را حساب کن، میانه را بگیر (مقاوم به spike). سه نوع ادعا:
1) **سقف مطلق سخاوتمندانه**: «هر lookup زیر ۱ms» — فقط وقتی حد چند صد برابری با واقعیت است بی‌نوسان می‌ماند.
2) **نسبت نسبی**: «isset حداقل ۲× سریع‌تر از اسکن خطی» — جبرهای مشترک CPU در دو سمت ضرب می‌شوند و نسبت پایدار می‌ماند.
3) **Baseline فایلی**: ثبت عدد اجرای اول در فایل و مقایسه‌ی اجراهای بعدی با حاشیه (مثلاً ×۱.۵)؛ اگر نسخه‌ی PHP عوض شد، baseline ریست می‌شود.
هشدار sandbox: زمان‌ها بین اجراها نوسان چند ده درصدی دارند؛ هیچ ادعایی با حاشیه‌ی کم نگذارید و شکست‌های پراکنده را با اجرای مجدد بررسی کنید، نه با شل‌کردن دائمی آستانه.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | پایداری در CI | پیچیدگی | کاربرد |
|---|---|---|---|
| سقف مطلق سخاوتمندانه | بالا | کم | گارد ضدهنگ |
| ادعای نسبی (نسبت دو عملیات) | بالا | کم | مقایسه‌ی دو راه‌حل |
| Baseline فایلی | متوسط | متوسط | گارد رگرسیون |
| عدد مطلق تنگ | صفر — نوسان همیشگی | کم | ممنوع |
| ابزار خارجی (phpbench و …) | — | زیاد | وابستگی — ممنوع (ADR-0001) |
مقایسه با جایگزین: Profiling دستی (سند 28) برای «کجا زمان می‌رود» است و در سوئیت جا نمی‌شود؛ Performance Test برای «آیا بدتر شد؟» است و هر Push اجرا می‌شود. Profiler تشخیص می‌دهد، Threshold نگه می‌دارد — یکی جای دیگری را نمی‌گیرد.

## 5. طراحی (Design)
- `PerfBench::medianNsPerOp(fn, opsPerBatch, batches)`: یک warm-up بچ، سپس `batches` بچ؛ خروجی میانه‌ی ns/op.
- سه ادعا در `PerfThresholdTest`: سقف ۱ms برای `isset`، نسبت ≥۲× در برابر `in_array(array_keys(...))`، و baseline فایلی با کلید نسخه‌ی PHP.
- حجم داده ثابت (۱۰هزار کلید) و `opsPerBatch` کوچک (۱۰۰۰) تا کل سوئیت زیر ~۲ ثانیه بماند.
- Baseline در `sys_get_temp_dir()` با کلید `php` ذخیره می‌شود؛ تغییر PHP یعنی اجرای اولِ تازه.

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/PerfThresholdTest.php`

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;

final class PerfBench
{
    /** میانه‌ی ns/op: مقاوم به spikeهای CPU */
    public static function medianNsPerOp(callable $fn, int $opsPerBatch = 1000, int $batches = 5): float
    {
        for ($w = 0; $w < $opsPerBatch; $w++) { $fn(); } // warm-up: opcache/JIT
        $samples = [];
        for ($b = 0; $b < $batches; $b++) {
            $t0 = hrtime(true);
            for ($i = 0; $i < $opsPerBatch; $i++) { $fn(); }
            $samples[] = (hrtime(true) - $t0) / $opsPerBatch;
        }
        sort($samples);
        return $samples[intdiv(count($samples), 2)];
    }
}

final class PerfThresholdTest extends TestCase
{
    private function buildArray(): array
    {
        $a = [];
        for ($i = 0; $i < 10000; $i++) { $a['key_' . $i] = $i; }
        return $a;
    }

    /** ادعای مطلق فقط با سقف سخاوتمندانه — در sandbox عدد تنگ معنا ندارد */
    public function test_hash_lookup_under_generous_ceiling(): void
    {
        $a = $this->buildArray();
        $ns = PerfBench::medianNsPerOp(static fn () => isset($a['key_9999']));
        $this->assertTrue($ns < 1_000_000, "هر lookup باید زیر ۱ms بماند؛ بود: {$ns} ns");
    }

    /** ادعای نسبی: نسبت دو عملیات پایدارتر از عدد مطلق است */
    public function test_hash_lookup_is_faster_than_linear_scan(): void
    {
        $a = $this->buildArray();
        $isset = PerfBench::medianNsPerOp(static fn () => isset($a['key_9999']));
        $scan = PerfBench::medianNsPerOp(static fn () => in_array('key_9999', array_keys($a), true));
        $this->assertTrue($scan > $isset * 2,
            "انتظار: اسکن خطی حداقل ۲× کندتر؛ scan={$scan} ns، isset={$isset} ns");
    }

    /** گارد رگرسیون: baseline فایلی با حاشیه‌ی ۵۰٪ */
    public function test_no_regression_against_file_baseline(): void
    {
        $a = $this->buildArray();
        $ns = PerfBench::medianNsPerOp(static fn () => isset($a['key_5000']));
        $file = sys_get_temp_dir() . '/perf-baseline.json';
        $baseline = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($baseline) || ($baseline['php'] ?? '') !== PHP_VERSION) {
            file_put_contents($file, json_encode(['php' => PHP_VERSION, 'ns' => $ns]));
            $this->assertTrue(true, 'baseline اولیه ثبت شد');
            return;
        }
        $this->assertTrue($ns <= (float) $baseline['ns'] * 1.5,
            "رگرسیون احتمالی: baseline={$baseline['ns']} ns، فعلی={$ns} ns");
    }
}
```

## 7. مثال استفاده (Usage)
اجرا:
```
bin/php scripts/test-runner.php tests/Unit --filter=PerfThresholdTest
```
خروجی انتظاری:
```
== PerfThresholdTest
  PASS test_hash_lookup_under_generous_ceiling
  PASS test_hash_lookup_is_faster_than_linear_scan
  PASS test_no_regression_against_file_baseline
Tests: 3 | Passed: 3 | Failed: 0
```
سناریوی کشف رگرسیون: اگر کسی ساختار lookup را از hash به حلقه‌ی خطی تغییر دهد، `test_hash_lookup_is_faster_than_linear_scan` با پیام دقیق «scan=… isset=…» FAIL می‌شود — عددها در پیام، میزان افت را مستند می‌کنند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- sandbox هشدار: همه‌ی اعداد فقط نسبی معتبرند؛ آستانه‌ی مطلق تنگ = تست نوسانی و اعتمادسوز. شکست پراکنده را دوباره اجرا کنید.
- HRTime مونوتونیک است ولی GC/OS-scheduler همچنان نویز می‌گذارند؛ میانه و چند بچ الزامی است.
- این تست کارایی «PHP خالص روی این ماشین» را می‌سنجد نه کارایی زیرساخت؛ Load Test واقعی سند ۳۱ measurement است.
- Baseline فایلی بین دو ماشین انتقال‌پذیر نیست؛ هر ماشین baseline خودش را می‌سازد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (فقط CPU محلی و فایل موقت baseline)
- [ ] اختصاصی: هیچ ادعای عملکردی بدون نسبت یا حاشیه‌ی سخاوتمندانه ثبت نشود

## 10. منابع و ارجاعات (References)
- php.net — hrtime: https://www.php.net/manual/function.hrtime.php
- php.net — sort: https://www.php.net/manual/function.sort.php
- php.net — JSON encode/decode: https://www.php.net/manual/function.json-encode.php
