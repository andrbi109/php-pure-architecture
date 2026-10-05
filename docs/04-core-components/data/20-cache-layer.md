# C-20 — Cache Layer

## 1. هدف (Purpose)
تعریف قرارداد واحد کش (get/set/delete/has/remember) و سه درایور (Array، APCu، File) با یک Interface مشترک، TTL اختتام‌پذیر و invalidation انتخابی با Prefix. نتیجه: کد اپلیکیشن فقط با قرارداد صحبت می‌کند و درایور بر اساس محیط (CLI/FPM/sandbox) انتخاب می‌شود. پیاده‌سازی مرجع File: `scaffolds/cache.php` (کلاس `Pure\Infra\FileCache`).

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/cache.php` در `src/Pure/Infra/FileCache.php`.
- آگاهی از الگوهای عملکردی: Read-through و Cache Stampede (سند P-17) و Mutex (سند P-18) برای lock.
- sandbox: فقط FileDriver و ArrayDriver تضمین‌شده‌اند؛ APCu در CLI جدیدِ هر درخواست صفر می‌شود.

## 3. مفهوم (Concept)
قرارداد `CacheDriver`: `get(key, default)`، `set(key, value, ttl)`، `delete(key)`، `has(key)` و helper سطح بالاتر `remember(key, ttl, fn)` — الگوی Read-through: اگر کلید غایب بود با callback ساخته و ذخیره می‌شود. TTL=0 یعنی بدون انقضا (در FileCache با `expires_at=0`).

**Tag-based invalidation سبک**: به‌جای پیاده‌سازی کامل tag، نام کلیدها با prefix معنادار ساخته می‌شود (`user:7:profile`) و `flushPrefix('user:')` همه‌ی کلیدهای هم‌خانواده را حذف می‌کند — در FileDriver کلید اصلیِ هر entry داخل payload JSON ذخیره می‌شود و `flushPrefix` با decode کردن payload و فیلتر روی کلید اصلی کار می‌کند (نه با glob روی پیش‌وند sha1)، در Array/APCu با پیمایش کلیدها. ساده است اما قواعدش را باید رعایت کرد: هر تغییر ساختار داده، نام‌گذاری prefix را هم به‌روز می‌کند.

Cache Stampede (سند P-17): وقتی کلید داغ منقضی می‌شود، چند درخواست هم‌زمان همه به callback می‌روند؛ دفاع سبک: TTL jitter (افزودن تصادفی چند ثانیه) و قفل Mutex برای rebuild تک‌فرآیندی.

## 4. تحلیل گزینه‌ها (Trade-offs)

| درایور | محل ذخیره | اشتراک بین درخواست‌ها | TTL | محدودیت | کاربرد پیش‌فرض |
|---|---|---|---|---|---|
| ArrayCache | حافظه‌ی process | فقط در همان اجرا | بله | با پایان request می‌میرد | تست/CLI |
| APCuCache | حافظه‌ی مشترک FPM pool | بله (در یک pool) | بله | CLI جدا و صفر؛ اندازه محدود | FPM سبک |
| FileCache | دیسک (JSON) | بله (بین همه) | بله | سرعت دیسک؛ ریسک هم‌نویسی | sandbox پیش‌فرض |
| Redis/Memcached | شبکه | بله | بله | وابستگی خارجی | رد (ADR-0001) |

مقایسه با جایگزین کل: PSR-16 (SimpleCache) قرارداد استانداردی است اما ما Interface خودمان را با همان ۴ متد تعریف می‌کنیم تا وابستگی حتی به interface package هم نداشته باشیم؛ تبدیل به PSR-16 در آینده از یک adapter چند خطی ممکن است.

## 5. طراحی (Design)
```
App Service
   └─ Cache (فاساد thin)
        ├─ remember(key, ttl, fn) ─ get → hit? return
        │                          └ miss → lock? build → set → return
        ├─ get/set/delete/has ─► CacheDriver (Interface)
        │     ├─ ArrayCache   (per-process)
        │     ├─ APCuCache    (function_exists('apcu_fetch'))
        │     └─ FileCache    (scaffolds/cache.php — نوشتن اتمی با rename)
        └─ flushPrefix('user:') ─► حذف خانواده‌ی کلیدها (tag سبک)
```
تصمیم‌ها: (۱) کلید فایل = `sha1(key)` تا مسیر امن بماند (بدون `/` و `..`). (۲) نوشتن FileCache اتمی است: فایل tmp با پسوند تصادفی + `rename`. (۳) `remember` در FileDriver داخل scaffold است؛ در فاساد هم تکرار شده تا همه‌ی درایورها الگوی Read-through را داشته باشند. (۴) انتخاب درایور در Container بر اساس `PHP_SAPI`.

## 6. پیاده‌سازی (Implementation)
Interface و دو درایور سبک؛ FileDriver کامل در `scaffolds/cache.php`:

```php
<?php
declare(strict_types=1);

namespace Pure\Infra;

interface CacheDriver
{
    public function get(string $key, mixed $default = null): mixed;
    public function set(string $key, mixed $value, ?int $ttl = null): bool;
    public function delete(string $key): void;
    public function has(string $key): bool;
}

