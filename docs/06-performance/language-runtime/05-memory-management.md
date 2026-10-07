# P-05 — Memory Management

## 1. هدف (Purpose)
کنترل مصرف حافظه در PHP 8.x: مدیریت چرخه‌های مرجع با `gc_collect_cycles`، ساخت کش‌های بدون نشت با `WeakMap`، و سنجش واقعی با `memory_get_peak_usage` در benchmarkها.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x (برای `WeakMap` حداقل 8.0).
- اجرا با `bin/php`؛ ارجاع به `scaffolds/container.php` که رزولوشن وابستگی‌ها را با `WeakMap` انجام می‌دهد.

## 3. مفهوم (Concept)
Reference Counting در PHP حافظه‌ی اکثر اشیاء را بلافاصله آزاد می‌کند، اما چرخه‌های مرجع (`a->b = b; b->a = a`) با شمارنده به هیچ‌جا آزاد نمی‌شوند؛ فقط Collector چرخه‌ای (`gc_collect_cycles`) این‌ها را می‌بیند. مشکل دوم «نشت کش» است: اگر value در کش به کلید وابسته به عمر یک شیء باشد ولی کش با کلید قوی نگهش دارد، هرگز آزاد نمی‌شود. `WeakMap` مرجع ضعیف به کلید می‌سازد: تا وقتی کلید (شیء) زنده است entry هست؛ با `unset` کلید، entry و value به‌طور خودکار جمع می‌شوند — الگویی که `scaffolds/container.php` برای جلوگیری از نشت رزولوشن‌ها استفاده می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| ساختار کش | عمر value | هزینه‌ی زمانی | ریسک نشت | توصیه |
|---|---|---|---|---|
| آرایه با کلید `spl_object_id` | تا پاک‌سازی دستی | ~1.00x | بالا (دستی) | فقط طول عمر کامل Request |
| آرایه با کلید رشته‌ای + TTL | با پاک‌سازی دوره‌ای | 1.1x تا 1.4x | متوسط | Cache دیسکی (scaffolds/cache.php) |
| `WeakMap` (کلید شیء) | هم‌زمان با عمر کلید | ~1.0x تا 1.3x | صفر | کش per-object و Container |
| `gc_collect_cycles` دستی | آزادی چرخه‌ها | توقف کوتاه | — | پس از حلقه‌های سنگین |

جایگزین: بازنویسی داده به ساختار بدون مرجع (نقطه‌ی اشتراک با P-06) کم‌هزینه‌تر از تکیه بر GC است؛ GC راه‌حل آخر است نه پیش‌فرض.

