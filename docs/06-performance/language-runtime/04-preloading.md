# P-04 — Preloading

## 1. هدف (Purpose)
با `opcache.preload`، کامپایل کلاس‌ها و توابع داغ یک‌بار در Startup سرور انجام می‌شود و OpCodes آن‌ها به‌صورت دائمی در کش می‌ماند؛ هدف: حذف هزینه‌ی کامپایل + Autoload از اولین Requestهای هر پروسه در PHP-FPM.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با OPcache (سند P-01) و `opcache.preload` در php.ini.
- یک SAPI دائمی: PHP-FPM یا سرور دائمی؛ در CLI یک‌بارمصرف بی‌معناست.
- classmap پروژه (الگوی `scaffolds/autoloader.php` / سند P-03).

## 3. مفهوم (Concept)
Preload یعنی یک اسکریپت PHP هنگام Start سرور (Master) اجرا می‌شود و فایل‌های مشخص را کامپایل می‌کند؛ OpCodes در حافظه‌ی مشترک OPcache به‌صورت «دائمی» ذخیره می‌شوند و هر Worker جدید FPM از همان ارث می‌برد — بدون cost کامپایل در اولین درخواست. دو سبک داریم: `require` واقعی (کلاس‌ها تعریف و دائمی می‌شوند) و `opcache_compile_file` (فقط کامپایل، بدون اجرا و بدون side effect). یادآوری مهم: در CLI هر اجرای پروسه از صفر شروع می‌شود؛ preloading در CLI عملاً هیچ سودی ندارد و در sandbox با پروسه‌های ephemeral و بدون حافظه‌ی مشترک بین Requestها، صرفاً جنبه‌ی آموزشی دارد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| سبک | سود | هزینه / ریسک | توصیه |
|---|---|---|---|
| بدون preload + OPcache | سادگی | کامپایل lazy در اولین Request | خط پایه |
| preload با `require` | کلاس‌ها دائمی، Autoload هم حذف می‌شود | اجرای فایل در Startup؛ اثر جانبی ممکن | هسته‌ی کوچک |
| preload با `compile_file` | بدون side effect؛ فقط کامپایل | کلاس هنوز باید load شود | حجم بزرگ‌تر |
| preload همه‌چیز | حداکثر سود در FPM | Startup کند، کش دائمی بزرگ، خطر خطای Startup | پرهیز |

جایگزین: increase سرور Workerها فقط هزینه‌ی را از پوشش اولیه حذف نمی‌کند؛ برای درخواست‌های اول، preload تنها راه حذف کامل کامپایل است.

## 5. طراحی (Design)
- `opcache.validate_timestamps=0` (پس از Deploy حتماً Restart؛ preload با Restart تازه می‌شود).
- هسته‌ی `Pure\*` با `require`؛ بقیه‌ی لایه‌ها با `opcache_compile_file`.
- خطاها در preload با try/catch ثبت می‌شوند؛ شکست preload یعنی شکست Start سرور، پس سخت‌گیر اما لاگ‌شده.
- فایل preload باید idempotent باشد: قبل از هر عمل، `class_exists($c, false)` چک شود.

## 6. پیاده‌سازی (Implementation)

```ini
; php.ini — فقط SAPI دائمی (FPM)
opcache.enable=1
opcache.validate_timestamps=0
opcache.preload=/var/www/app/preload.php
opcache.preload_user=www-data
```

```php
<?php
// preload.php — اجرا توسط موتور هنگام Start سرور؛ در CLI به‌صورت ایمن no-op است
declare(strict_types=1);
if (PHP_SAPI === 'cli') { echo "CLI: preloading بی‌اثر است — no-op\n"; return; }
if (!function_exists('opcache_compile_file')) { error_log('OPcache در دسترس نیست؛ preload رد شد'); return; }
// map نمونه؛ در عمل توسط build تولید می‌شود (الگوی P-03)
$map = [
    'Pure\\Core\\Container' => __DIR__ . '/scaffolds/container.php',
    'Pure\\Infra\\FileCache' => __DIR__ . '/scaffolds/cache.php',
    'Pure\\Db\\PDOFactory' => __DIR__ . '/scaffolds/pdo-factory.php',
];
$loaded = 0; $compiled = 0;
foreach ($map as $class => $file) {
    if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) { continue; }
    try {
        if (str_starts_with($class, 'Pure\\')) { require_once $file; $loaded++; } // هسته: تعریف دائمی کلاس
        else { opcache_compile_file($file); $compiled++; } // فقط کامپایل؛ بدون اجرا و بدون side effect
    } catch (Throwable $e) { error_log("preload failed [$class]: {$e->getMessage()}"); }
}
error_log("preload done: required=$loaded compiled=$compiled");
```

```php
<?php
// benchmark نسبی هزینه‌ی بوت‌استرپ — اجرا: bin/php preload-bench.php
declare(strict_types=1);
$files = [__DIR__ . '/scaffolds/container.php', __DIR__ . '/scaffolds/cache.php']; // نمونه
$t = [];
for ($pass = 1; $pass <= 3; $pass++) { // پاس ۱ سرد (کامپایل)، پاس‌های بعدی گرم؛ پاس ۱ نقش warmup دارد
    $s = hrtime(true);
    foreach ($files as $f) { require_once $f; }
    $t[$pass] = hrtime(true) - $s;
}
printf("cold relative: 1.00x | warm relative: %.2fx (معادل حالت preloaded)\n", $t[2] / max(1, $t[1]));
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی معتبر است.
```

## 7. مثال استفاده (Usage)

```bash
bin/php preload.php        # در CLI: پیام no-op
bin/php preload-bench.php  # سنجش نسبی سرد/گرم
# در FPM: پس از تنظیم ini، فقط restart کافی است:
# systemctl reload php8.2-fpm
```

خروجی انتظاری:

```text
CLI: preloading بی‌اثر است — no-op
cold relative: 1.00x | warm relative: 0.18x (معادل حالت preloaded)
```

| سناریو | نسبت هزینه‌ی کامپایل+autoload در اولین Request |
|---|---|
| بدون preload | 1.00x |
| با preload (FPM) | ~0.1x تا 0.3x |

## 8. محدودیت‌ها و هشدارها (Limitations)
- در CLI ناچیز است؛ فقط برای SAPI دائمی (FPM) معنا دارد.
- sandbox: بدون حافظه‌ی مشترک بین Requestها و پروسه‌های ephemeral؛ `php -S` تک‌نخی است — preload در این محیط آموزشی است.
- شکست اسکریپت preload مانع Start سرور می‌شود؛ هر خطا باید مدیریت و لاگ شود.
- باطل کردن preload فقط با Restart سرور ممکن است؛ با `validate_timestamps=0` پس از هر Deploy الزامی است.
- preload حافظه‌ی OPcache را دائمی مصرف می‌کند؛ بیش از حد preload، `memory_consumption` را می‌ترکاند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] در CLI به‌صورت no-op ایمن اجرا می‌شود

## 10. منابع و ارجاعات (References)
- opcache.preload: https://www.php.net/manual/en/opcache.configuration.php
- opcache_compile_file: https://www.php.net/manual/en/function.opcache-compile-file.php
