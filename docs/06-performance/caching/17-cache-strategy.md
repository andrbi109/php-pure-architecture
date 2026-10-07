# P-17 — Cache Strategy

## 1. هدف (Purpose)
انتخاب لایه‌ی کش درست (Query/Data/Page/Fragment)، تعیین TTL، استراتژی Invalidation و
محافظت در برابر **Cache Stampede** با قفل یا jitter. خروجی: سرویس کش لایه‌بندی‌شده
مبتنی بر `Pure\Infra\FileCache` و `Pure\Infra\FileMutex`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`.
- scaffoldها: `scaffolds/cache.php` (`Pure\Infra\FileCache`) و `scaffolds/mutex.php` (`Pure\Infra\FileMutex`)؛ سندهای مرتبط: C-20، P-18، P-21.

## 3. مفهوم (Concept)
چهار لایه‌ی رایج کش در PHP:
- **Query/Data Cache**: نتیجه‌ی کوئری/محاسبه با کلید مشخص — پایدارترین بازده.
- **Fragment Cache**: بخشی از HTML (منو، فوتر) با invalidation انتخابی (سند P-21).
- **Page Cache**: کل پاسخ HTTP — فقط برای صفحات عمومی و یکسان برای همه.
- **HTTP Cache**: در سمت کلاینت/پروکسی با هدرها (سند P-20).
استراتژی = ترکیب لایه‌ها + TTL متناسب با تحمل داده‌ی کهنه + invalidation رویدادمحور.
**Stampede**: وقتی کلید داغ منقضی می‌شود، N پروسه هم‌زمان آن را بازسازی می‌کنند؛
راه‌حل: قفل بازساز (فقط یکی می‌سازد)، jitter روی TTL (پخش شدن انقضاها) یا stale-while-revalidate.

## 4. تحلیل گزینه‌ها (Trade-offs)

| لایه / راهکار | بازده سرعت نسبی | پیچیدگی invalidation | ریسک | مناسب برای |
|---|---|---|---|---|
| Query/Data | ~۵۰×–۲۰۰× (بسته به کوئری) | متوسط (کلید نسخه‌دار) | داده کهنه | گزارش/لیست سنگین |
| Fragment | ~۳×–۱۰× رندر | prefix بخش | HTML کهنه ترکیبی | قالب‌های سنگین |
| Page | ~۲۰×–۱۰۰× | سخت‌ترین | نشتی داده خصوصی | صفحات عمومی |
| فقط jitter (بدون قفل) | خوب | ساده | چند بازسازی نادر | بار متوسط |

جایگزین مقایسه‌شده: Redis/Memcached (خارج از معماری pure). FileCache+Mutex همان الگوها را
بدون وابستگی می‌دهد ولی کندتر است؛ برای سرعت در-پردازه‌ای سند P-19 (APCu) را ببینید.

## 5. طراحی (Design)
- `StampedeCache::remember(key, ttl, fn)`: نخست خواندن؛ در miss گرفتن قفل نام‌دار؛
  زیر قفل دوباره‌چک (double-check)؛ ساخت و ذخیره با `ttl + random jitter`.
- کلیدها نسخه‌دار: `sales:v3:top10` — bump نسخه = invalidation فوری بدون پاک‌سازی سنگین.
- `warmup()`: ساخت کلیدهای داغ پیش از شروع ترافیک (اسکریپت جدول‌پیمایش).

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Infra;

/** P-17 — کش لایه‌ای با محافظت Stampede (قفل + jitter) روی FileCache */
final class StampedeCache
{
    public function __construct(
        private readonly FileCache $cache,
        private readonly FileMutex $mutex,
        private readonly int $jitterSeconds = 60,
    ) {}

    /** خواندن با بازسازی کنترل‌شده — فقط یک پروسه می‌سازد، بقیه منتظر یا مستقیم */
    public function remember(string $key, ?int $ttl, callable $fn): mixed
    {
        $hit = $this->cache->get($key);
        if ($hit !== null) {
            return $hit; // مسیر گرم
        }
        $lockName = 'cache-build-' . md5($key);
        if ($this->mutex->acquire($lockName, 10)) {
            try {
                $hit = $this->cache->get($key); // دوباره‌چک زیر قفل
                if ($hit !== null) { return $hit; }
                $value = $fn(); // بازسازی انحصاری
                // jitter: انقضای کلیدهای هم‌زمان پخش می‌شود (ضد stampede)
                $ttlFinal = ($ttl ?? 300) + random_int(0, $this->jitterSeconds);
                $this->cache->set($key, $value, $ttlFinal);
                return $value;
            } finally {
                $this->mutex->release($lockName);
            }
        }
        return $fn(); // timeout قفل: افت‌حالت — مستقیم بساز تا درخواست شکست نخورد
    }

    /** invalidation نسخه‌ای: bump نسخه‌ی یک گروه؛ ttl=0 یعنی ماندگار */
    public function bumpVersion(string $group): string
    {
        $vk = 'ver:' . $group;
        $v = (int) $this->cache->get($vk, 0) + 1;
        $this->cache->set($vk, $v, 0);
        return $group . ':v' . $v;
    }

    /** warmup کلیدهای داغ: [key => fn] */
    public function warmup(array $items, ?int $ttl): void
    {
        foreach ($items as $key => $fn) {
            if ($this->cache->get((string) $key) === null) {
                $this->cache->set((string) $key, $fn(), $ttl);
            }
        }
    }
}
```

