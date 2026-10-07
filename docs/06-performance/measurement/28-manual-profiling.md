# P-28 — Profiling دستی

## 1. هدف (Purpose)
اندازه‌گیری زمان بخش‌های کد درون خودِ برنامه، بدون ابزار خارجی: با `hrtime(true)` (مونوتونیک، نانوثانیه) به‌جای `microtime(true)` (واقع‌گرا، شناور) و ثبت بازه‌ها در یک Profiler سبک برای یافتن گلوگاه‌های Controller/Template/Query. پیاده‌سازی کامل: C-57 (`Pure\Infra\Profiler`)؛ این سند نسخه‌ی آموزشیِ متمرکز را می‌سازد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ (hrtime از PHP 7.3) — اجرا با `bin/php`
- آشنایی با C-57 (Profiler کامل با لاگ Query) و C-44 (Logger) برای هشدارهای stop ناهماهنگ

## 3. مفهوم (Concept)
- **hrtime(true)**: تایم‌استمپ مونوتونیک با دقت نانوثانیه؛ به تنظیم ساعت سیستم و NTP وابسته نیست — تنها انتخاب درست برای اندازه‌گیری «مدت زمان».
- **microtime(true)**: زمان دیواری به‌صورت شناور (میلی‌ثانیه با دقت وابسته به پلتفرم)؛ برای timestamp واقعی مناسب است، نه مقایسه‌ی بازه‌ها — جهش NTP دو اندازه‌گیری را ناسازگار می‌کند.
- **Profiler دستی**: شروع/پایان span با نام؛ تو در تو با پشته؛ گزارش مرتب‌شده نزولی تا گلوگاه بالای فهرست دیده شود. نمونه‌برداری همیشگی هزینه دارد — در production فقط با فلگ محیطی فعال شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| ابزار | دقت | مونوتونیک؟ | هزینه‌ی فراخوانی | خروجی | کاربرد |
|---|---|---|---|---|---|
| `hrtime(true)` | نانوثانیه (int) | بله | کم‌ترین | نانوثانیه | اندازه‌گیری بازه — استاندارد این مخزن |
| `microtime(true)` | ~میکروثانیه (float) | خیر | کم | ثانیه‌ی شناور | timestamp واقعی، سازگاری قدیمی |
| Profiler دستی (C-57) | همان hrtime | بله | چند array push | جدول spans | یافتن گلوگاه بخش‌ها |
| Xdebug Profiler (P-32) | سطح تابع | بله | سنگین (فقط dev) | cachegrind | تحلیل کامل، هرگز production |

مقایسه با جایگزین: ابزار خارجی (Xdebug/blackfire) کل برنامه را پوشش می‌دهد ولی overhead و setup دارد؛ profiling دستی جراحیِ هدفمند است — چاقو، نه چکش.

## 5. طراحی (Design)
- کلاس `Stopwatch` با سه متد: `start(name)`، `stop(name)`، و `time(name, fn)` برای بستن span با try/finally.
- spanها در آرایه‌ی خطی با `level` برای تودرتویی؛ `report()` مرتب‌سازی نزولی بر اساس مدت.
- همه‌ی مقادیر با `hrtime(true)` و تفریق int — بدون float drift.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Infra;

/** Profiler سبک مبتنی بر hrtime — نسخه‌ی آموزشی؛ نسخه‌ی کامل: C-57 */
final class Stopwatch
{
    /** @var array<int, array{name:string, ns:int, level:int, started:bool}> */
    private array $spans = [];
    private int $level = 0;

    /** آغاز یک span نام‌دار */
    public function start(string $name): void
    {
        $this->spans[] = ['name' => $name, 'ns' => hrtime(true), 'level' => $this->level, 'started' => true];
        $this->level++;
    }

    /** پایان span — مدت به نانوثانیه ثبت می‌شود */
    public function stop(string $name): void
    {
        $this->level = max(0, $this->level - 1);
        for ($i = count($this->spans) - 1; $i >= 0; $i--) {
            if ($this->spans[$i]['name'] === $name && $this->spans[$i]['started']) {
                $this->spans[$i]['ns'] = hrtime(true) - $this->spans[$i]['ns'];
                $this->spans[$i]['started'] = false;
                return;
            }
        }
        trigger_error("Stopwatch: span '$name' بدون start بسته شد", E_USER_WARNING);
    }

    /** اجرای fn داخل span و بازگشت نتیجه — حتی در خطا span بسته می‌شود */
    public function time(string $name, callable $fn): mixed
    {
        $this->start($name);
        try {
            return $fn();
        } finally {
            $this->stop($name);
        }
    }

    /** گزارش مرتب‌شده نزولی: [name, ms, level] */
    public function report(): array
    {
        $rows = [];
        foreach ($this->spans as $s) {
            if ($s['started']) { continue; } // span بازمانده ناقص — گزارش نمی‌شود
            $rows[] = ['name' => $s['name'], 'ms' => $s['ns'] / 1e6, 'level' => $s['level']];
        }
        usort($rows, fn($a, $b) => $b['ms'] <=> $a['ms']);
        return $rows;
    }
}
```

## 7. مثال استفاده (Usage)
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/logger.php';
$sw = new Pure\Infra\Stopwatch();
foreach (range(1, 5) as $_) { $sw->time('warmup.loop', fn() => usleep(1000)); } // warmup — discard
$sw->time('controller', function () use ($sw) {
    $sw->time('db.query', fn() => usleep(2000));
    $sw->time('template.render', fn() => usleep(800));
});
foreach ($sw->report() as $r) {
    printf("%s%.1f ms  %s\n", str_repeat('  ', $r['level']), $r['ms'], $r['name']);
}
```
خروجی انتظاری:
```
  controller  3.0 ms
    db.query  2.1 ms
    template.render  0.9 ms
```
جدول دقت (مقایسه‌ی رفتاری — نسبی):
| معیار | hrtime(true) | microtime(true) |
|---|---|---|
| نوع خروجی | int نانوثانیه | float ثانیه |
| مونوتونیک | بله (ایمن از NTP) | خیر |
| خطای انباشت float | ندارد | دارد در تفریق‌های متوالی |
| توصیه | تمام benchmarkهای این مخزن | فقط timestamp دیواری |

## 8. محدودیت‌ها و هشدارها (Limitations)
- خودِ profiler هزینه دارد؛ نتیجه‌ی نسبی معتبر است نه مطلق (اعداد مطلق در sandbox بی‌معنا).
- span باز‌مانده در پایان درخواست = نشانه‌ی مسیر خطا — در C-57 لاگ می‌شود.
- profiling همیشگی در production ممنوع؛ با feature flag محیط dev فقط (C-52).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] همه‌ی اندازه‌گیری‌ها با hrtime مونوتونیک (بدون NTP skew)

## 10. منابع و ارجاعات (References)
- php.net — hrtime: https://www.php.net/manual/en/function.hrtime.php
- php.net — microtime: https://www.php.net/manual/en/function.microtime.php
- C-57 (Profiler کامل) و C-44 (Logger) در همین مخزن
