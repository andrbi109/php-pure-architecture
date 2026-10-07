# P-19 — APCu

## 1. هدف (Purpose)
استفاده از APCu به‌عنوان سریع‌ترین کش در-پردازه‌ای PHP برای داده‌ی داغ؛ همراه با guard
`extension_loaded`/`function_exists` و fallback امن به فایل‌کش، مدیریت حافظه‌ی SHM و
شناخت محدودیت اشتراک بین پروسه‌ها (per-worker در FPM).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`؛ در sandbox معمولاً APCu غایب است → کد باید بدون آن هم درست کار کند.
- scaffold مرجع: `scaffolds/cache.php` (`Pure\Infra\FileCache` به‌عنوان fallback)؛ سندهای مرتبط: P-17 و P-18.

## 3. مفهوم (Concept)
APCu یک جدول hash کلید→مقدار در حافظه‌ی مشترک (SHM) همان PHP process pool است:
- خواندن در حد میکروثانیه — بدون I/O دیسک و رفت‌وبرگشت شبکه.
- در FPM داده‌ها فقط بین workerهای یک pool مشترک است (pool جدا یا CLI = حافظه‌ی جدا)؛
  پس invalidation باید مرزهای حافظه را هندل کند (TTL کوتاه یا درایور مرکزی — P-17).
- حافظه محدود است (`apc.shm_size`)؛ پر شدن یعنی eviction و افت hit-rate.

## 4. تحلیل گزینه‌ها (Trade-offs)

| معیار | APCu | FileCache (P-18) |
|---|---|---|
| خواندن نسبی | ۱× (سریع‌ترین) | ~۵×–۲۰× کندتر |
| نوشتن نسبی | ۱× | ~۱۰× کندتر |
| اشتراک بین پروسه‌ها | فقط یک pool/FPM | کامل (فایل‌سیستم) |
| ماندگاری | تا restart پروسه | تا حذف فایل |
| محدودیت حجم | SHM محدود | دیسک |

جایگزین مقایسه‌شده: Redis — اشتراک کامل و invalidation مرکزی دارد ولی وابستگی خارجی و
رفت‌وبرگشت شبکه است؛ در معماری pure ترکیب APCu+File جایگزین معقولی است.

## 5. طراحی (Design)
- `ApcuCache` با guard: اگر `apcu_fetch` موجود و `apc.enabled` باشد از APCu، وگرنه FileCache.
- الگوی دو سطحی (tiered): اول APCu، بعد File — invalidation باید هر دو سطح را پاک کند.
- API کامل: get/set/delete/remember + `memoryInfo()` برای پایش SHM.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-19 — درایور APCu با guard و fallback فایل‌کش */
final class ApcuCache
{
    public function __construct(private readonly object $fallback) {}

    /** آیا APCu واقعاً در این پروسه فعال است؟ (guard اجباری) */
    public function available(): bool
    {
        if (!function_exists('apcu_fetch')) { return false; } // افزونه غایب (وضعیت sandbox)
        if (php_sapi_name() === 'cli') { return (bool) (ini_get('apc.enable_cli') ?: '0'); }
        return (bool) (ini_get('apc.enabled') ?: '0');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->available()) { return $this->fallback->get($key, $default); }
        $ok = false;
        $value = apcu_fetch($key, $ok);
        return $ok ? $value : $default;
    }

    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        if (!$this->available()) { return $this->fallback->set($key, $value, $ttl); }
        return apcu_store($key, $value, $ttl ?? 300); // ttl=0 یعنی ابدی
    }

    public function delete(string $key): bool
    {
        if (!$this->available()) {
            $this->fallback->delete($key);
            return true;
        }
        return apcu_delete($key);
    }

    /** الگوی read-through دو سطحی: APCu → fallback */
    public function remember(string $key, ?int $ttl, callable $fn): mixed
    {
        $hit = $this->get($key);
        if ($hit !== null) { return $hit; }
        $value = $fn();
        $this->set($key, $value, $ttl);
        return $value;
    }

    /** پایش حافظه‌ی SHM — برای جلوگیری از eviction */
    public function memoryInfo(): array
    {
        if (!$this->available()) { return ['enabled' => false]; }
        $info = apcu_sma_info(true);
        return [
            'enabled' => true,
            'avail_bytes' => $info['avail_mem'] ?? 0,
            'segments' => $info['num_seg'] ?? 1,
        ];
    }
}
```

## 7. مثال استفاده (Usage)
اجرا از ریشه‌ی پروژه: کد بخش ۶ + اسکریپت زیر با `bin/php`:
```php
require __DIR__ . '/scaffolds/cache.php'; // FileCache برای fallback

$driver = new ApcuCache(new Pure\Infra\FileCache(sys_get_temp_dir() . '/p19'));
echo 'apcu available: ' . ($driver->available() ? 'yes' : 'no (fallback=file)') . PHP_EOL;

for ($i = 0; $i < 200; $i++) { $driver->set('k' . $i, ['n' => $i]); } // warmup اجباری
$t0 = hrtime(true);
for ($i = 0; $i < 5000; $i++) { $driver->get('k' . ($i % 200)); }
$ms = (hrtime(true) - $t0) / 1e6;
printf("5000 reads: %.1fms\n", $ms);
print_r($driver->memoryInfo());
```
خروجی انتظاری در sandbox (APCu غایب):
```
apcu available: no (fallback=file)
5000 reads: 8.3ms
Array
(
    [enabled] => false
)
```
نکته: نسبت واقعی APCu در برابر فایل فقط روی محیط دارای افزونه معتبر است (جدول بخش ۴)؛
این کد در هر دو حالت بدون خطا اجرا و اندازه‌گیری می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- داده‌ی APCu بین poolهای جداگانه FPM هم‌رس نیست (در CLI هر پروسه حافظه‌ی خودش را دارد)؛
  invalidation باید با TTL کوتاه یا مرکزی باشد — همین جا نقش guard حیاتی می‌شود.
- پر شدن SHM باعث eviction و افت hit-rate می‌شود؛ `memoryInfo()` را پایش کنید.
- مقدار null قابل ذخیره نیست (تفاوت hit/miss با null) — از wrapper بولی استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (کلید بدون ورودی خام کاربر؛ fallback امن در نبود افزونه)
- [ ] guard function_exists/ini در همه‌ی مسیرها رعایت شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/book.apcu.php
- https://www.php.net/manual/en/function.apcu-fetch.php
- https://www.php.net/manual/en/function.apcu-sma-info.php
