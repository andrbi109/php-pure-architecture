# P-30 — Memory Profiling

## 1. هدف (Purpose)
شناسایی مصرف حافظه و **نشت حافظه (Memory Leak)** در اسکریپت‌های طولانی (Worker صف، پردازش دسته‌ای، CLI daemon) با `memory_get_usage()` و `memory_get_peak_usage()`؛ ساخت snapshotهای مقایسه‌پذیر و گزارش diff برای پیدا کردن کدی که حافظه «فقط جمع می‌کند».

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ — اجرا با `bin/php`
- سند P-28 (Profiler دستی) برای الگوی start/stop؛ P-35 برای نشت در Worker صف

## 3. مفهوم (Concept)
- **memory_get_usage(true)**: حافظه‌ی واقعی تخصیص‌شده از سیستم‌عامل (real)؛ **memory_get_usage()**: حافظه‌ی مصرفی Zend MM از دید PHP (internal). برای ردیابی نشت، internal دقیق‌تر است و real برای سقف فرایند.
- **Peak**: `memory_get_peak_usage()` سقف لحظه‌ای را نشان می‌دهد — عددی که `memory_limit` با آن برخورد می‌کند؛ بهینه‌سازی قله (مثلاً chunking نتایج query) مهم‌تر از مصرف پایه است.
- **الگوی نشت در PHP**: متغیرهای استاتیک/کلاس که آرایه‌ها را انباشته می‌کنند، closureهای گرفته‌شده در event listenerها، و حلقه‌های طولانی که نتیجه‌ها را unset نمی‌کنند. PHP بعد از پایان درخواست همه را آزاد می‌کند — نشت فقط در فرایندهای طولانی‌عمر (CLI/FPM با `request_terminate_timeout` بلند) جدی است.
- **Snapshot diff**: دو نقطه‌ی زمانی را با `memory_get_usage` ثبت و تفریق می‌کنیم؛ رشد مثبتِ تکرارشونده در هر دور حلقه = نشت.

## 4. تحلیل گزینه‌ها (Trade-offs)

| ابزار | دقت | overhead | خروجی | کاربرد |
|---|---|---|---|---|
| snapshot diff (این سند) | سطح بخش کد | تقریباً صفر | جدول دلتا | تولید، پیدا کردن نشت منطقی |
| `memory_get_peak_usage` | قله | صفر | یک عدد | تنظیم memory_limit / chunking |
| Xdebug Trace (P-32) | هر تابع | سنگین، فقط dev | فایل trace | تحلیل عمیق گلوگاه حافظه |
| xdebug_info + gc | سطح cycles | متوسط | شمارش cycle | کشف چرخه‌های release نشده |

مقایسه با جایگزین: ابزارهای خارجی (Blackfire، memprof) خارج از سیاست Zero-Dependency هستند (ADR-0001)؛ snapshot diff با دو فراخوانی بومی همین نیاز عملیاتی را پوشش می‌دهد.

## 5. طراحی (Design)
- کلاس `MemoryWatch`: `snapshot(label)` شماره‌ها را در برچسب ثبت می‌کند؛ `diff($from, $to)` دلتای usage/peak را می‌دهد؛ `leakCheck(callable, rounds)` حافظه‌ی قبل/بعد از N دور را می‌سنجد و رشد میانگین هر دور را گزارش می‌کند.
- گزارش بر حسب KB با یک فرمت‌کننده‌ی کوچک؛ مقادیر نسبی معتبرند، مطلق نه.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Infra;

/** ردیاب حافظه با snapshot و diff برای کشف نشت */
final class MemoryWatch
{
    /** @var array<string, array{usage:int, real:int, peak:int}> */
    private array $marks = [];

    /** ثبت یک نقطه‌ی زمانی با برچسب */
    public function snapshot(string $label): void
    {
        $this->marks[$label] = [
            'usage' => memory_get_usage(),        // Zend MM — برای نشت
            'real'  => memory_get_usage(true),    // واقعی از OS
            'peak'  => memory_get_peak_usage(),   // قله‌ی مصرف
        ];
    }

