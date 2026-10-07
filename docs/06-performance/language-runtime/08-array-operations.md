# P-08 — Array Operations

## 1. هدف (Purpose)
بهینه‌سازی عملیات آرایه در PHP 8.x: جایگزینی `in_array` با lookup هش‌محور، شناخت هزینه‌ی `array_map`/`array_filter` در برابر حلقه، و استفاده‌ی درست از `array_column` — با benchmark نسبی و hrtime(true).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرا با `bin/php`.
- آشنایی با توابع: `in_array`, `array_flip`, `isset`, `array_map`, `array_filter`, `array_column`.

## 3. مفهوم (Concept)
سه قانون طلایی:
1) **عضویت**: `in_array` جست‌وجوی خطی O(n) است؛ در آرایه‌ی بزرگ و جست‌وجوی مکرر، یک‌بار `array_flip` کنید و با `isset($map[$v])` در O(1) بپرسید. هزینه‌ی flip یک‌بار در برابر هزاران پرس‌وجو تقریباً همیشه می‌ارزد.
2) **تبدیل/پالایش**: `array_map` + `array_filter` دو پاس و دو آرایه‌ی میانی می‌سازند و callback یعنی سربار فراخوانی تابع؛ یک `foreach` یک‌پاسه معمولاً سریع‌تر است اما کد کمی بلندتر.
3) **استخراج ستون**: `array_column` پیاده‌سازی C دارد و از حلقه‌ی دستی سریع‌تر است؛ با آرگومان سوم، ایندکس‌گذاری با کلید دلخواه هم می‌دهد.
قانون کلی: پیچیدگی الگوریتمی (O(n) به O(1)) از میکرو-بهینه‌سازی توابع مهم‌تر است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| عملیات | روش پایه | روش بهینه | نسبت تیپیکال |
|---|---|---|---|
| جست‌وجوی عضویت (m پرس‌وجو) | `in_array` O(n·m) | `array_flip` + `isset` | isset ≈ 0.02x |
| تبدیل + پالایش | map + filter (دو پاس) | foreach یک‌پاسه | حلقه ≈ 0.6x از ترکیب |
| استخراج ستون | foreach دستی | `array_column` | ≈ 0.4x تا 0.6x |
| مرتب‌سازی مکرر | sort در هر بار خواندن | یک‌بار در build + ایندکس | وابسته به m |

جایگزین: اگر دیتا از دیتابیس می‌آید، بهترین «عملیات آرایه» اغلب اجرای همان منطق در SQL است (P-12)؛ آرایه‌ی بزرگ در PHP یعنی حافظه و کپی.

## 5. طراحی (Design)
- هر مجموعه‌ای که مکرر روی آن جست‌وجو می‌شود، در نقطه‌ی ساخت به map هش تبدیل می‌شود.
- تبدیل‌های ساده در حلقه‌ی داغ با foreach؛ ترکیب‌های خوانا با map/filter فقط خارج از مسیر داغ.
- benchmark با ۱۰۰۰ پرس‌وجوی عضویت روی ۲۰هزار عنصر؛ warmup الزامی؛ بهترین زمان از چند پاس.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// benchmark عملیات آرایه — اجرا: bin/php array-bench.php
$rows = [];
foreach (range(1, 20000) as $i) { $rows[] = ['id' => $i, 'name' => "u$i", 'score' => $i % 100]; }
$ids = array_column($rows, 'id'); // ستون id برای تست عضویت
// warmup الزامی
in_array(19999, $ids, true);
$t = hrtime(true);
for ($r = 0; $r < 1000; $r++) { $hit = in_array(19999, $ids, true); } // O(n) در هر جست‌وجو
$dIn = hrtime(true) - $t;
$map = array_flip($ids); // یک‌بار هزینه → برای همیشه O(1)
$t = hrtime(true);
for ($r = 0; $r < 1000; $r++) { $hit = isset($map[19999]); }
$dIs = hrtime(true) - $t;
// ترکیب map+filter در برابر حلقه‌ی یک‌پاسه
$t = hrtime(true);
$m1 = array_map(static fn(array $r): int => $r['score'] * 2, $rows);
$f1 = array_filter($m1, static fn(int $v): bool => $v > 50);
$dCbs = hrtime(true) - $t;
$t = hrtime(true);
$out = [];
foreach ($rows as $r) { $v = $r['score'] * 2; if ($v > 50) { $out[] = $v; } }
$dLoop = hrtime(true) - $t;
// array_column در برابر حلقه‌ی استخراج
$t = hrtime(true);
$names = array_column($rows, 'name', 'id');
$dCol = hrtime(true) - $t;
$t = hrtime(true);
$names2 = [];
foreach ($rows as $r) { $names2[$r['id']] = $r['name']; }
$dColL = hrtime(true) - $t;
printf("in_array vs isset   : in_array=1.00x | isset=%.3fx\n", $dIs / $dIn);
printf("map+filter vs loop  : ترکیب=1.00x | foreach=%.2fx\n", $dLoop / $dCbs);
printf("column loop vs built: foreach=1.00x | array_column=%.2fx\n", $dCol / $dColL);
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی معتبر است.
```

## 7. مثال استفاده (Usage)

```bash
bin/php array-bench.php
```

خروجی انتظاری (نسبت‌ها تیپیکال است):

```text
in_array vs isset   : in_array=1.00x | isset=0.015x
map+filter vs loop  : ترکیب=1.00x | foreach=0.62x
column loop vs built: foreach=1.00x | array_column=0.48x
```

| عملیات | روش | نسبت |
|---|---|---|
| عضویت (۱۰۰۰ جست‌وجو × ۲۰k) | in_array | 1.00x |
| عضویت | array_flip + isset | ~0.01x تا 0.05x |
| تبدیل+پالایش | foreach یک‌پاسه | ~0.5x تا 0.7x از ترکیب |
| استخراج ستون | array_column | ~0.4x تا 0.6x از حلقه |

## 8. محدودیت‌ها و هشدارها (Limitations)
- `array_flip` مقدارهای غیر int/string را دور می‌ریزد؛ فقط برای لیست مقادیر اسکالر معتبر است.
- flip خودش O(n) و حافظه‌گیر است؛ اگر فقط یکی-دو جست‌وجو دارید، `in_array` ساده‌تر و بهتر است.
- حلقه‌ی دستی ممکن است با تغییر دیتاسرچر خراب شود؛ خوانایی تیم را در تصمیم لحاظ کنید.
- در sandbox با پروسه‌های ephemeral و php -S تک‌نخی، فقط مقایسه‌ی نسبی معتبر است؛ اعداد مطلق معنا ندارند.
- آرایه‌های PHP حافظه‌ی مضاعفی نسبت به داده‌ی خام مصرف می‌کنند؛ برای میلیون‌ها سطر، جریان‌کاوی (P-06) یا دیتابیس (P-12) را جایگزین کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ in_array روی مجموعه‌ی بزرگ در مسیر داغ باقی نمانده است

## 10. منابع و ارجاعات (References)
- in_array: https://www.php.net/manual/en/function.in-array.php
- array_column: https://www.php.net/manual/en/function.array-column.php
- array_flip: https://www.php.net/manual/en/function.array-flip.php
