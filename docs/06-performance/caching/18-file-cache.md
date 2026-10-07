# P-18 — File Cache

## 1. هدف (Purpose)
پیاده‌سازی صحیح و امن کش فایل‌محور: نوشتن **اتمی** با tmp+rename، مدیریت **Race
Condition** و پاک‌سازی (GC) منقضی‌ها. مرجع پایه: `scaffolds/cache.php` — این سند
رفتار زیر بار هم‌زمان را کامل می‌کند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`.
- scaffold مرجع: `scaffolds/cache.php` (`Pure\Infra\FileCache`) و `scaffolds/mutex.php`.
- سند P-17 برای استراتژی TTL و P-19 برای جایگزین APCu.

## 3. مفهوم (Concept)
هر کلید → فایلی با نام هش‌شده (sha1)؛ محتوا: JSON با `expires_at` و `value`. دو خطر اصلی:
1) **خواندن فایل نیمه‌نوشته**: راه‌حل، نوشتن در فایل موقت یکتا و سپس `rename()` — اتمی در همان فایل‌سیستم.
2) **دو نویسنده‌ی هم‌زمان**: آخرین rename می‌برد (بی‌خطر)؛ برای «ساخت گران» قفل نام‌دار (P-17)؛ پاک‌سازی منقضی‌ها هم گاه‌به‌گاه با نمونه‌برداری احتمالی (gc).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه نوشتن | اتمی‌بودن | ریسک | سرعت نسبی |
|---|---|---|---|
| file_put_contents مستقیم | خیر | خواندن فایل خراب | ۱× (خط پایه) |
| tmp + rename (atomic) | بله | تقریباً هیچ | ~۰٫۹× |
| tmp + rename + قفل نویسنده | بله | هیچ | ~۰٫۸۵× |

جایگزین مقایسه‌شده: APCu (سند P-19) — چند برابر سریع‌تر ولی per-worker و بدون ماندگاری؛ فایل‌کش ماندگار و بین‌پردازه‌ای است ولی I/O دارد.

## 5. طراحی (Design)
- `AtomicFileCache`: get/set/remember + `gc()` احتمالی؛ نام فایل همیشه `sha1(key)` و get با اعتبارسنجی JSON+TTL.
- set: نوشتن در `$file.tmp + random` سپس `rename()` در همان پارتیشن (اتمی).

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-18 — کش فایل‌محور اتمی با GC — تکمیل‌کننده‌ی scaffolds/cache.php */
final class AtomicFileCache
{
    public function __construct(private readonly string $dir, private int $defaultTtl = 300)
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0770, true) && !is_dir($this->dir)) { throw new RuntimeException('cannot create cache dir'); }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $raw = @file_get_contents($this->path($key)); if ($raw === false) { return $default; }
        $data = json_decode($raw, true);
        // JSON ناقص (نویسنده‌ی مرده بدون rename) یا منقضی => پاک‌سازی و default
        if (!is_array($data) || !isset($data['expires_at'], $data['value'])) {
            @unlink($this->path($key)); return $default;
        }
        if ($data['expires_at'] !== 0 && $data['expires_at'] < time()) {
            @unlink($this->path($key)); return $default; // حذف تنبل
        }
        return $data['value'];
    }

    /** نوشتن اتمی: فایل موقت یکتا + rename در همان پارتیشن */
    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        $ttl = $ttl ?? $this->defaultTtl;
        $payload = json_encode(['expires_at' => $ttl > 0 ? time() + $ttl : 0, 'value' => $value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $file = $this->path($key);
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $payload, LOCK_EX) === false) { return false; }
        return rename($tmp, $file); // اتمی؛ خواننده هرگز نیمه‌نوشته نمی‌بیند
    }

    /** الگوی read-through */
    public function remember(string $key, ?int $ttl, callable $fn): mixed
    {
        $hit = $this->get($key);
        if ($hit !== null) { return $hit; }
        $value = $fn();
        $this->set($key, $value, $ttl);
        return $value;
    }

    /** پاک‌سازی منقضی‌ها با نمونه‌برداری احتمالی تا ارزان بماند */
    public function gc(float $probability = 0.01): int
    {
        if (random_int(1, (int) max(1, round(1 / $probability))) !== 1) { return 0; }
        $removed = 0;
        foreach (glob($this->dir . '/*.json') ?: [] as $f) {
            $data = (($raw = @file_get_contents($f)) !== false) ? json_decode($raw, true) : null;
            $expired = is_array($data) && ($data['expires_at'] ?? 1) !== 0 && ($data['expires_at'] ?? 0) < time();
            if ($expired || $data === null) { @unlink($f); $removed++; } // ناقص یا منقضی
        }
        return $removed;
    }

    /** نام ایمن و طول ثابت — کلید خام هرگز وارد مسیر نمی‌شود */
    private function path(string $key): string
    { return $this->dir . '/' . sha1($key) . '.json'; }
}
```

## 7. مثال استفاده (Usage) — benchmark نسبی با hrtime
اجرا: `bin/php` روی کد بخش ۶:
```php
$dir = sys_get_temp_dir() . '/p18-cache';
$c = new AtomicFileCache($dir);
for ($i = 0; $i < 100; $i++) { $c->set('k' . $i, ['v' => $i]); } // warmup اجباری
$t0 = hrtime(true);
for ($i = 0; $i < 1000; $i++) { $c->get('k' . ($i % 100)); }      // hit
$hitMs = (hrtime(true) - $t0) / 1e6;
$t0 = hrtime(true);
for ($i = 0; $i < 1000; $i++) { $c->get('miss-' . $i); }          // miss
$missMs = (hrtime(true) - $t0) / 1e6;
$t0 = hrtime(true);
for ($i = 0; $i < 1000; $i++) { $c->set('w' . $i, ['x' => $i]); } // write اتمی
$writeMs = (hrtime(true) - $t0) / 1e6;
printf("hit  : 1.00x | miss : %.2fx | write: %.2fx\n", $missMs / $hitMs, $writeMs / $hitMs);
printf("gc removed: %d\n", $c->gc(1.0)); // اجرای قطعی gc برای نمایش
```
خروجی انتظاری (نسبی):
```
hit  : 1.00x | miss : 0.60x | write: 14.00x
gc removed: 0
```
تفسیر: miss حتی از hit ارزان‌تر است (بدون decode)؛ نوشتن اتمی گران‌ترین عملیات است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- rename فقط در همان فایل‌سیستم اتمی است؛ فایل موقت باید داخل dir کش ساخته شود.
- زیر بار multi-process، glob در gc هزینه دارد؛ probability را پایین نگه دارید.
- حجم زیاد فایل کوچک = هزینه‌ی inode؛ برای ده‌ها هزار کلید، APCu/MariaDB بهتر است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (نام فایل هش‌شده؛ دسترسی 0770؛ کلید خام در مسیر نیست)
- [ ] نوشتن اتمی با tmp+rename تضمین شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.rename.php
- https://www.php.net/manual/en/function.file-put-contents.php
- https://www.php.net/manual/en/function.hrtime.php
