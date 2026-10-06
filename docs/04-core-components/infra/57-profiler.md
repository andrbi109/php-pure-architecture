# C-57 — Profiler سبک

## 1. هدف (Purpose)
ثبت زمان‌بندی بخش‌های برنامه (Controller، Template، Cache و…) به‌همراه Queryهای دیتابیس با یک Profiler سبکِ بدون وابستگی و تولید گزارش جدولی خوانا برای یافتن گلوگاه‌ها؛ خروجی هم در CLI قابل چاپ است و هم ورودی C-56 (Toolbar).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ (hrtime از 7.3 موجود است)؛ اجرا با `bin/php`
- scaffold `logger.php` (Pure\Logging\Logger) برای هشدارهای stop ناهماهنگ
- scaffold `repository.php` تا هنگام اجرای هر Query متد `recordQuery` صدا زده شود

## 3. مفهوم (Concept)
دو نوع داده جمع می‌شود: **Section** با `start(name)` و `stop(name)` (بخش‌های تودرتو با پشته مدیریت می‌شوند و زمان هر سطح جدا ثبت می‌گردد) و **Query** با `recordQuery(sql, ms)` (متن Query نرمال‌سازی و برش می‌خورد تا لاگ امن و خوانا بماند؛ بدون مقدار پارامترها).
زمان پایه `hrtime(true)` است: عدد صحیح نانوثانیه با مبدأ ثابت و ماهیت مونوتونیک — تغییر ساعت سیستم (NTP) روی نتایج اثر ندارد و در جمع‌های طولانی خطای float انباشته نمی‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| معیار | hrtime(true) | microtime(true) |
|---|---|---|
| نوع داده | int نانوثانیه | float ثانیه |
| مونوتونیک | ✅ همیشه | ❌ وابسته به ساعت سیستم |
| دقت عملی | نانوثانیه؛ برای بخش‌های کوتاه دقیق | میکروثانیه؛ ریسک jump با NTP |
| جمع‌زنی طولانی | بدون خطای float | خطای دقت انباشته ممکن |
| سازگاری | PHP 7.3+ | همه نسخه‌ها |

مقایسه با جایگزین: Xdebug/Blackfire گزارش تابع‌به‌تابع می‌دهند اما به اکستنشن بیرونی و تنظیم ini نیاز دارند و در Production ممنوع‌اند؛ `microtime(true)` فقط برای کدهای legacy نگه داشته می‌شود.

## 5. طراحی (Design)
- کلاس نهایی `Pure\Infra\Profiler` با API: `start` / `stop` / `recordQuery` / `report` / `reset`.
- پشته‌ای از `['name','start_ns']` برای تو در تویی؛ `stop` ناهماهنگ فقط هشدار لاگ می‌دهد (بدون استثنا) تا جریان اصلی نشکند.
- SQL نرمال می‌شود (فشرده‌سازی فاصله‌ها، برش ۱۲۰ نویسه، بدون مقدار پارامترها) و گزارش جدولی می‌دهد: نام، زمان ms، درصد، تعداد + لیست Queryها.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

namespace Pure\Infra;

use Pure\Logging\Logger;

/** Profiler سبک — زمان‌بندی بخش‌ها و Queryها با hrtime(true). */
final class Profiler
{
    /** @var array<string,array{total_ns:int,count:int}> */
    private array $sections = [];
    /** @var list<array{sql:string,ms:float}> */
    private array $queries = [];
    /** @var list<array{name:string,start_ns:int}> پشته بخش‌های باز */
    private array $stack = [];
    private int $runStartNs;

    public function __construct(private readonly ?Logger $logger = null)
    {
        $this->runStartNs = hrtime(true); // مبدأ کل اجرا
    }

    /** شروع بخش؛ تو در تو مجاز است. */
    public function start(string $name): void
    {
        $this->sections[$name]['total_ns'] ??= 0;
        $this->sections[$name]['count']    ??= 0;
        $this->stack[] = ['name' => $name, 'start_ns' => hrtime(true)];
    }