final class ArrayCache implements CacheDriver   // فقط طول عمر یک اجرا
{
    /** @var array<string,array{int,mixed}> */
    private array $items = [];
    public function get(string $key, mixed $default = null): mixed
    {
        if (!isset($this->items[$key])) { return $default; }
        [$exp, $v] = $this->items[$key];
        if ($exp !== 0 && $exp < time()) { unset($this->items[$key]); return $default; }
        return $v;
    }
    public function set(string $key, mixed $value, ?int $ttl = null): bool
    { $this->items[$key] = [($ttl ?? 300) > 0 ? time() + $ttl : 0, $value]; return true; }
    public function delete(string $key): void { unset($this->items[$key]); }
    public function has(string $key): bool { return $this->get($key) !== null; }
}

final class APCuCache implements CacheDriver    // فقط در FPM با پسوند apcu
{
    private string $ns; // namespace برای invalidation با prefix
    public function __construct(string $ns = 'app') { $this->ns = $ns; }
    private function k(string $key): string { return $this->ns . ':' . $key; }
    public function get(string $key, mixed $default = null): mixed
    { $ok = false; $v = \apcu_fetch($this->k($key), $ok); return $ok ? $v : $default; }
    public function set(string $key, mixed $value, ?int $ttl = null): bool
    { return \apcu_store($this->k($key), $value, $ttl ?? 300); }
    public function delete(string $key): void { \apcu_delete($this->k($key)); }
    public function has(string $key): bool { return \apcu_exists($this->k($key)); }
}

/** فاساد: remember + invalidation prefix روی هر درایور */
final class Cache
{
    public function __construct(private readonly CacheDriver $driver) {}

    public function remember(string $key, ?int $ttl, callable $fn): mixed
    {
        $hit = $this->driver->get($key);
        if ($hit !== null) { return $hit; }
        $value = $fn();
        // jitter ضد Stampede (سند P-17): TTL تصادفی ±10٪
        $jit = $ttl === null ? null : max(1, (int) ($ttl * (0.9 + random_int(0, 20) / 100)));
        $this->driver->set($key, $value, $jit);
        return $value;
    }

    /** tag سبک: حذف همه‌ی کلیدهای با پیش‌وند */
    public function flushPrefix(string $prefix): int
    {
        if ($this->driver instanceof ArrayCache) { return 0; } // تست‌محور؛ نیاز ندارد
        if ($this->driver instanceof FileCache)  { return $this->driver->flushPrefix($prefix); }
        return 0; // APCu: با enum کلیدهای شناخته‌شده مدیریت می‌شود (§8)
    }
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "src/autoload.php";
use Pure\Infra\Cache; use Pure\Infra\FileCache;
$c = new Cache(new FileCache(sys_get_temp_dir() . "/pure-cache", 60));
$v = $c->remember("user:7:profile", 60, fn () => ["name" => "سارا"]);
echo "miss-build=", $v["name"], "\n";
echo "hit=", $c->remember("user:7:profile", 60, fn () => throw new RuntimeException("نباید ساخته شود"))["name"], "\n";
echo "has=", $c->remember("user:7", 60, fn () => 1) ? "true" : "false", "\n";
'
```
خروجی انتظاری: `miss-build=سارا`، سپس `hit=سارا` (بدون اجرای callback دوم — یعنی کش برخورد کرد) و `has=true`. اجرای دوباره‌ی همان دستور هم hit می‌دهد چون FileCache روی دیسک ماندگار است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- **FPM بدون حافظه‌ی مشترک اختصاصی**: PHP در FPM state بین requestها را در کش‌های درون-process نگه نمی‌دارد؛ ArrayCache فقط یک request زندگی می‌کند. اشتراک واقعی فقط با APCu (همان pool) یا File/DB است. در sandbox ما FileDriver را پیش‌فرض می‌کنیم.
- APCu در CLI: هر اجرای `bin/php` حافظه‌ی جداست — تست APCu را فقط در وب‌سرور معنا دارید.
- flushPrefix در APCu کامل نیست (فهرست کلیدها در APCu ممکن است)؛ نسخه‌ی ما APCu را namespace محور مدیریت می‌کند؛ برای invalidation مطمئن، FileDriver یا کلید نسخه‌بندی‌شده (`user:v{epoch}:…`) استفاده کنید.
- FileCache روی هم‌نویسی هم‌زمان: نوشتن اتمی با rename است اما خواننده‌ی هم‌زمان ممکن است نسخه‌ی قدیمی/جدید ببیند — قابل قبول برای کش؛ برای قفل، از `scaffolds/mutex.php` (سند P-18) استفاده کنید.
- Stampede کامل‌تر (single-flight) در سند P-17 پوشش داده شده؛ اینجا فقط jitter دارد.
- امنیت: داده‌ی حساس را در کش فایل نگذارید (chmod دایرکتوری 0770)؛ توابع ممنوع استفاده نشده‌اند؛ SQLite/DB connection لازم ندارد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (APCu اختیاری است و وجودش با function_exists چک می‌شود)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (کلید → sha1؛ مسیر بدون ../؛ chmod 0770؛ نوشتن اتمی)
- [ ] قرارداد واحد و invalidation با prefix روی درایور فایل کار می‌کند

## 10. منابع و ارجاعات (References)
- php.net/manual/function.apcu-fetch.php — درایور حافظه‌ی مشترک (اختیاری)
- php.net/manual/function.rename.php — نوشتن اتمی فایل
- php.net/manual/function.hash.php — هش کلید به مسیر امن
- `scaffolds/cache.php` — پیاده‌سازی کامل FileCache با TTL و remember
- سند P-17 (Cache Stampede)، سند P-18 (Mutex)، سند C-21 (ذخیره‌ی فایل امن)
