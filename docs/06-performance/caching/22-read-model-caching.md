# P-22 — Read Model Caching

## 1. هدف (Purpose)
کش کردن نتایج کوئری‌های سنگین خواندنی (گزارش‌ها، aggregationها) به‌عنوان Read Model؛
گزارش فروش دوره‌ای به‌عنوان نمونه‌ی کامل، با invalidation رویدادمحور و جدول benchmark نسبی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`؛ افزونه‌ی `SQLite3` برای داده‌ی نمونه.
- scaffoldها: `scaffolds/repository.php` و `scaffolds/cache.php`؛ سندهای مکمل: P-17 (ضد stampede) و P-16.

## 3. مفهوم (Concept)
در سمت خواندن (CQRS سبک)، مدل آماده‌ی خودش را داریم: نتیجه‌ی aggregationها به‌شکل
آرایه/JSON کش می‌شود و پس از رویداد نوشتن (ثبت سفارش) invalidation می‌شود. سه سیاست:
- **TTL خالص**: ساده؛ داده تا TTL کهنه است.
- **رویدادمحور/ترکیبی**: پس از نوشتن، نسخه‌ی گروه bump می‌شود (الگوی P-17) + TTL سقف‌دار برای اطمینان.

## 4. تحلیل گزینه‌ها (Trade-offs)

| سیاست | تازگی | پیچیدگی | بازده نسبی (کوئری سنگین) |
|---|---|---|---|
| بدون کش | کامل | — | ۱× (خط پایه) |
| TTL ۱۲۰s | تا ۱۲۰s کهنه | کم | ~۰٫۰۰۱×–۰٫۰۱× |
| رویدادمحور | تا لحظه‌ی نوشتن | متوسط | ~۰٫۰۰۱×–۰٫۰۱× |
| کش درون‌درخواستی | فقط همان request | صفر | ~۱× (بی‌اثر بین درخواست‌ها) |

جایگزین مقایسه‌شده: جدول خلاصه‌ی از پیش‌محاسبه‌شده (materialized summary) — خواندن آن
از کش هم سریع‌تر است ولی نگهداری آن با هر نوشتن گران می‌شود؛ کش برای بار خواندن نامتقارن بهتر است.

## 5. طراحی (Design)
- `SalesReportService::daily($days)`: کوئری GROUP BY روز + پس‌پردازش گزارش؛ کش با کلید نسخه‌دار.
- `invalidate()`: پس از ثبت سفارش صدا زده می‌شود؛ نسخه‌ی گروه bump می‌شود و کلیدهای قدیمی فانی می‌شوند.
- اندازه‌گیری: گزارش سرد (بدون کش) در برابر گرم (کش‌شده) با warmup و `hrtime(true)` — گزارش فقط نسبی.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-22 — گزارش فروش با کش Read Model (کوئری سنگین → آرایه‌ی کش‌شده) */
final class SalesReportService
{
    private int $version = 1;

    public function __construct(
        private readonly SQLite3 $db,
        private readonly object $cache, // FileCache در پروژه؛ stub برای اجرای مستقل
    ) {}

    /** گزارش فروش روزانه — خواندنی و سنگین */
    public function daily(int $days): array
    {
        $days = max(1, min(365, $days)); // سقف امن
        $key = 'report:sales:daily:v' . $this->version . ':' . $days;
        $hit = $this->cache->get($key);
        if (is_array($hit)) { return $hit; } // مسیر گرم

        // کوئری aggregation + شبیه‌سازی پس‌پردازش گران گزارش (فرمت/رتبه‌بندی)
        $rows = [];
        $res = $this->db->query(
            'SELECT day, COUNT(*) AS orders, SUM(amount) AS total
             FROM (SELECT date(created_at) AS day, amount FROM orders)
             GROUP BY day ORDER BY day DESC LIMIT ' . $days
        );
        while (($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
            usleep(2_000); // شبیه‌سازی formatting گران؛ در واقعیت حذف شود
            $rows[] = ['day' => $r['day'], 'orders' => (int) $r['orders'], 'total' => (float) $r['total']];
        }
        $this->cache->set($key, $rows, 120); // TTL سقف‌دار
        return $rows;
    }

    /** invalidation رویدادمحور — پس از هر نوشتن (ثبت سفارش) */
    public function invalidate(): void
    {
        $this->version++; // کلیدهای نسخه‌ی قدیمی با TTL فانی می‌شوند
    }
}

// --- stub کش درون‌خطی ---
$mkCache = fn () => new class {
    private array $s = [];
    public function get(string $k): mixed { return $this->s[$k] ?? null; }
    public function set(string $k, mixed $v, ?int $t = null): void { $this->s[$k] = $v; }
};

// --- داده‌ی نمونه + benchmark نسبی ---
$db = new SQLite3(':memory:');
$db->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, amount REAL, created_at TEXT)');
$db->exec('BEGIN');
$st = $db->prepare('INSERT INTO orders (amount, created_at) VALUES (:a, :d)');
for ($i = 0; $i < 5000; $i++) {
    $st->bindValue(':a', 10 + ($i % 90), SQLITE3_FLOAT);
    $st->bindValue(':d', date('Y-m-d', strtotime('-' . ($i % 30) . ' day')), SQLITE3_TEXT);
    $st->execute();
}
$db->exec('COMMIT');

$cold = new SalesReportService($db, $mkCache()); // کش خالی
$cold->daily(30); $reportCold = measure(fn () => (new SalesReportService($db, $mkCache()))->daily(30));
$reportWarm = measure(fn () => $cold->daily(30));

/** اندازه‌گیری با warmup — خروجی فقط برای نسبت‌ها */
function measure(callable $fn, int $warmup = 2, int $rounds = 5): float
{
    for ($w = 0; $w < $warmup; $w++) { $fn(); }
    $best = INF;
    for ($r = 0; $r < $rounds; $r++) {
        $t0 = hrtime(true);
        $fn();
        $best = min($best, (hrtime(true) - $t0) / 1e6);
    }
    return $best;
}

printf("cold (no cache) : 1.00x\n");
printf("warm (cached)   : %.4fx\n", $reportWarm / $reportCold);
```

## 7. مثال استفاده (Usage)
اجرا: `bin/php` روی کد بخش ۶؛ در پروژه‌ی واقعی stub را با `Pure\Infra\FileCache` از
`scaffolds/cache.php` و کوئری را از `scaffolds/repository.php` جایگزین کنید.
خروجی انتظاری:
```
cold (no cache) : 1.00x
warm (cached)   : 0.0008x
```
تفسیر: خواندن گزارش کش‌شده صدها برابر ارزان‌تر از بازسازی است؛ پس از هر نوشتن `invalidate()` صدا زده می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- داده‌ی گزارش کش‌شده تا لحظه‌ی invalidation/TTL کهنه است؛ گزارش مالی حساس → TTL کوتاه یا رویدادمحور.
- `usleep` فقط شبیه‌سازی هزینه‌ی واقعی formatting است؛ در محیط واقعی حذفش کنید.
- نسخه‌بندی کلید، فایل‌های کش قدیمی را موقتاً جا می‌گذارد (GC فایل‌کش سند P-18 لازم است)؛ گزارش per-user باید کلید کاربر داشته باشد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (LIMIT با سقف امن cast شده؛ بدون ورودی خام SQL)
- [ ] invalidation رویدادمحور پس از نوشتن پوشش داده شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/sqlite3.query.php
- https://www.php.net/manual/en/function.usleep.php
- https://www.php.net/manual/en/function.hrtime.php