    /** پایان بخش؛ نامنطبق فقط هشدار می‌دهد و پشته متعادل می‌ماند. */
    public function stop(string $name): void
    {
        $open = array_pop($this->stack);
        if ($open === null || $open['name'] !== $name) {
            $this->logger?->warning('Profiler.stop نامنطبق', [
                'expected' => $open['name'] ?? '-', 'got' => $name,
            ]);
            if ($open !== null) { $this->stack[] = $open; } // بازگرداندن تعادل پشته
            return;
        }
        $this->sections[$name]['total_ns'] += hrtime(true) - $open['start_ns'];
        ++$this->sections[$name]['count'];
    }

    /** ثبت Query اجراشده (زمان به میلی‌ثانیه)؛ بدون مقدار پارامترها. */
    public function recordQuery(string $sql, float $ms): void
    {
        $clean = mb_substr(trim((string) preg_replace('/\s+/', ' ', $sql)), 0, 120);
        $this->queries[] = ['sql' => $clean, 'ms' => $ms];
    }

    /** گزارش جدولی متنی برای CLI / لاگ / Toolbar. */
    public function report(): string
    {
        $totalMs = (hrtime(true) - $this->runStartNs) / 1e6;
        $lines = [sprintf('| %-22s | %11s | %8s | %5s |', 'SECTION', 'MS', 'PCT', 'COUNT')];
        foreach ($this->sections as $name => $s) {
            $ms  = $s['total_ns'] / 1e6;
            $pct = $totalMs > 0.0 ? sprintf('%6.1f%%', $ms / $totalMs * 100) : '   0.0%';
            $lines[] = sprintf('| %-22s | %11.3f | %8s | %5d |', $name, $ms, $pct, $s['count']);
        }
        $qMs = array_sum(array_column($this->queries, 'ms'));
        $lines[] = sprintf('total %.3f ms | queries %d (%.1f ms)', $totalMs, count($this->queries), $qMs);
        foreach ($this->queries as $i => $q) {
            $lines[] = sprintf('  Q%02d [%7.2f ms] %s', $i + 1, $q['ms'], $q['sql']);
        }
        return implode("\n", $lines);
    }

    public function reset(): void
    {
        $this->sections = []; $this->queries = []; $this->stack = [];
        $this->runStartNs = hrtime(true);
    }
}
```

## 7. مثال استفاده (Usage)
فایل `bin/demo-profiler.php`:
```php
<?php
declare(strict_types=1);
use Pure\Infra\Profiler;

$p = new Profiler();
$p->start('controller');
usleep(30000);                 // شبیه‌سازی منطق
$p->recordQuery('SELECT * FROM users WHERE id = ?', 2.4);
$p->start('view'); usleep(12000);
$p->stop('view');
$p->stop('controller');
echo $p->report(), PHP_EOL;
```
اجرا: `bin/php bin/demo-profiler.php` — خروجی انتظاری (حدودی):
```
| controller             |     43.210 |   75.0% |     1 |
| view                   |     14.402 |   25.0% |     1 |
total 57.615 ms | queries 1 (2.4 ms)
  Q01 [   2.40 ms] SELECT * FROM users WHERE id = ?
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- اندازه‌گیری wall-clock است؛ زمان CPU و IO جدا نمی‌شود و سربار خود Profiler (دو فراخوانی hrtime در هر بخش) در حلقه‌های داغ باید درشت‌بخشی شود.
- در Production به‌صورت پیش‌فرض خاموش نگه دارید؛ اگر لازم شد فقط نمونه‌گیری و فقط برای IP مجاز (C-56).
- Queryها بدون مقدار پارامتر و با برش ۱۲۰ نویسه ثبت می‌شوند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون لاگ مقدار پارامترها، بدون توابع ممنوعه)
- [ ] زمان‌بندی مونوتونیک با hrtime
- [ ] مقاوم در برابر stop ناهماهنگ (بدون استثنا)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hrtime.php — مرجع اصلی زمان‌بندی
- https://www.php.net/manual/en/function.microtime.php — جایگزین legacy
- https://www.php.net/manual/en/function.array-column.php — جمع زمان Queryها
- ارجاع درونی: C-56 (Toolbar)، scaffolds/logger.php و repository.php
