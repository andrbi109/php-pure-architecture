# P-02 — JIT

## 1. هدف (Purpose)
JIT بخشی از OPcache در PHP 8 است که OpCodes را به کد ماشین تبدیل می‌کند. هدف این سند: فعال‌سازی درست، انتخاب حالت `tracing` یا `function`، و شفاف‌سازی اینکه برای وب‌اپلیکیشن عادی سود تقریباً صفر است و فقط بار CPU-محور CLI بهره می‌برد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با OPcache فعال (سند P-01).
- معماری CPU پشتیبانی‌شده (x86_64 یا ARM64).
- اجرای benchmark با `bin/php`.

## 3. مفهوم (Concept)
JIT دو حالت اصلی دارد:
- `tracing` (مثل `1254`): فقط «مسیرهای داغ» که در اجرای واقعی شناسایی شوند کامپایل می‌شوند؛ انتخاب پیش‌فرض PHP و بهترین توازن.
- `function` (مثل `1205`): کل توابع به‌صورت eager کامپایل می‌شوند؛ سربار warmup بیشتر.
کلید اصلی `opcache.jit_buffer_size` است (صفر یعنی خاموش). JIT حافظه‌ی جدا از کش OpCodes مصرف می‌کند و به‌ازای هر پروسه بازکامپایل می‌شود. وب‌اپ معمولاً درخواست‌های کوتاه و عمدتاً I/O-محور دارد (کوئری، شبکه، قالب)؛ سهم CPU خالص از کل پاسخ کوچک است، پس سود JIT ناچیز و حتی منفی (هزینه‌ی warmup در هر پروسه‌ی ephemeral) می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| حالت | مناسب برای | هزینه | توصیه |
|---|---|---|---|
| `opcache.jit=off` | وب‌اپ عادی | صفر | پیش‌فرض Production |
| `tracing` (1254) | CLI سنگین و بلندمدت | حافظه‌ی JIT + warmup | فقط CPU-محور |
| `function` (1205) | توابع داغِ شناخته‌شده | warmup بیشتر از tracing | نادر |

جایگزین: بهینه‌سازی الگوریتم و کش (P-06 تا P-08 و P-12) تقریباً همیشه بازدهی بالاتری نسبت به JIT برای وب دارد؛ JIT جای بهینه‌سازی معماری را نمی‌گیرد.

## 5. طراحی (Design)
- Production وب: `opcache.jit=off` یا بدون تعریف `jit_buffer_size` (پیش‌فرض صفر).
- CLI سنگین: فعال‌سازی موضعی با `-d` بدون تغییر php.ini سراسری.
- benchmark مفهومی فقط برای درک مرتبه‌ی سود؛ نه برای گزارش عدد مطلق.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// benchmark مفهومی JIT — اجرا: bin/php jit-bench.php و سپس با -d opcache.jit=tracing
$mode = 'off';
if (function_exists('opcache_get_status')) {
    $s = opcache_get_status(false);
    $mode = ($s['jit']['enabled'] ?? false) ? ('on, buffer=' . ($s['jit']['buffer_size'] ?? 0)) : 'off';
}
echo "JIT: $mode\n";
// بار CPU-محور: سری‌های ریاضی سنگین
function cpuBound(int $n): float {
    $x = 0.0;
    for ($i = 1; $i <= $n; $i++) { $x += sqrt((float) $i) * sin((float) ($i % 7)) / (1.0 + (float) ($i % 13)); }
    return $x;
}
// بار سبک شبیه وب: شمارش و modulo (نمونه‌ی منطق کم‌هزینه‌ی درخواست‌های واقعی)
function webLike(int $n): int { $s = 0; for ($i = 0; $i < $n; $i++) { $s += ($i % 32) * (($i >> 3) % 8); } return $s; }
cpuBound(200_000); webLike(200_000); // warmup الزامی پیش از اندازه‌گیری
foreach (['cpu' => fn() => cpuBound(3_000_000), 'web-like' => fn() => webLike(5_000_000)] as $k => $fn) {
    $best = PHP_FLOAT_MAX;
    for ($r = 0; $r < 3; $r++) { $t = hrtime(true); $fn(); $best = min($best, hrtime(true) - $t); }
    printf("%-8s best: %.1f ms\n", $k, $best / 1e6);
}
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی دو اجرا (jit=off در برابر tracing) معتبر است.
```

## 7. مثال استفاده (Usage)

```bash
bin/php jit-bench.php                                                    # پایه: jit=off
bin/php -d opcache.jit=tracing -d opcache.jit_buffer_size=64M jit-bench.php  # حالت tracing
```

خروجی انتظاری (نسبت‌های تیپیکال؛ روی هر ماشین متفاوت است):

| بار | jit=off (پایه) | tracing (نسبی) |
|---|---|---|
| cpu (CLI سنگین) | 1.00x | ~0.55x تا 0.75x |
| web-like | 1.00x | ~0.95x تا 1.05x (بدون سود) |

```text
JIT: on, buffer=67108864
cpu      best: 91.2 ms
web-like best: 24.0 ms
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- برای وب‌اپ تقریباً هیچ سودی ندارد: درخواست کوتاه + I/O-محور + سربار warmup.
- JIT در هر پروسه بازکامپایل می‌شود؛ در sandbox با پروسه‌های ephemeral این هزینه همیشه پرداخت می‌شود.
- مصرف حافظه‌ی اضافی (`jit_buffer_size`) و ریسک باگ‌های ماشین‌حالت در نسخه‌های اولیه‌ی PHP 8.
- php -S تک‌نخی است و حافظه‌ی مشترک بین Requestها وجود ندارد؛ JIT بین درخواست‌ها به اشتراک نمی‌رسد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] benchmark با warmup انجام شده و فقط نسبت‌ها گزارش شده است

## 10. منابع و ارجاعات (References)
- تنظیمات JIT: https://www.php.net/manual/en/opcache.configuration.php
- OPcache: https://www.php.net/manual/en/book.opcache.php
