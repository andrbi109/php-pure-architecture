# R-42 — Health Check Endpoint

## 1. هدف (Purpose)
فراهم‌کردن endpoint استاندارد `GET /health` که سلامت مؤلفه‌های حیاتی (پایگاه‌داده، کش، دیسک) را با «بررسی سبک» می‌سنجد، نتیجه را به‌صورت JSON با کد وضعیت مناسب (200/503) برمی‌گرداند و برای Alert خارجی قابل اتکا باشد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای همه‌چیز با `bin/php`
- scaffoldها: `scaffolds/health-check.php` (کلاس `Pure\Infra\HealthCheck`)، `scaffolds/cache.php` (`Pure\Infra\FileCache`)، `scaffolds/pdo-factory.php`
- بررسی DB روی MariaDB پورت 13306 (توجه: `pdo_sqlite` در sandbox غایب است)
- تمام فایل‌ها با `declare(strict_types=1);`
- امنیت خط پایه: بدون `eval/exec/shell_exec/system/passthru/proc_open/popen`

## 3. مفهوم (Concept)
Health Check سه مؤلفه را آزمایش می‌کند:
- **Database**: اجرای `SELECT 1` و اندازه‌گیری تأخیر.
- **Cache**: نوشتن/خواندن کلید زودگذر (`_health_probe`) در `FileCache`.
- **Disk**: مقایسه‌ی `disk_free_space` با آستانه‌ی حداقل (مثلاً 10MB).
خروجی JSON شامل `status` (ok/degraded/fail) و جزئیات هر چک است؛ شکست چکِ حیاتی ⇒ کد 503 تا ابزارهای پایش مبتنی بر کد وضعیت درست عمل کنند. برای Alert، یک بازرس خارجی (cron) خروجی را می‌خواند و لاگ هشدار می‌نویسد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| چک عمیق (کوئری واقعی) | اطمینان بالا | هزینه در هر probe | ✅ با فاصله‌ی زمانی |
| چک سبک (ping/touch) | سریع و ارزان | خرابی عمیق را شاید نبیند | ✅ پیش‌فرض این Recipe |
| همیشه static 200 | بی‌هزینه | ارزش تشخیصی صفر | ❌ |
| scaffold + چک‌های سفارشی | قابل گسترش | نگه‌داری کد چک‌ها | ✅ الگوی این Recipe |

## 5. طراحی (Design)
- `Pure\Infra\HealthCheck` چک‌ها را با `register(name, callable, critical)` می‌پذیرد و `run()` نتیجه‌ی تجمیعی می‌دهد.
- هر چک آرایه‌ی `['ok' => bool, 'detail' => string, 'latency_ms' => float]` برمی‌گرداند.
- هر exception داخل چک گرفته می‌شود و به `ok:false` تبدیل می‌شود (چک هرگز endpoint را نمی‌اندازد).
- تصمیم کد HTTP: همه‌ی حیاتی‌ها ok ⇒ 200؛ وگرنه 503. چک غیرحیاتی خراب ⇒ `degraded` ولی 200.
- خروجی عمومی بدون جزئیات حساس (host، پیام کامل PDO) است.

## 6. پیاده‌سازی (Implementation)

### گام ۱: تعریف چک‌ها — `src/Health/Checks.php`
```php
<?php
declare(strict_types=1);

namespace App\Health;

final class Checks
{
    public static function database(\PDO $pdo): callable
    {
        return function () use ($pdo): array {
            $t0 = microtime(true);
            $pdo->query('SELECT 1');
            return ['ok' => true, 'detail' => 'db reachable',
                'latency_ms' => round((microtime(true) - $t0) * 1000, 2)];
        };
    }

    public static function cache(\Pure\Infra\FileCache $cache): callable
    {
        return function () use ($cache): array {
            $key = '_health_probe';
            $cache->set($key, '1', 5);
            $ok = $cache->get($key) === '1';
            return ['ok' => $ok, 'detail' => $ok ? 'cache ok' : 'cache miss', 'latency_ms' => 0.0];
        };
    }

    public static function disk(string $path, int $minBytes = 10485760): callable
    {
        return function () use ($path, $minBytes): array {
            $free = disk_free_space($path);
            $ok = $free !== false && $free >= $minBytes;
            return ['ok' => $ok, 'detail' => $ok ? 'free=' . (int) $free : 'low disk', 'latency_ms' => 0.0];
        };
    }
}
```

### گام ۲: Endpoint — `public/health.php`
```php
<?php
declare(strict_types=1);

require __DIR__ . '/../scaffolds/health-check.php';
require __DIR__ . '/../scaffolds/cache.php';
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../src/Health/Checks.php';

use App\Health\Checks;
use Pure\Infra\FileCache;

$pdo = PDOFactory::fromConfig([
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306, 'database' => 'app',
        'username' => 'app', 'password' => getenv('DB_PASS') ?: '', 'charset' => 'utf8mb4',
    ]);
$cache = new FileCache(sys_get_temp_dir() . '/pure-cache');

$hc = new \Pure\Infra\HealthCheck();
$hc->register('database', Checks::database($pdo), critical: true);
$hc->register('cache', Checks::cache($cache), critical: false);
$hc->register('disk', Checks::disk(sys_get_temp_dir()), critical: true);

$result = $hc->run();
http_response_code($result['ok'] ? 200 : 503);
header('Content-Type: application/json; charset=utf-8');
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
```

### گام ۳: Alert ساده — بازرس خارجی `bin/devtools/health-watch.php`
```php
<?php
declare(strict_types=1);

$raw = @file_get_contents('http://localhost:8080/health');
$payload = $raw === false ? [] : (json_decode($raw, true) ?: []);
if (($payload['ok'] ?? false) !== true) {
    error_log('[ALERT] health degraded: ' .
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    exit(1);
}
exit(0);
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S localhost:8080 public/index.php
curl -s -i localhost:8080/health
```
خروجی انتظاری (سالم):
```
HTTP/1.1 200 OK
{"ok":true,"status":"ok","checks":{"database":{"ok":true},"cache":{"ok":true},"disk":{"ok":true}}}
```
خروجی انتظاری (خرابی DB): کد `503` و `"status":"fail"`. بازرس Alert هم کد خروج 1 می‌دهد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` غایب است؛ چک DB باید روی MariaDB پورت 13306 یا درایور `SQLite3` بومی انجام شود.
- پردازش‌ها ephemeral هستند؛ تاریخچه‌ی سلامت را با لاگ/بازرس خارجی نگه دارید، نه حافظه‌ی فرایند.
- endpoint را از rate-limit و لاگ سنگین مستثنا کنید تا خودِ probe سرویس را زیر بار نبرد.
- هرگز جزئیات حساس (نام host، پیام کامل استثنا) در خروجی عمومی ننویسید؛ «unhealthy» کافی است.
- DDL یا کوئری سنگین در چک نگذارید؛ چک باید بی‌اثر (idempotent) و سریع باشد.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون افشای جزئیات اتصال و خطا در خروجی عمومی)
- [ ] کد وضعیت HTTP درست (200/503) و مناسب Probe/Alert خارجی

## 10. منابع و ارجاعات (References)
- php.net — `disk_free_space`: https://www.php.net/manual/en/function.disk-free-space.php
- php.net — `http_response_code`: https://www.php.net/manual/en/function.http-response-code.php
- php.net — `microtime`: https://www.php.net/manual/en/function.microtime.php
