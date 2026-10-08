# R-40 — Debug Toolbar
## 1. هدف (Purpose)
ساخت نوار ابزار اشکال‌زدایی برای محیط توسعه: ثبت کوئری‌ها، زمان اجرا و مصرف حافظه؛ نمایش فقط برای IP های مجاز و غیرفعال به‌صورت قفل‌شده در Production.
## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای تمام اسکریپت‌ها با `bin/php`
- scaffolds: `config.php`، `pdo-factory.php`، `logger.php`
- آشنایی با ارث‌بری PDO برای پروفایل کوئری‌ها
## 3. مفهوم (Concept)
یک `DebugCollector` سراسری سه چیز را جمع می‌کند: کوئری‌ها (با ارث‌بری PDO)، زمان (تفاضل microtime) و حافظه (memory_get_peak_usage). `DebugToolbar` این داده‌ها را به یک نوار HTML تبدیل می‌کند که فقط وقتی `APP_ENV !== production` و IP درون فهرست مجاز است رندر می‌شود؛ خروجی با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` امن می‌شود چون SQL ممکن است داده کاربر را داشته باشد.
## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| ثبت دستی کوئری‌ها | بدون تغییر کد اتصال | فراموش شدن ثبت در مسیرهای جدید |
| Wrapper/ارث‌بری PDO | پوشش خودکار کامل | کمی پیچیدگی بیشتر |
| ابزار خارجی (Xdebug) | داده عمیق‌تر | خارج از کنترل اپ، وابستگی |
## 5. طراحی (Design)
- `DebugCollector`: جمع‌آوری کوئری‌ها + زمان شروع + گزارش نهایی
- `DebugToolbar::enabled()`: گیت فعال‌سازی با env و whitelist IP (مقایسه دقیق)
- `ProfilingPDO`: ارث‌بری PDO که هر prepare را با زمان آن ثبت می‌کند
## 6. پیاده‌سازی (Implementation)

### گام ۱: کلکتور
```php
<?php
declare(strict_types=1);
// src/Debug/DebugCollector.php
namespace App\Debug;
final class DebugCollector
{
    private float $start;
    /** @var array<int, array{sql: string, ms: float}> */
    private array $queries = [];
    public function __construct() { $this->start = microtime(true); }
    public function query(string $sql, float $ms): void
    {
        $this->queries[] = ['sql' => $sql, 'ms' => round($ms, 2)];
    }
    /** @return array{queries: int, time_ms: float, memory_peak: int, last: array} */
    public function report(): array
    {
        return [
            'queries' => count($this->queries),
            'time_ms' => round((microtime(true) - $this->start) * 1000, 2),
            'memory_peak' => memory_get_peak_usage(true),
            'last' => array_slice($this->queries, -5),
        ];
    }
}
```
### گام ۲: نوار ابزار با گیت امن
```php
<?php
declare(strict_types=1);
// src/Debug/DebugToolbar.php
namespace App\Debug;
final class DebugToolbar
{
    /** @param array<int, string> $allowedIps */
    public static function enabled(array $allowedIps, string $env): bool
    {
        if ($env === 'production') { return false; } // هرگز در production
        return in_array($_SERVER['REMOTE_ADDR'] ?? '', $allowedIps, true);
    }
    public static function render(DebugCollector $c): string
    {
        $r = $c->report();
        $rows = '';
        foreach ($r['last'] as $q) {
            $rows .= '<li>' . htmlspecialchars($q['sql'], ENT_QUOTES, 'UTF-8') . " — {$q['ms']}ms</li>";
        }
        $mem = number_format($r['memory_peak'] / 1024, 0);
        return '<div id="dbg-bar" style="position:fixed;bottom:0;left:0;right:0;background:#111;color:#0f0;font:12px monospace;padding:4px;z-index:9999">'
            . "زمان: {$r['time_ms']}ms | کوئری: {$r['queries']} | حافظه: {$mem}KB<ul>{$rows}</ul></div>";
    }
}
```
### گام ۳: پروفایل کوئری‌ها و اتصال در نقطه ورود
```php
<?php
declare(strict_types=1);
// src/Debug/ProfilingPDO.php
namespace App\Debug;
use PDO;
use PDOStatement;
final class ProfilingPDO extends PDO
{
    public function __construct(private DebugCollector $collector, string $dsn, ?string $user = null, ?string $pass = null)
    {
        parent::__construct($dsn, $user, $pass); $this->setAttribute(self::ATTR_ERRMODE, self::ERRMODE_EXCEPTION);
    }
    public function prepare(string $query, array $options = []): PDOStatement
    {
        $t0 = microtime(true);
        $stmt = parent::prepare($query, $options);
        $this->collector->query($query, (microtime(true) - $t0) * 1000);
        return $stmt;
    }
}
// —————————————————————— public/index.php (برش Debug)
$collector = new DebugCollector();
// کوئری‌ها با ProfilingPDO ثبت می‌شوند؛ $env از scaffolds/config.php می‌آید
if (DebugToolbar::enabled(['127.0.0.1', '::1'], $env = 'development')) {
    echo DebugToolbar::render($collector);
}
```
### گام ۴: تست CLI
```php
<?php
declare(strict_types=1);
// tests/debug_toolbar_test.php — اجرا با bin/php
require __DIR__ . '/../src/Debug/DebugCollector.php';
require __DIR__ . '/../src/Debug/DebugToolbar.php';
use App\Debug\DebugCollector;
use App\Debug\DebugToolbar;
$c = new DebugCollector();
$c->query('SELECT * FROM users', 1.5);
$c->query("SELECT * FROM posts WHERE title = '<xss>'", 0.3);
$r = $c->report();
assert($r['queries'] === 2 && $r['time_ms'] >= 0);
assert(str_contains(DebugToolbar::render($c), '&lt;xss&gt;')); // escape شده
$_SERVER['REMOTE_ADDR'] = '1.2.3.4';
assert(!DebugToolbar::enabled(['127.0.0.1'], 'development'));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
assert(DebugToolbar::enabled(['127.0.0.1'], 'development'));
assert(!DebugToolbar::enabled(['127.0.0.1'], 'production'));
echo "OK\n";
```
## 7. مثال استفاده (Usage)
```bash
bin/php tests/debug_toolbar_test.php
bin/php -S 127.0.0.1:8080 -t public
# مرورگر از 127.0.0.1 → نوار پایین صفحه با زمان/کوئری/حافظه
```
خروجی انتظاری تست:
```
OK
```
خروجی انتظاری نوار:
```
زمان: 12.34ms | کوئری: 2 | حافظه: 2,097KB
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` غایب است؛ ProfilingPDO را با DSN MariaDB (پورت 13306) یا کلاس SQLite3 بسازید.
- `php -S` تک‌نخی است و پردازش‌ها ephemeral اند؛ داده‌های نوار بین درخواست‌ها ذخیره نمی‌شوند.
- این ابزار فقط برای development است؛ گیت production باید با تست مطمئن باشد — یک خط سهو داده‌ها را لو می‌دهد.
- اگر اپ پشت proxy است، REMOTE_ADDR قابل جعل است؛ IP را فقط از لیست proxy های معتمد بخوانید.
- `prepare` فقط زمان آماده‌سازی را می‌سنجد؛ برای دقت بیشتر زمان execute روی PDOStatement هم ثبت شود.
- خروجی SQL هرگز بدون `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` رندر نمی‌شود.
## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (غیرفعال در production، whitelist IP، htmlspecialchars ENT_QUOTES 'UTF-8')
- [ ] زمان، حافظه و کوئری‌ها همگی ثبت و نمایش داده می‌شوند
- [ ] در CLI با bin/php بدون خطا تست می‌شود
## 10. منابع و ارجاعات (References)
- php.net — `microtime`: https://www.php.net/manual/en/function.microtime.php
- php.net — `memory_get_peak_usage`: https://www.php.net/manual/en/function.memory-get-peak-usage.php
- php.net — PDO::__construct: https://www.php.net/manual/en/pdo.construct.php
