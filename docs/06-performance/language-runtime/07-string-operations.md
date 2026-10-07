# P-07 — String Operations

## 1. هدف (Purpose)
بهینه‌سازی کار با رشته‌ها در PHP 8.x: پرهیز از الحاق مکرر در حلقه‌های بزرگ (الگوی Buffer)، شناخت هزینه‌ی `implode`/`explode` و توابع پرکاربرد، با benchmark نسبی و hrtime(true).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرا با `bin/php`.
- آشنایی با توابع پایه: `implode`, `explode`, `sprintf`, `str_repeat`, `substr`.

## 3. مفهوم (Concept)
رشته‌ها در PHP immutable هستند؛ هر `$s .= "x"` ممکن است کل رشته را کپی کند و در حلقه‌ی بزرگ به رفتار O(n²) برسد. الگوی درست **Buffer** است: قطعه‌ها را به آرایه push کنید و آخر کار یک‌بار `implode` — این تابع در سطح C تک‌پاسه است و سریع. `explode` کل رشته را به آرایه تبدیل می‌کند؛ روی ورودی بزرگ، پارامتر `limit` یا پیمایش جریانی (fgetcsv/fgets — P-06) بهتر است. `sprintf` خوانا است اما گران‌تر از الحاق ساده/interpolation؛ در حلقه‌ی داغ از interpolation استفاده کنید و `sprintf` را برای فرمت‌های پیچیده نگه دارید. `number_format` و توابع mb_* هم نسبتاً گران‌اند؛ در مسیر داغ مینیمال صدا بزنید.

## 4. تحلیل گزینه‌ها (Trade-offs)

| الگو | پیچیدگی | سربار کپی | توصیه |
|---|---|---|---|
| الحاق در حلقه (`$s .=`) | تا O(n²) | زیاد | پرهیز برای n بزرگ |
| Buffer آرایه‌ای + `implode` | O(n) | یک‌بار | توصیه‌شده |
| `sprintf` در حلقه + implode | O(n) | یک‌بار + هزینه‌ی فرمت | خوانایی مهم‌تر از سرعت |
| `str_repeat` برای الگوی ثابت | O(n) | حداقل | وقتی قطعه‌ها یکسان‌اند |

جایگزین: خروجی مستقیم با `echo` در قالب‌ها (بدون ساخت رشته‌ی کامل) حافظه‌ی کمتری می‌گیرد اما کنترل خروجی (هدر، طول) را سخت می‌کند؛ در Response آبجکت معماری Pure رشته‌ی کامل لازم است، پس Buffer انتخاب درست است.

## 5. طراحی (Design)
- هر ساخت رشته‌ی تجمعی (لاگ، CSV، گزارش، خروجی قالب) با الگوی Buffer: `[] ... implode`.
- benchmark سه الگو با بهترین زمان از ۳ پاس (کاهش نویز) و warmup الزامی.
- مقادیر بین قطعه‌ها با interpolation ساخته می‌شوند تا هزینه‌ی فرمت جدا شود.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// benchmark عملیات رشته — اجرا: bin/php string-bench.php
function buildConcat(int $n): string { // الحاق مکرر: کپی‌های متعدد — ضدالگو
    $s = '';
    for ($i = 0; $i < $n; $i++) { $s .= "i{$i};"; }
    return $s;
}
function buildBuffer(int $n): string { // الگوی بافر: آرایه + یک implode — توصیه‌شده
    $b = [];
    for ($i = 0; $i < $n; $i++) { $b[] = "i{$i};"; }
    return implode('', $b);
}
function buildSprintf(int $n): string { // sprintf در حلقه: خواناتر اما گران‌تر
    $b = [];
    for ($i = 0; $i < $n; $i++) { $b[] = sprintf('i%d;', $i); }
    return implode('', $b);
}
$N = 50_000;
buildConcat(5_000); buildBuffer(5_000); buildSprintf(5_000); // warmup الزامی
$R = [];
foreach (['concat' => 'buildConcat', 'buffer' => 'buildBuffer', 'sprintf' => 'buildSprintf'] as $k => $fn) {
    $best = PHP_FLOAT_MAX;
    for ($r = 0; $r < 3; $r++) { $t = hrtime(true); $fn($N); $best = min($best, hrtime(true) - $t); }
    $R[$k] = $best;
}
printf("concat  relative: 1.00x\nbuffer  relative: %.2fx\nsprintf relative: %.2fx\n", $R['buffer'] / $R['concat'], $R['sprintf'] / $R['concat']);
// نمونه‌ی هزینه‌ی explode: با limit ارزان‌تر است چون بخش‌های کمتری تخصیص می‌شود
$csv = buildBuffer($N);
$t = hrtime(true); $parts = explode(';', $csv); $dAll = hrtime(true) - $t;
$t = hrtime(true); $head = explode(';', $csv, 11); $dLim = hrtime(true) - $t;
printf("explode relative: full=1.00x | limit=11 => %.2fx\n", $dLim / $dAll);
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی معتبر است.
```

## 7. مثال استفاده (Usage)

```bash
bin/php string-bench.php
```

خروجی انتظاری (نسبت‌ها تیپیکال است):

```text
concat  relative: 1.00x
buffer  relative: 0.22x
sprintf relative: 0.48x
explode relative: full=1.00x | limit=11 => 0.07x
```

| الگو | نسبت زمان (n=50k) |
|---|---|
| الحاق در حلقه (پایه) | 1.00x |
| Buffer + implode | ~0.15x تا 0.30x |
| sprintf + implode | ~0.4x تا 0.7x |
| explode با limit در برابر کامل | به‌اندازه‌ی نسبت قطعه‌ها کمتر |

نکته: با بزرگ‌تر شدن n، نسبت ضدالگوی concat بدتر می‌شود (رفتار شبه‌ترکیبی)؛ در n=200k اختلاف معمولاً چند برابر گزارش‌ بالا می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- برای رشته‌های کوچک و حلقه‌های کوتاه، تفاوت‌ها ناچیز است؛ سادگی کد را فدای میکرو-بهینه‌سازی نکنید.
- `implode` با جداکننده‌ی طولانی، رشته‌ی نهایی بزرگ تخصیص می‌دهد؛ برای خروجی‌های MB-سایز، ساخت جریانی (echo قطعه‌ای) را بسنجید.
- در sandbox با پروسه‌های ephemeral و php -S تک‌نخی، cache CPU/دیسک بین اجراها گرم نیست؛ فقط مقایسه‌ی نسبی معتبر است.
- توابع mb_* روی رشته‌های UTF-8 ضروری‌اند اما هزینه‌ی ثابت بیشتری دارند؛ روی مسیر داغ تعداد فراخوانی را کم کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ الحاق تجمعی داخل حلقه‌ی بزرگ باقی نمانده است

## 10. منابع و ارجاعات (References)
- implode: https://www.php.net/manual/en/function.implode.php
- explode: https://www.php.net/manual/en/function.explode.php
- sprintf: https://www.php.net/manual/en/function.sprintf.php
