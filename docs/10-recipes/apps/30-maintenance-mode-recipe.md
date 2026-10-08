# R-30 — Maintenance Mode

## 1. هدف (Purpose)
پیاده‌سازی حالت نگه‌داری با فعال‌سازی/غیرفعال‌سازی از CLI، پاسخ 503 برای بازدیدکنندگان عمومی، Allow-list برای IPهای مجاز، کوکی دورزدن امضاشده و استثنا برای endpoint سلامت — قطعی کوتاهِ کنترل‌شده بدون قطع دسترسی تیم عملیات.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `declare(strict_types=1)` در همه‌ی فایل‌ها.
- scaffoldهای `pipeline.php` (Middleware)، `view.php` (صفحه)، `config.php` و `cli-runner.php` (فرمان‌های on/off).
- پوشه‌ی قابل‌نوشتن `storage` برای فایل پرچم؛ اجرای همه‌چیز با `bin/php`.

## 3. مفهوم (Concept)
حالت نگه‌داری یک فایل پرچم (`storage/maintenance.json`) است؛ Middleware در ابتدای Pipeline وجود و مقدار آن را بررسی می‌کند. اگر فعال باشد، همه‌ی درخواست‌ها به‌جز مسیرهای معاف (`/health`، `assets`) پاسخ 503 با هدر `Retry-After` می‌گیرند. Allow-list با IP از config خوانده می‌شود و کوکی دورزدن با HMAC روی secret امضا و با `hash_equals` سنجیده می‌شود. غیرفعال‌سازی یعنی حذف فایل؛ چون بررسی فقط «وجود فایل» است، اثر آن در همان درخواست بعدی دیده می‌شود و هیچ پردازه‌ی پس‌زمینه‌ای لازم نیست.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | هزینه | کاربرد |
| --- | --- | --- | --- |
| فایل پرچم + Middleware (انتخاب) | بدون daemon، اثر فوری، تست‌پذیر | چک فایل در هر درخواست | sandbox و اپ خالص |
| فلگ در DB | مدیریت از UI | I/O DB در هر درخواست | اپ چندسروری |
| تنظیم Web Server | سریع‌ترین مسیر | کنترل کمتر، PHP دخیل نیست | قطعی سخت |

## 5. طراحی (Design)
فایل‌ها: `src/Maintenance/MaintenanceStore.php` (خواندن/نوشتن پرچم)، `MaintenanceMode.php` (Middleware)، `scripts/maintenance.php` (CLI) و `views/maintenance.php`. پرچم: `{enabled, message, updated_at}`. Middleware چهار شرط را به‌ترتیب می‌سنجد: (۱) پرچم فعال؟ (۲) مسیر معاف؟ (۳) IP در Allow-list؟ (۴) کوکی دورزدن با امضای معتبر؟ — در غیر این صورت 503.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — Store پرچم
```php
<?php declare(strict_types=1);
namespace App\Maintenance;
use RuntimeException;
final class MaintenanceStore
{
    public function __construct(private readonly string $flagFile) {}
    public function isOn(): bool
    {
        if (!is_file($this->flagFile)) { return false; }
        $data = json_decode((string) file_get_contents($this->flagFile), true);
        return is_array($data) && ($data['enabled'] ?? false) === true;
    }
    public function enable(string $message = 'در حال به‌روزرسانی؛ به‌زودی بازمی‌گردیم'): void
    {
        $dir = dirname($this->flagFile);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) { throw new RuntimeException('cannot create storage dir'); }
        $flag = ['enabled' => true, 'message' => $message, 'updated_at' => date('c')];
        file_put_contents($this->flagFile, json_encode($flag, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
    public function disable(): void
    {
        if (is_file($this->flagFile)) { @unlink($this->flagFile); }
    }
}
```

### گام ۲ — Middleware با Allow-list و کوکی امضاشده
```php
<?php declare(strict_types=1);
namespace App\Maintenance;
use Pure\Http\Request;
use Pure\Http\Response;
use Pure\Web\View;
final class MaintenanceMode
{
    /** @param list<string> $allowIps */
    public function __construct(private readonly MaintenanceStore $store, private readonly View $view, private readonly array $allowIps, private readonly string $secret) {} // secret از config خارج‌ازکد
    public function bypassToken(string $ip): string
    {
        return hash_hmac('sha256', 'bypass|' . $ip, $this->secret);
    }
    public function __invoke(Request $req, callable $next): Response
    {
        if (!$this->store->isOn()) { return $next($req); }
        $path = (string) ($req->path ?? '/');
        if (str_starts_with($path, '/health') || str_starts_with($path, '/assets')) { return $next($req); } // مسیرهای معاف: سلامت و استاتیک
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $cookie = (string) ($_COOKIE['maintenance_bypass'] ?? '');
        if (in_array($ip, $this->allowIps, true) || ($cookie !== '' && hash_equals($this->bypassToken($ip), $cookie))) { return $next($req); }
        return new Response(503, [
            'Content-Type' => 'text/html; charset=utf-8', 'Retry-After' => '300', 'Cache-Control' => 'no-store',
        ], $this->view->render('maintenance', ['message' => 'در حال به‌روزرسانی']));
    }
}
```

