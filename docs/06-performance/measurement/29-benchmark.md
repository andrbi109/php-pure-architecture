# P-29 — Benchmark

## 1. هدف (Purpose)
ساخت اسکریپت benchmark معتبر در PHP خالص: اندازه‌گیری با `hrtime(true)`، اجرای مکرر با **warmup** (دور ریختن اجراهای اول برای OPcache/JIT و کش‌های داخلی)، محاسبه‌ی آمار توصیفی (**median/p95**) به‌جای میانگین حساس به دنباله، و مقایسه‌ی نسبی چند پیاده‌سازی در یک جدول واحد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ — اجرا با `bin/php` (CLI benchmark: OPcache فقط با `-d opcache.enable_cli=1`)
- سند P-28 (Profiler دستی) برای مفاهیم hrtime

## 3. مفهوم (Concept)
- **Warmup**: اجراهای اول disk I/O، autoload و OPcache را گرم می‌کنند؛ بدون آن «اولین اجرا» آلوده و کند گزارش می‌شود. قانون این مخزن: ۱۰-۲۰ اجرای اول discard.
- **median و p95**: میانگین با outlierها (GC، صفحه‌بندی سیستم‌عامل) جابه‌جا می‌شود؛ median نماینده‌ی «حالت معمول» و p95 نماینده‌ی «بدترین حالت رایج» است. هر دو از نمونه‌های مرتب‌شده استخراج می‌شوند.
- **مقایسه‌ی نسبی**: اعداد مطلق در sandbox بی‌معنا هستند (نویز مجازیزاسیون)؛ تنها نسبت «A نسبت به پایه» بین پیاده‌سازی‌های یک اسکریپت واحد معتبر است.
- **GC و ثبات**: برای کدهای تخصیص‌محور، `gc_collect_cycles()` قبل از هر دور از نوسان کاذب جلوگیری می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| معیار آماری | مقاومت به outlier | هزینه‌ی محاسبه | گزارش | استفاده در Harness |
|---|---|---|---|---|
| mean | ضعیف | کم | یک عدد | گزارش نمی‌شود (گمراه‌کننده) |
| median | خوب | sort | حالت معمول | بله — ستون اصلی |
| p95 | عالی | sort | دنباله‌ی کوتاه | بله — ستون بدترین حالت |
| min | عالی | کم | سقف نظری | فقط برای اشاره |

مقایسه با جایگزین: ابزارهایی مثل phpbench خارج از سیاست Zero-Dependency هستند (ADR-0001)؛ Harness سبکِ زیر همان نیاز را در ~۶۰ خط پوشش می‌دهد. benchmark سرور/شبکه ابزار خارجی می‌خواهد (P-31) — آنجا Harness جایگاهی ندارد.

## 5. طراحی (Design)
- کلاس `Bench`: سازنده با `warmup` و `iterations`؛ متد `run(label, fn)` نمونه‌ها را با hrtime جمع می‌کند؛ `compare(cases)` پایه را نخستین case می‌گیرد و جدول نسبی چاپ می‌کند.
- خروجی هر case: median و p95 بر حسب میلی‌ثانیه‌ی نسبی + ضریب نسبت به پایه.
- آمار از نمونه‌ی مرتب‌شده: median = عنصر میانی؛ p95 = عنصر در اندیس `(int)(0.95 * (n-1))`.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Infra;

/** Harness سبک benchmark با warmup، median/p95 و جدول نسبی */
final class Bench
{
    public function __construct(
        private readonly int $warmup = 15,     // اجراهای دورریختنی (گرم کردن)
        private readonly int $iterations = 200, // نمونه‌های معتبر
    ) {}

    /** جمع‌آوری نمونه‌های زمان یک callable بر حسب نانوثانیه */
    public function samples(callable $fn): array
    {
        for ($i = 0; $i < $this->warmup; $i++) { $fn(); } // warmup — discard
        $samples = [];
        for ($i = 0; $i < $this->iterations; $i++) {
            gc_collect_cycles();                 // حذف نوسان GC از نمونه‌ها
            $t0 = hrtime(true);
            $fn();
            $samples[] = hrtime(true) - $t0;
        }
        sort($samples);
        return $samples;
    }

    /** median و p95 از نمونه‌ی مرتب‌شده — خروجی نانوثانیه */
    public function stats(array $sorted): array
    {
        $n = count($sorted);
        return [
            'median' => $sorted[intdiv($n, 2)],
            'p95'    => $sorted[(int) floor(0.95 * ($n - 1))],
        ];
    }

    /** مقایسه‌ی چند پیاده‌سازی؛ نخستین case پایه = 1.00x */
    public function compare(array $cases): array
    {
        $rows = [];
        $base = null;
        foreach ($cases as $label => $fn) {
            $s = $this->stats($this->samples($fn));
            $base ??= $s['median']; // پایه: median نخستین پیاده‌سازی
            $rows[$label] = [
                'median_x' => $s['median'] / $base,
                'p95_x'    => $s['p95'] / $base,
            ];
        }
        return $rows;
    }
}
```

## 7. مثال استفاده (Usage)
مقایسه‌ی دو پیاده‌سازی واقعی (حلقه‌ی count-داخل-شرط در برابر بیرون کشیدن count):
```php
<?php
declare(strict_types=1);
require __DIR__ . '/bench.php'; // کلاس بالا
$b = new Pure\Infra\Bench(warmup: 15, iterations: 300);
$data = range(1, 5000);
$rows = $b->compare([
    'count-in-loop'  => function () use ($data) {
        $sum = 0; for ($i = 0; $i < count($data); $i++) { $sum += $data[$i]; } return $sum;
    },
    'cached-count'   => function () use ($data) {
        $sum = 0; $n = count($data); for ($i = 0; $i < $n; $i++) { $sum += $data[$i]; } return $sum;
    },
]);
printf("%-14s %8s %8s\n", 'case', 'median', 'p95');
foreach ($rows as $k => $r) { printf("%-14s %7.2fx %7.2fx\n", $k, $r['median_x'], $r['p95_x']); }
```
اجرای با OPcache در CLI: `bin/php -d opcache.enable_cli=1 bench-example.php`
خروجی انتظاری (نسبی — اعداد مطلق sandbox بی‌معناست؛ فقط نسبت معتبر است):
```
case             median      p95
count-in-loop     1.00x    1.00x
cached-count      0.55x    0.60x
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- نتیجه‌ی هر اجرای sandbox فقط در همان اجرا معتبر است؛ بین نشست‌ها مقایسه نکنید (پردازش‌ها ephemeral).
- benchmark کدهای وابسته به I/O خارجی (DB/شبکه) پرنویز است — آنجا از p95 و تکرار بیشتر استفاده کنید.
- JIT/OPcache در CLI پیش‌فرض خاموش است؛ مقایسه‌ی «کد تفسیرشده» با «کد تولیدی» را مخلوط نکنید.
- اندازه‌ی خود Harness کوچک ولی صفر نیست؛ برای spanهای خیلی کوتاه (<۱µs) نسبت‌ها کم‌دقت‌اند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] warmup الزامی و گزارش فقط نسبی (median/p95)

## 10. منابع و ارجاعات (References)
- php.net — hrtime: https://www.php.net/manual/en/function.hrtime.php
- php.net — gc_collect_cycles: https://www.php.net/manual/en/function.gc-collect-cycles.php
- php.net — OPcache پیکربندی CLI: https://www.php.net/manual/en/opcache.configuration.php
