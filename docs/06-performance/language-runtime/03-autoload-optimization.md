# P-03 — Autoload Optimization

## 1. هدف (Purpose)
کاهش هزینه‌ی بارگذاری کلاس‌ها با classmap ثابت به‌جای جست‌وجوی فایل‌سیستم در مسیر داغ (hot path). هدف عددی: نشان دادن شکاف نسبی میان «یک lookup آرایه‌ای» و «اسکن PSR-4/دایرکتوری» با hrtime(true).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرا با `bin/php`.
- مطالعه‌ی `scaffolds/autoloader.php` (کلاس `Pure\Autoload\Autoloader` با classmap).
- ساختار namespace منظم در کل پروژه.

## 3. مفهوم (Concept)
Autoload مسیر داغ هر Request است: هر کلاس پیش از استفاده باید resolve شود. سه استراتژی رایج:
1) **Classmap ثابت**: آرایه‌ی `کلاس => مسیر` که یک‌بار در build ساخته می‌شود؛ resolve با یک lookup آرایه‌ای O(1) و بدون دیسک.
2) **PSR-4**: تبدیل namespace به مسیر و آزمون وجود فایل؛ هر resolve حداقل یک `is_file` (stat روی دیسک).
3) **اسکن دایرکتوری**: جست‌وجو در چند مسیر نامزد؛ بدترین حالت با چند stat برای هر کلاس.
نکته‌ی کلیدی: در مسیر داغ از `file_exists` پرهیز کنید؛ علاوه بر هزینه‌ی stat، فراخوانی روی «نبودن» فایل کش stat را هم آلوده می‌کند. کلاس‌های `Pure` در این معماری با classmap لود می‌شوند (`scaffolds/autoloader.php`).

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی | هزینه‌ی هر resolve | نگهداری | توصیه |
|---|---|---|---|
| Classmap ثابت | ~O(1)، بدون دیسک | به‌روزرسانی map پس از افزودن کلاس | توصیه‌شده |
| PSR-4 | یک یا چند stat دیسک | بدون نگهداری | فقط توسعه؛ تولید map در build |
| اسکن چند مسیر | چند stat، بدترین O(d) | ساده اما شکننده | پرهیز در مسیر داغ |

جایگزین رایج، `composer dump-autoload --optimize` است که همان classmap را می‌سازد؛ در معماری Pure بدون وابستگی خارجی، map را خودمان نگه می‌داریم (الگوی `scaffolds/autoloader.php`).

## 5. طراحی (Design)
- ثبت یک‌باره‌ی `Autoloader::register($map)` در نقطه‌ی ورود برنامه.
- map به‌صورت آرایه‌ی literal در PHP نگه داشته می‌شود تا خودش هم OPcache-پذیر باشد (P-01).
- fallback برای کلاس‌های ناموجود فقط در Development؛ در Production کلاسِ ناشناخته یعنی خطا.
- تولید/به‌روزرسانی map فقط در اسکریپت build، خارج از مسیر داغ.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// benchmark نسبی Autoload — اجرا: bin/php autoload-bench.php
final class AutoloadBench
{
    /** classmap ثابت: نام کامل کلاس => مسیر فایل — همان الگوی scaffolds/autoloader.php */
    private array $map = [];
    /** @var string[] ریشه‌های شبیه‌سازی‌شده‌ی PSR-4 */
    private array $roots = [];

    public function build(int $n, string $base): void {
        foreach (['a', 'b'] as $r) { @mkdir("$base/$r/A", 0777, true); $this->roots[] = "$base/$r"; }
        for ($i = 0; $i < $n; $i++) {
            $r = ($i % 2 === 0) ? 'a' : 'b';
            file_put_contents("$base/$r/A/C$i.php", "<?php\n// کلاس نمونه\nreturn true;\n");
            $this->map["App\\$r\\A\\C$i"] = "$base/$r/A/C$i.php";
        }
    }
    public function classmapResolve(string $c): ?string { return $this->map[$c] ?? null; } // O(1) — بدون دیسک
    public function psr4Resolve(string $c): ?string { // تبدیل namespace به مسیر + is_file (stat دیسک)
        $rel = str_replace('\\', '/', $c) . '.php';
        foreach ($this->roots as $r) { if (is_file("$r/$rel")) { return "$r/$rel"; } }
        return null;
    }
    public function scanResolve(string $c): ?string { // بدترین حالت: اسکن دایرکتوری‌ها
        $needle = '/' . str_replace('\\', '/', $c) . '.php';
        foreach ($this->roots as $r) { foreach (glob("$r/A/*.php") ?: [] as $f) { if (str_ends_with($f, $needle)) { return $f; } } }
        return null;
    }
}

$b = new AutoloadBench();
$base = sys_get_temp_dir() . '/al-bench-' . getmypid();
$b->build(80, $base);
$samples = ['App\\a\\A\\C1', 'App\\b\\A\\C2', 'App\\a\\A\\C3', 'App\\b\\A\\C4'];
$R = [];
foreach (['classmap' => 'classmapResolve', 'psr4' => 'psr4Resolve', 'scan' => 'scanResolve'] as $k => $m) {
    for ($w = 0; $w < 1000; $w++) { $b->{$m}($samples[$w % 4]); } // warmup الزامی
    $t = hrtime(true);
    for ($r = 0; $r < 20000; $r++) { $b->{$m}($samples[$r % 4]); }
    $R[$k] = hrtime(true) - $t;
}
printf("classmap relative: 1.00x\npsr4 relative: %.2fx\nscan relative: %.2fx\n", $R['psr4'] / $R['classmap'], $R['scan'] / $R['classmap']);
foreach (glob("$base/*/*.php") ?: [] as $f) { @unlink($f); } // پاکسازی
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی معتبر است.
```

## 7. مثال استفاده (Usage)

```bash
bin/php autoload-bench.php
```

خروجی انتظاری (نسبت‌ها تیپیکال است):

```text
classmap relative: 1.00x
psr4 relative: 3.20x
scan relative: 85.40x
```

| استراتژی | نسبت زمان resolve |
|---|---|
| classmap | 1.00x |
| PSR-4 (is_file) | ~2x تا 5x |
| اسکن دایرکتوری | ~30x تا 150x |

## 8. محدودیت‌ها و هشدارها (Limitations)
- classmap باید پس از هر افزودن/جابه‌جایی کلاس به‌روز شود؛ وگرنه خطای «کلاس پیدا نشد» می‌دهید.
- sandbox با پروسه‌های ephemeral و `php -S` تک‌نخی است؛ cache دیسک بین اجراها از نو گرم می‌شود — پس فقط نسبیت معتبر است.
- `is_file` بهتر از `file_exists` است اما در مسیر داغ هر دو باید حذف شوند.
- اسکن دایرکتوری با glob در فایل‌سیستم‌های کند (network mount) فاجعه‌بار است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] در مسیر داغ هیچ stat دیسکی برای resolve انجام نمی‌شود

## 10. منابع و ارجاعات (References)
- spl_autoload_register: https://www.php.net/manual/en/function.spl-autoload-register.php
- is_file: https://www.php.net/manual/en/function.is-file.php
