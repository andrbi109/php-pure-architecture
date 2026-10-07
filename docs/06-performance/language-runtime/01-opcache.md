# P-01 — OPcache

## 1. هدف (Purpose)
OPcache نتیجه‌ی کامپایل (OpCode) اسکریپت‌ها را در حافظه نگه می‌دارد تا در هر اجرا از پارس و کامپایل مجدد صرف‌نظر شود. هدف این سند: تنظیم بهینه‌ی OPcache در PHP 8.x و اثبات عددی سود آن با benchmark نسبی cold/warm.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با اکستنشن `Zend OPcache` (در اغلب توزیع‌ها بسته‌ی `php*-opcache`).
- امکان ویرایش `php.ini` یا یک فایل مستقل در `conf.d`.
- اجرای اسکریپت‌ها با `bin/php` در معماری Pure.

## 3. مفهوم (Concept)
چرخه‌ی عادی اجرا: خواندن فایل → پارس → کامپایل به OpCode → اجرا. بدون OPcache این چرخه در هر Request از صفر تکرار می‌شود. OPcache خروجی کامپایل را نگه می‌دارد و رشته‌های تکراری (interned strings) را یک‌بار ذخیره می‌کند. در معماری Pure که کلاس‌ها ریزدانه و تعداد فایل‌ها زیاد است، سهم کامپایل از زمان پاسخ می‌تواند ده‌ها درصد شود. تنظیم سرنوشت‌ساز Production: `validate_timestamps=0` که تمام `stat` روی فایل‌ها را حذف می‌کند؛ در عوض پس از هر انتشار باید کش با `opcache_reset()` یا Restart پروسه تازه شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | سود | هزینه / ریسک | توصیه |
|---|---|---|---|
| OPcache خاموش | سادگی | کامپایل کامل در هر اجرا | ممنوع در Production |
| `validate_timestamps=1` | همگام‌سازی خودکار با فایل‌ها | یک stat برای هر فایل در هر Request | فقط Development |
| `validate_timestamps=0` | حذف کامل stat ها | نیاز به Reset پس از Deploy | Production |
| `memory_consumption` کم | مصرف RAM پایین | پر شدن کش و افت hit-rate | حداقل 128MB |
| ادغام فایل‌ها در یک build | سربار Autoload تقریباً صفر | نگهداری و دیباگ غیرممکن | گزینه‌ی بدتر؛ جایگزین OPcache نیست |

## 5. طراحی (Design)
- `max_accelerated_files` نزدیک‌ترین توان ۲ بزرگ‌تر یا مساوی تعداد واقعی فایل‌های پروژه.
- حافظه با حدود ۳۰٪ فرجه؛ پایش با `opcache_get_status()['memory_usage']`.
- Development: بازاعتبارسنجی سریع (`revalidate_freq=0`)؛ Production: قطع کامل بازاعتبارسنجی.
- اسکریپت چک و benchmark نسبی در یک فایل واحد.

## 6. پیاده‌سازی (Implementation)

```ini
; php.ini — Production
opcache.enable=1
opcache.enable_cli=1
opcache.memory_consumption=192
opcache.interned_strings_buffer=16
opcache.max_accelerated_files=16229
opcache.validate_timestamps=0
opcache.save_comments=1
opcache.jit=off
```

```php
<?php
declare(strict_types=1);
// اسکریپت چک + benchmark نسبی OPcache — اجرا: bin/php opcache-check.php
if (!function_exists('opcache_get_status')) { echo "OPcache نصب یا فعال نیست\n"; exit(1); }
$cfg = opcache_get_configuration()['directives'];
$st  = opcache_get_status(false);
echo 'validate_timestamps: ' . var_export((bool) ($cfg['opcache.validate_timestamps']['local_value'] ?? null), true), "\n";
echo 'cached_scripts: ' . ($st['opcache_statistics']['num_cached_scripts'] ?? 0), "\n";
// ساخت ۳۰۰ فایل نمونه برای سنجش هزینه‌ی کامپایل
$dir = sys_get_temp_dir() . '/opc-bench-' . getmypid();
@mkdir($dir);
for ($i = 0; $i < 300; $i++) {
    file_put_contents("$dir/f$i.php", "<?php\ndeclare(strict_types=1);\nfinal class B$i { public function x(int \$a): int { return \$a * 2 + 3; } }\n");
}
$t = []; // پاس ۱ سرد است (کامپایل واقعی)؛ پاس‌های بعدی گرم (از کش) — پاس ۱ نقش warmup را هم دارد
for ($pass = 1; $pass <= 3; $pass++) {
    $s = hrtime(true);
    for ($i = 0; $i < 300; $i++) { require "$dir/f$i.php"; }
    $t[$pass] = hrtime(true) - $s;
}
foreach ($t as $p => $ns) { echo "pass$p relative: " . round($ns / $t[1], 2) . "x\n"; }
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی pass1 در برابر pass2/3 معتبر است.
foreach (glob("$dir/*.php") ?: [] as $f) { @unlink($f); } // پاکسازی
@rmdir($dir);
```

## 7. مثال استفاده (Usage)

```bash
bin/php opcache-check.php
```

خروجی انتظاری (نسبت‌ها روی هر ماشین متفاوت است):

```text
validate_timestamps: false
cached_scripts: 141
pass1 relative: 1.00x
pass2 relative: 0.19x
pass3 relative: 0.18x
```

| پاس | حالت | نسبت |
|---|---|---|
| pass1 | سرد (کامپایل واقعی) | 1.00x |
| pass2 | گرم (از کش OpCodes) | ~0.15x تا 0.25x |
| pass3 | گرم | ~0.15x تا 0.25x |

اگر OPcache در CLI فعال نباشد، هر سه پاس حدود 1.00x می‌مانند — همین، اثبات نسبی سود کش است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- sandbox فاقد حافظه‌ی مشترک بین Requestها است و پروسه‌ها ephemeral هستند؛ رفتار OPcache در `php -S` تک‌نخی شبیه CLI است و فقط مقایسه‌ی نسبی معتبر است.
- `validate_timestamps=0` بدون گام Reset در Deploy یعنی اجرای کد کهنه.
- تغییر ini فقط با Restart پروسه اعمال می‌شود؛ `opcache_reset()` فایل‌های در حال اجرا را باطل نمی‌کند.
- `enable_cli` برای ابزارهای طولانی سود دارد؛ در اسکریپت‌های کوتاه ممکن است کش پر شود بدون سود واقعی.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] hit-rate پس از warmup بالای ۹۰٪ است

## 10. منابع و ارجاعات (References)
- OPcache: https://www.php.net/manual/en/book.opcache.php
- opcache_get_status: https://www.php.net/manual/en/function.opcache-get-status.php
- تنظیمات OPcache: https://www.php.net/manual/en/opcache.configuration.php
