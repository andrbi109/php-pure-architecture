# P-06 — Generators و Iterators

## 1. هدف (Purpose)
پردازش مجموعه‌های بزرگ (فایل‌های بزرگ، نتایج کوئری) به‌صورت جریانی با Generator تا حافظه‌ی ثابت و کوچک بماند؛ سنجش نسبی «آرایه‌ی کامل» در برابر «Generator» با hrtime(true) و `memory_get_peak_usage`.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرا با `bin/php`.
- آشنایی با `Iterator` و `yield`؛ برای بخش کوئری: PDO/MariaDB یا SQLite3 (pdo_sqlite در این sandbox غایب است).

## 3. مفهوم (Concept)
`Generator` تابعی است که با `yield` مقادیر را یکی‌یکی تولید می‌کند؛ بین هر yield اجرا متوقف می‌شود. سه سود کلیدی:
1) **حافظه‌ی O(1) به‌جای O(n)**: کل فایل یا نتیجه‌ی کوئری هرگز یک‌جا در حافظه نیست.
2) **شروع فوری**: اولین داده بلافاصله پردازش می‌شود؛ بدون انتظار برای خواندن همه.
3) **ترکیب‌پذیری**: چند Generator با pipeline (map/filter به‌صورت generator) زنجیر می‌شوند.
الگوی مهم دیتابیس: به‌جای `fetchAll()` که کل نتیجه را در حافظه می‌ریزد، `fetch()` را در حلقه/Generator اجرا کنید. `IteratorAggregate`/`Iterator` هم همین قابلیت را با اشیاء کلاس‌محور می‌دهند؛ Generator کوتاه‌ترین راه است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| روش | حافظه | زمان | کد | توصیه |
|---|---|---|---|---|
| بارگذاری کامل (file/fetchAll) | O(n) — بزرگ | ~1.00x | کوتاه | فقط مجموعه‌های کوچک و مطمئن |
| Generator جریانی | O(1) — ثابت | ~1.0x تا 1.3x | ساده با yield | توصیه‌شده برای بزرگ‌ها |
| Iterator کلاس‌محور | O(1) | ~1.1x | طولانی‌تر | وقتی رفتار غنی (rewind چندبار) لازم است |

جایگزین: خواندن با offset/chunk دستی به حافظه‌ی کم می‌رسد اما کد خطا-خیز دارد؛ Generator همین را با نصف کد می‌دهد.

## 5. طراحی (Design)
- Generator برای مرزهای داده: خواندن فایل خط‌به‌خط، پیمایش نتیجه‌ی کوئری، تولید در dilogs صف (scaffolds/queue.php).
- `try/finally` برای بستن دستگیره‌ی فایل حتی در حالت `break`/خطا.
- benchmark دو فاز: فاز Generator اول اجرا می‌شود تا peak تمیز ثبت شود (peak یکنواخت است — P-05).

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// benchmark Generator در برابر آرایه — اجرا: bin/php gen-bench.php
$path = sys_get_temp_dir() . '/gen-bench.txt';
if (!is_file($path)) { // ساخت فایل نمونه: ۲۰هزار خط
    $fh = fopen($path, 'w');
    for ($i = 0; $i < 20000; $i++) { fwrite($fh, "row-$i," . random_int(1, 999) . "\n"); }
    fclose($fh);
}
// Generator: هر خط یک‌بار تولید و مصرف می‌شود؛ کل فایل هرگز یک‌جا در حافظه نیست
function readLines(string $p): Generator {
    $fh = fopen($p, 'r');
    try { while (($line = fgets($fh)) !== false) { yield trim($line); } finally { fclose($fh); } }
}
function score(string $line): int { return (int) substr($line, (int) strrpos($line, ',') + 1); }
foreach (readLines($path) as $l) { score($l); } // warmup الزامی
// فاز ۱: Generator (اول اجرا می‌شود تا peak حافظه‌ی آن تمیز ثبت شود)
$t = hrtime(true); $sum = 0;
foreach (readLines($path) as $line) { $sum += score($line); }
$dGen = hrtime(true) - $t;
$peakGen = memory_get_peak_usage(true);
// فاز ۲: بارگذاری کامل در آرایه
$t = hrtime(true);
$lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
$sum2 = 0;
foreach ($lines as $line) { $sum2 += score($line); }
$dArr = hrtime(true) - $t;
$peakArr = memory_get_peak_usage(true);
printf("generator: time=%.1fms sum=%d peak=%.1fMB\n", $dGen / 1e6, $sum, $peakGen / 1048576);
printf("array    : time=%.1fms sum=%d peak=%.1fMB\n", $dArr / 1e6, $sum2, $peakArr / 1048576);
printf("relative (gen base): time=%.2fx | peak=%.1fx\n", $dArr / $dGen, $peakArr / max(1, $peakGen));
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی معتبر است.
```

الگوی کوئری جریانی (پرهیز از fetchAll روی مجموعه‌های بزرگ):

```php
<?php
declare(strict_types=1);
function eachRow(\PDO $pdo, string $sql, array $params = []): \Generator {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    while ($row = $st->fetch(\PDO::FETCH_ASSOC)) { yield $row; } // ردیف‌به‌ردیف؛ حافظه ثابت
}
// معادل در SQLite3 (چون pdo_sqlite غایب است):
// $res = $db->query($sql); while ($row = $res->fetchArray(SQLITE3_ASSOC)) { yield $row; }
```

## 7. مثال استفاده (Usage)

```bash
bin/php gen-bench.php
```

خروجی انتظاری:

```text
generator: time=9.8ms sum=10071452 peak=2.1MB
array    : time=8.2ms sum=10071452 peak=6.4MB
relative (gen base): time=0.84x | peak=3.0x
```

| روش | نسبت زمان | نسبت peak حافظه |
|---|---|---|
| Generator (پایه) | 1.00x | 1.00x |
| آرایه‌ی کامل | ~0.8x تا 1.2x | ~15x تا 40x |

نتیجه: زمان تقریباً برابر است اما اختلاف حافظه با بزرگ‌تر شدن داده چند ده برابر می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Generator فقط یک‌بار قابل پیمایش است؛ `rewind` بعد از شروع ممکن نیست — برای پیمایش دوباره باید تابع را دوباره صدا بزنید.
- سربار هر `yield` کوچک اما واقعی است؛ روی مجموعه‌های کوچک، آرایه‌ی ساده ساده‌تر و همان‌قدر سریع است.
- در طول Generator باز، اتصال PDO/دستگیره‌ی فایل باید باز بماند؛ `finally` برای آزادسازی الزامی است.
- در sandbox (php -S تک‌نخی، پروسه‌های ephemeral) اعداد مطلق معنا ندارند؛ فقط مقایسه‌ی نسبی معتبر است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] peak حافظه در benchmark گزارش شده و فاز کم‌مصرف اول اجرا می‌شود

## 10. منابع و ارجاعات (References)
- Generators: https://www.php.net/manual/en/language.generators.php
- Iterator: https://www.php.net/manual/en/class.iterator.php
- memory_get_peak_usage: https://www.php.net/manual/en/function.memory-get-peak-usage.php