### گام ۳ — صفحه‌ی نگه‌داری
```php
<?php // views/maintenance.php
use Pure\Web\View; ?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>نگه‌داری</title>
<body><h1>سایت در حال نگه‌داری است</h1>
<p><?= View::e($message ?? '') ?></p></body></html>
```

### گام ۴ — فرمان‌های CLI فعال/غیرفعال/وضعیت
```php
<?php declare(strict_types=1);
// scripts/maintenance.php
declare(strict_types=1);
use App\Maintenance\MaintenanceStore;
use Pure\Console\CliRunner;
require __DIR__ . '/../src/autoload.php';
$store = new MaintenanceStore(__DIR__ . '/../storage/maintenance.json');
$cli = new CliRunner();
$cli->add('on', function (array $args, array $opts) use ($store): int {
    $store->enable((string) ($opts['message'] ?? 'در حال به‌روزرسانی'));
    fwrite(STDOUT, CliRunner::colorize('maintenance ON', 'yellow') . "\n"); return 0;
});
$cli->add('off', function () use ($store): int {
    $store->disable();
    fwrite(STDOUT, CliRunner::colorize('maintenance OFF', 'green') . "\n"); return 0;
});
$cli->add('status', function () use ($store): int {
    fwrite(STDOUT, ($store->isOn() ? "ON\n" : "OFF\n")); return 0;
});
exit($cli->run($argv));
```

### گام ۵ — اتصال به Pipeline (اول‌ترین لایه) و صدور کوکی دورزدن
```php
<?php declare(strict_types=1);
// bootstrap/http.php — پس از Session، قبل از هر چیز دیگر
use App\Maintenance\MaintenanceMode;
use App\Maintenance\MaintenanceStore;
use Pure\Web\View;
$pipeline->use(new MaintenanceMode(
    new MaintenanceStore(__DIR__ . '/../storage/maintenance.json'),
    new View(__DIR__ . '/../src/App/views'),
    (array) $config['maintenance_allow_ips'],   // مثلا ['127.0.0.1', '10.0.0.5']
    (string) $config['app_secret'],
));
// کوکی دورزدن برای همکار (نمایش توکن فقط به IPهای allow-list):
$mm = new MaintenanceMode($store, $view, $config['maintenance_allow_ips'], $config['app_secret']);
setcookie('maintenance_bypass', $mm->bypassToken((string) $_SERVER['REMOTE_ADDR']), ['secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
```

## 7. مثال استفاده (Usage)
```
bin/php scripts/maintenance.php on --message="به‌روزرسانی پایگاه داده"   # → maintenance ON
curl -i http://127.0.0.1:8000/          # → HTTP/1.1 503 + Retry-After: 300 + صفحه‌ی نگه‌داری
curl -i http://127.0.0.1:8000/health    # → HTTP/1.1 200 (مسیر معاف)؛ IP در allow-list نیز → 200
bin/php scripts/maintenance.php off     # → maintenance OFF؛ بلافاصله 200 در درخواست بعدی
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پردازش‌ها ephemeral هستند؛ کوکی دورزدن باید در هر نشست مرورگر دستی ست شود — همه‌چیز با `bin/php` استارت می‌شود.
- تشخیص IP با `REMOTE_ADDR` پشت پروکسی معکوس به `X-Forwarded-For` نیاز دارد؛ XFF را فقط از پروکسی قابل‌اعتماد بپذیرید.
- `pdo_sqlite` غایب است؛ پرچم DB در این sandbox با MariaDB پورت 13306 یا افزونه‌ی بومی SQLite3 امکان‌پذیر است.
- Allow-list و secret را در Git کامیت نکنید؛ از config خارج‌ازکد بخوانید و مسیرهای معاف را حداقلی نگه دارید (هر استثنا سطح حمله برای دورزدن می‌سازد).

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (کوکی HMAC با hash_equals، escape صفحه، Retry-After، Cache-Control: no-store)
- [ ] تست رفتار: 503 برای عموم، 200 برای allow-list و /health در حالت فعال

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-hmac.php — امضای کوکی
- https://www.php.net/manual/en/function.hash-equals.php — مقایسه‌ی زمان‌ثابت
- https://www.php.net/manual/en/function.setcookie.php — پرچم‌های امن کوکی