## 7. مثال استفاده (Usage)
اجرا از ریشه‌ی پروژه: کد بخش ۶ + اسکریپت زیر با `bin/php`
(کلاس‌های scaffold از مسیر پروژه بارگذاری می‌شوند):
```php
require __DIR__ . '/scaffolds/cache.php';
require __DIR__ . '/scaffolds/mutex.php';
// تعریف StampedeCache از بخش ۶ اینجا در دسترس است

$cache = new Pure\Infra\FileCache(sys_get_temp_dir() . '/p17', 300);
$mutex = new Pure\Infra\FileMutex(sys_get_temp_dir() . '/p17-locks');
$sc = new Pure\Infra\StampedeCache($cache, $mutex);

$loads = 0;
$heavy = function () use (&$loads): array { $loads++; usleep(50_000); return ['sku' => 'A1', 'qty' => 42]; };
$key = $sc->bumpVersion('sales') . ':top10';
$sc->remember($key, 60, $heavy); // warmup اجباری: پر شدن کش (loads=1)
$t0 = hrtime(true); $r1 = $sc->remember($key, 60, $heavy); $warmMs = (hrtime(true) - $t0) / 1e6;
$key2 = $sc->bumpVersion('sales') . ':top10'; // invalidation => نسخه‌ی جدید
$t0 = hrtime(true); $r2 = $sc->remember($key2, 60, $heavy); $coldMs = (hrtime(true) - $t0) / 1e6;
printf("cached : %s (loads=%d)\n", json_encode($r1), $loads);
printf("cold (rebuild): 1.00x | warm (cached): %.4fx\n", $warmMs / $coldMs);
```
خروجی انتظاری:
```
cached : {"sku":"A1","qty":42} (loads=2)
cold (rebuild): 1.00x | warm (cached): 0.0001x
```
تفسیر: بار گرم از کش خوانده شد؛ پس از invalidation (bump نسخه) بازسازی فقط یک‌بار رخ داد (اندازه‌گیری با hrtime+warmup).

## 8. محدودیت‌ها و هشدارها (Limitations)
- قفل فایل بازسازِ گرسنه را کامل نمی‌کشد (بازسازی طولانی‌تر از timeout قفل → بقیه مستقیم می‌سازند)؛ jitter هم فقط با کلیدهای زیاد و انقضاهای مستقل مؤثر است.
- Page Cache هرگز نباید داده‌ی per-user نگه دارد (نشتی امنیتی — سند C-08).
- bump نسخه باید در همه‌ی نقاط نوشتن یکسان انجام شود؛ در غیر این صورت داده‌ی کهنه می‌ماند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (نام قفل از هش کلید؛ داده‌ی خصوصی در لایه‌ی Page ممنوع)
- [ ] بازسازی داغ زیر قفل + دوباره‌چک (ضد stampede) پوشش داده شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.random-int.php
- https://www.php.net/manual/en/function.flock.php
- https://www.php.net/manual/en/function.hrtime.php