## 5. طراحی (Design)
- benchmarkها با `memory_get_peak_usage(true)` سنجیده می‌شوند؛ peak در طول پروسه یکنواخت است پس ترتیب فازها اهمیت دارد (فاز کم‌مصرف اول اجرا شود).
- کش per-object با `WeakMap`؛ کش رشته‌کلید با TTL و پاک‌سازی دوره‌ای.
- پس از حلقه‌های بزرگ که مرجع می‌سازند، `unset` + `gc_collect_cycles()` صریح.
- سنجش به‌صورت دو اجرای جدا (`array` در برابر `weak`) برای مقایسه‌ی نسبی تمیز.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// مدیریت حافظه: چرخه‌ی مرجع، GC و کش WeakMap — اجرا: bin/php memory-bench.php array|weak
$mode = ($argv[1] ?? 'array') === 'weak' ? 'weak' : 'array';
final class Node { public ?Node $peer = null; public function __construct(public readonly int $id) {} }
// ۱) چرخه‌ی مرجع و نقش gc_collect_cycles
$a = new Node(1); $b = new Node(2); $a->peer = $b; $b->peer = $a; // چرخه‌ی مرجع
unset($a, $b); // مرجع بیرونی قطع شد؛ دو شیء همچنان به هم اشاره دارند
echo 'gc collected: ' . gc_collect_cycles() . "\n"; // بدون GC این دو تا پایان پروسه زنده می‌ماندند
// ۲) کش: کلیدها شیء هستند و value هم شیء
$N = 15000;
$makeKeys = static function (int $n): array { $r = []; for ($i = 0; $i < $n; $i++) { $r[] = new Node($i); } return $r; };
if ($mode === 'array') {
    $cache = []; // کلید = spl_object_id؛ value قوی نگه داشته می‌شود حتی وقتی کلید از بین برود (نشت بالقوه)
    $keys = $makeKeys($N);
    for ($w = 0; $w < 500; $w++) { $cache[spl_object_id($keys[$w])] = new Node($w); } // warmup الزامی
    $t = hrtime(true);
    foreach ($keys as $k) { $cache[spl_object_id($k)] = new Node($k->id); }
    $d = hrtime(true) - $t;
    $peak = memory_get_peak_usage(true);
    unset($keys); gc_collect_cycles();
    printf("array: time=%.1fms | peak=%.1fMB | usageAfterUnset=%.1fMB | count=%d\n", $d / 1e6, $peak / 1048576, memory_get_usage(true) / 1048576, count($cache));
} else {
    $cache = new WeakMap(); // value فقط تا وقتی کلید (شیء) زنده است نگه داشته می‌شود
    $keys = $makeKeys($N);
    for ($w = 0; $w < 500; $w++) { $cache[$keys[$w]] = new Node($w); } // warmup الزامی
    $t = hrtime(true);
    foreach ($keys as $k) { $cache[$k] = new Node($k->id); }
    $d = hrtime(true) - $t;
    $peak = memory_get_peak_usage(true);
    unset($keys); gc_collect_cycles();
    printf("weak : time=%.1fms | peak=%.1fMB | usageAfterUnset=%.1fMB (با حالت array مقایسه کنید)\n", $d / 1e6, $peak / 1048576, memory_get_usage(true) / 1048576);
}
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی دو اجرا (array در برابر weak) معتبر است.
```

## 7. مثال استفاده (Usage)

```bash
bin/php memory-bench.php array
bin/php memory-bench.php weak
```

خروجی انتظاری (نسبت‌ها تیپیکال است):

```text
gc collected: 2
array: time=12.4ms | peak=9.1MB | usageAfterUnset=9.0MB | count=15000
weak : time=13.1ms | peak=5.2MB | usageAfterUnset=0.8MB
```

| ساختار | نسبت زمان | نسبت peak حافظه | حافظه پس از حذف کلیدها |
|---|---|---|---|
| کش Array (پایه) | 1.00x | 1.00x | دست‌نخورداده — نشت |
| کش WeakMap | ~1.0x تا 1.3x | ~0.5x تا 0.6x | آزاد می‌شود |

## 8. محدودیت‌ها و هشدارها (Limitations)
- کلید `WeakMap` فقط می‌تواند شیء باشد؛ برای کلید رشته‌ای از کش TTL استفاده کنید.
- `spl_object_id` پس از آزاد شدن شیء ممکن است بازیافت و به شیء دیگر داده شود؛ مبنای کلید قوی قرار ندهید.
- `gc_collect_cycles` هزینه دارد؛ در حلقه‌ی داغ صدا نزنید — فقط پس از مرزهای منطقی (پایان batch).
- peak حافظه یکنواخت است؛ در sandbox با پروسه‌های ephemeral و بدون حافظه‌ی مشترک بین Requestها، فقط مقایسه‌ی نسبی بین دو اجرای جداگانه معتبر است.
- `memory_limit` سرانجام سخت است؛ هیچ تکنیکی جای طراحی داده‌ی جریانی (P-06) را نمی‌گیرد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] benchmark دوپارامتری است و peak حافظه گزارش می‌شود

## 10. منابع و ارجاعات (References)
- WeakMap: https://www.php.net/manual/en/class.weakmap.php
- Garbage Collection: https://www.php.net/manual/en/features.gc.php
- gc_collect_cycles: https://www.php.net/manual/en/function.gc-collect-cycles.php
