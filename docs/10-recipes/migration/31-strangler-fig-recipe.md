# R-31 — Strangler Fig Migration
## 1. هدف (Purpose)
مهاجرت تدریجی و کم‌ریسک یک اپلیکیشن Legacy به معماری Pure PHP؛ مسیرهای مهاجرت‌شده به کد جدید هدایت می‌شوند و بقیه به سیستم قدیم سپرده می‌شوند تا به‌مرور کل سیستم «خفه» شود.
## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای تمام اسکریپت‌ها با `bin/php`
- scaffolds: `router.php`، `request.php`، `response.php`، `logger.php`
- یک نقطه ورود Legacy با فهرست مشخص از مسیرهای قدیمی
## 3. مفهوم (Concept)
الگوی Strangler Fig از رشد درخت انجیر الهام گرفته است: کد جدید دور سیستم قدیم رشد می‌کند تا سرانجام جایگزین آن شود. یک Routing ترکیبی می‌سازیم: اگر مسیر به «ناحیه مهاجرت‌شده» تعلق داشت به کنترلر جدید می‌رود؛ در غیر این صورت درخواست به Legacy Facade سپرده می‌شود. نقشه مهاجرت در یک Map مرکزی نگه‌داری می‌شود تا پیشرفت قابل سنجش و گزارش باشد.
## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| بازنویسی یکجا | سادگی ذهنی | ریسک بالا، توقف سرویس |
| Strangler Fig | انتشار تدریجی، بازگشت‌پذیری | نیاز به Router ترکیبی و انضباط تیمی |
| Parallel Run | مقایسه خروجی قدیم/جدید | هزینه منابع دوبرابر |
## 5. طراحی (Design)
- `MigrationMap`: نقشه `prefix => handler|null`؛ مقدار null یعنی مسیر هنوز Legacy است.
- `LegacyFacade`: تنها نقطه تماس با کد قدیم؛ خروجی به Response استاندارد تبدیل می‌شود.
- Routing ترکیبی با لاگ هر تصمیم برای گزارش پیشرفت مهاجرت.
## 6. پیاده‌سازی (Implementation)

### گام ۱: نقشه مهاجرت
```php
<?php
declare(strict_types=1);
// src/Migration/MigrationMap.php
namespace App\Migration;
final class MigrationMap
{
    /** @var array<string, ?callable> */
    private array $map;
    public function __construct(array $map = [])
    {
        $this->map = $map;
    }
    public function handlerFor(string $path): ?callable
    {
        foreach ($this->map as $prefix => $handler) {
            if (str_starts_with($path, $prefix)) {
                return $handler; // null یعنی هنوز Legacy
            }
        }
        return null;
    }
    public function progress(): array
    {
        $done = count(array_filter($this->map, fn ($h) => $h !== null));
        return ['total' => count($this->map), 'migrated' => $done];
    }
}
```
### گام ۲: Facade سیستم قدیم
```php
<?php
declare(strict_types=1);
// src/Migration/LegacyFacade.php
namespace App\Migration;
final class LegacyFacade
{
    public function handle(string $path, array $query): string
    {
        // در پروژه واقعی: include کردن entry-point قدیم یا فراخوانی ساخت‌یافته
        $safe = htmlspecialchars($path, ENT_QUOTES, 'UTF-8');
        return "<h1>Legacy: {$safe}</h1>";
    }
}
```
### گام ۳: Router ترکیبی و نقطه ورود
```php
<?php
declare(strict_types=1);
// public/index.php
use App\Migration\MigrationMap;
use App\Migration\LegacyFacade;
require __DIR__ . '/../src/Migration/MigrationMap.php';
require __DIR__ . '/../src/Migration/LegacyFacade.php';

$map = new MigrationMap([
    '/users' => fn (): string => '<h1>Users (New)</h1>',
    '/orders' => fn (): string => '<h1>Orders (New)</h1>',
    '/legacy-blog' => null, // هنوز مهاجرت نشده
]);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$handler = $map->handlerFor($path);
header('Content-Type: text/html; charset=UTF-8');
echo $handler !== null ? $handler() : (new LegacyFacade())->handle($path, $_GET);
```
### گام ۴: تست مهاجرت ماژول
```php
<?php
declare(strict_types=1);
// tests/strangler_test.php — اجرا با bin/php
require __DIR__ . '/../src/Migration/MigrationMap.php';
use App\Migration\MigrationMap;

$map = new MigrationMap(['/a' => fn () => 'new', '/b' => null]);
assert($map->handlerFor('/a/1') !== null);
assert($map->handlerFor('/b/1') === null);
$p = $map->progress();
echo "مهاجرت‌شده: {$p['migrated']} از {$p['total']}\nOK\n";
```
## 7. مثال استفاده (Usage)
```bash
bin/php tests/strangler_test.php
bin/php -S 127.0.0.1:8080 -t public
# GET /users        → Users (New)
# GET /legacy-blog  → Legacy: /legacy-blog
```
خروجی انتظاری تست:
```
مهاجرت‌شده: 1 از 2
OK
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- در sandbox این پروژه `pdo_sqlite` غایب است؛ برای ذخیره نقشه مهاجرت از SQLite3 یا MariaDB (پورت 13306) استفاده کنید.
- `php -S` تک‌نخی است؛ سنجش بار واقعی روی این سرور بی‌معنی است.
- پردازش‌ها همه ephemeral اند؛ state بین اجراها باید در فایل یا DB پایدار ذخیره شود.
- هرگز کد Legacy را با `eval` تزریق نکنید؛ فقط include یا فراخوانی ساخت‌یافته مجاز است.
- Session و Auth باید بین دو سیستم مشترک باشند وگرنه کاربر وسط مهاجرت لاگ‌اوت می‌شود.
- خروجی Legacy قبل از نمایش با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` پاک‌سازی می‌شود.
## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (پاک‌سازی خروجی با htmlspecialchars ENT_QUOTES 'UTF-8')
- [ ] نقشه مهاجرت مرکزی و قابل گزارش است
- [ ] بازگشت به Legacy برای هر مسیر در یک خط ممکن است
## 10. منابع و ارجاعات (References)
- php.net — `str_starts_with`: https://www.php.net/manual/en/function.str-starts-with.php
- php.net — `htmlspecialchars`: https://www.php.net/manual/en/function.htmlspecialchars.php
- php.net — `array_filter`: https://www.php.net/manual/en/function.array-filter.php