    /** دلتای دو snapshot — آرایه‌ای از تفاوت‌ها (بایت) */
    public function diff(string $from, string $to): array
    {
        if (!isset($this->marks[$from], $this->marks[$to])) {
            throw new \InvalidArgumentException('snapshot ناموجود');
        }
        $a = $this->marks[$from]; $b = $this->marks[$to];
        return [
            'usage_delta' => $b['usage'] - $a['usage'],
            'real_delta'  => $b['real'] - $a['real'],
            'peak_delta'  => $b['peak'] - $a['peak'],
        ];
    }

    /** کاشت مظنون: اجرای fn به تعداد rounds و سنجش رشد حافظه در هر دور */
    public function leakCheck(callable $fn, int $rounds = 100): array
    {
        gc_collect_cycles();
        $start = memory_get_usage();
        for ($i = 0; $i < $rounds; $i++) { $fn(); }
        gc_collect_cycles(); // چرخه‌های آزادشدنی حذف شوند؛ باقی‌مانده = نشت منطقی
        $end = memory_get_usage();
        $grown = $end - $start;
        return [
            'per_round_bytes' => intdiv($grown, max(1, $rounds)), // رشد میانگین هر دور
            'verdict' => $grown > 1024 ? 'LEAK-SUSPECT' : 'OK',   // آستانه: 1KB
        ];
    }

    /** گزارش جدولی snapshotها بر حسب KB */
    public function report(): array
    {
        $rows = [];
        foreach ($this->marks as $label => $m) {
            $rows[] = sprintf("%-24s usage=%6.1fKB peak=%6.1fKB", $label, $m['usage'] / 1024, $m['peak'] / 1024);
        }
        return $rows;
    }
}
```

## 7. مثال استفاده (Usage)
کشف نشت کلاسیک: انباشت آرایه در static:
```php
<?php
declare(strict_types=1);
require __DIR__ . '/memory-watch.php';
$w = new Pure\Infra\MemoryWatch();
$leaky = function () { static $bag = []; $bag[] = str_repeat('x', 2048); }; // نشت آگاهانه
$clean = function () { $tmp = str_repeat('x', 2048); unset($tmp); };       // سالم
var_dump($w->leakCheck($clean, 500)); // ['per_round_bytes' => ~0, 'verdict' => 'OK']
var_dump($w->leakCheck($leaky, 500)); // ['per_round_bytes' => ~2048, 'verdict' => 'LEAK-SUSPECT']
$w->snapshot('before'); array_map('strrev', array_fill(0, 5000, 'payload'));
$w->snapshot('after');
foreach ($w->report() as $line) { echo $line, "\n"; }
print_r($w->diff('before', 'after'));
```
خروجی انتظاری (نسبی):
```
array(2) { ["per_round_bytes"]=> int(0) ["verdict"]=> string(2) "OK" }
array(2) { ["per_round_bytes"]=> int(2048) ["verdict"]=> string(12) "LEAK-SUSPECT" }
before   usage=  380.0KB peak=  380.0KB
after    usage= 1500.0KB peak= 1500.0KB
usage_delta≈1120000  peak_delta≈1120000
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- snapshot diff «کجا» را تقریبی می‌گوید، «چرا» را نه؛ برای تحلیل دقیق در dev از Xdebug Trace (P-32) استفاده کنید.
- OPcache/JIT و interned stringها رفتار حافظه را بین CLI و FPM متفاوت می‌کنند؛ مقایسه فقط درون یک SAPI معتبر است.
- آستانه‌ی 1KB در leakCheck عددی تجربی است؛ برای Workerهای واقعی نسبت به حجم payload تنظیم شود.
- در FPM مصرف قله را باید در لاگ سرور هم پایش کرد (پردازش‌های ephemeral اند).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] گزارش فقط نسبی؛ سنجش نشت با gc_collect_cycles دوگانه

## 10. منابع و ارجاعات (References)
- php.net — memory_get_usage: https://www.php.net/manual/en/function.memory-get-usage.php
- php.net — memory_get_peak_usage: https://www.php.net/manual/en/function.memory-get-peak-usage.php
- php.net — Garbage Collection: https://www.php.net/manual/en/features.gc.php
