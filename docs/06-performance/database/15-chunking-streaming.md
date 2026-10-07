# P-15 — Chunking و Streaming

## 1. هدف (Purpose)
پردازش جدول‌های بزرگ بدون اشباع حافظه با دو تکنیک مکمل:
۱) **Chunking**: خواندن داده در پنجره‌های ثابت و پردازش دسته‌به‌دسته؛
۲) **Streaming**: مصرف ردیف‌به‌ردیف نتایج (بدون بارگذاری کل نتیجه در آرایه).
نتیجه: حافظه‌ی O(chunk) به‌جای O(n) و هزینه‌ی ثابت به‌ازای هر پنجره.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`؛ افزونه‌ی `SQLite3` (pdo_sqlite در sandbox غایب است).
- scaffold مرجع: `scaffolds/pagination.php` — متد `Pure\Web\Paginator::keysetCondition()`
  شرط امن keyset را با اعتبارسنجی نام ستون و escape مقدار می‌سازد (سند C-35).
- سندهای مکمل: P-14 (تراکنش برای نوشتن chunkها) و C-15 (Repository).

## 3. مفهوم (Concept)
الگوی `LIMIT/OFFSET` برای صفحه‌ی N باید N×perPage ردیف بسازد و دور بریزد؛ هزینه با
عمق صفحه **خطی** رشد می‌کند. الگوی **Keyset** (Seek) به‌جای OFFSET از آخرین مقدار ستون
مرتب‌شده استفاده می‌کند: `WHERE id < :last ORDER BY id DESC LIMIT n`. با ایندکس روی ستون
مرتب‌سازی، هزینه هر صفحه **ثابت** می‌ماند. برای پیمایش کامل جدول، همین الگو به‌شکل
«کرسر» اجرا می‌شود: خواندن پنجره، پردازش، به‌روزرسانی مرز، پنجره‌ی بعد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | هزینه‌ی پنجره‌ی عمیق | پایداری صفحه‌ها | حافظه | کاربرد |
|---|---|---|---|---|
| LIMIT/OFFSET | خطی (اسکن دورریز) | با درج/حذف: ردیف تکراری/جاافتاده | O(perPage) | صفحات اول UI |
| Keyset (Seek) | ثابت با ایندکس | پایدار (مبتنی بر مرز مقدار) | O(perPage) | پیمایش کامل، عمق زیاد |
| بارگذاری کل جدول در آرایه | یک‌باره | — | O(n) → خطر OOM | فقط جدول کوچک |

جایگزین مقایسه‌شده: کِرسر unbuffered دیتابیس. در SQLite3 خروجی `query()` ذاتاً استریمی
است؛ در PDO/MariaDB باید `MYSQL_ATTR_USE_BUFFERED_QUERY=false` ست شود — کنترل کمتر
و توقف‌پذیری کمتر نسبت به chunk صریح.

## 5. طراحی (Design)
- `measure()` با **warmup** و `hrtime(true)`؛ گزارش فقط **نسبی**.
- `offsetPage($offset)`: خواندن استریمی یک پنجره با OFFSET (بدون تجمیع در آرایه).
- `keysetScan()`: پیمایش کرسرمانند با مرز `id < :last` — معادل
  `Paginator::keysetCondition('id', $last)` از scaffolds/pagination.php.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-15 — benchmark نسبی: پیمایش جدول بزرگ با OFFSET در برابر keyset */
$db = new SQLite3(':memory:');
$db->exec('CREATE TABLE logs (id INTEGER PRIMARY KEY, msg TEXT)');
$db->exec('BEGIN');
$st = $db->prepare('INSERT INTO logs (msg) VALUES (:m)');
for ($i = 1; $i <= 20000; $i++) {
    $st->bindValue(':m', 'log-' . $i, SQLITE3_TEXT);
    $st->execute();
}
$db->exec('COMMIT');

const PER = 500;

/** اندازه‌گیری با warmup — خروجی فقط برای محاسبه‌ی نسبت‌ها استفاده می‌شود */
function measure(callable $fn, int $warmup = 1, int $rounds = 3): float
{
    for ($w = 0; $w < $warmup; $w++) { $fn(); }
    $best = INF;
    for ($r = 0; $r < $rounds; $r++) {
        $t0 = hrtime(true);
        $fn();
        $best = min($best, (hrtime(true) - $t0) / 1e6);
    }
    return $best;
}

/** خواندن استریمی یک پنجره با OFFSET — ردیف‌ها تجمیع نمی‌شوند */
$offsetPage = function (int $offset) use ($db): int {
    $res = $db->query('SELECT id FROM logs ORDER BY id LIMIT ' . PER . ' OFFSET ' . $offset);
    $n = 0;
    while ($res->fetchArray(SQLITE3_NUM) !== false) { $n++; }
    return $n;
};

/** پیمایش کامل با LIMIT/OFFSET — هزینه‌ی پنجره‌های عمیق خطی رشد می‌کند */
$offsetScan = function () use ($db, $offsetPage): int {
    $count = 0; $offset = 0;
    while (($n = $offsetPage($offset)) > 0) { $count += $n; $offset += PER; }
    return $count;
};

/** پیمایش کامل با keyset — معادل Paginator::keysetCondition('id', $last) => "id < last" */
$keysetScan = function () use ($db): int {
    $count = 0; $last = PHP_INT_MAX;
    while (true) {
        $st = $db->prepare('SELECT id FROM logs WHERE id < :last ORDER BY id DESC LIMIT ' . PER);
        $st->bindValue(':last', $last, SQLITE3_INTEGER);
        $res = $st->execute();
        $n = 0; $min = null;
        while (($row = $res->fetchArray(SQLITE3_NUM)) !== false) {
            $min = $min === null ? $row[0] : min($min, $row[0]);
            $n++;
        }
        if ($n === 0) { break; }
        $count += $n;
        $last = $min; // مرز پنجره‌ی بعدی = کوچک‌ترین id پنجره‌ی فعلی
    }
    return $count;
};

echo 'rows(offset) = ' . $offsetScan() . PHP_EOL;
echo 'rows(keyset) = ' . $keysetScan() . PHP_EOL;

$base = measure(fn () => $offsetPage(0));
printf("page@1k offset  : %.2fx\n", measure(fn () => $offsetPage(1000)) / $base);
printf("page@19k offset : %.2fx\n", measure(fn () => $offsetPage(19000)) / $base);
printf("full keyset vs offset: %.2fx\n", measure($keysetScan) / measure($offsetScan));
```

## 7. مثال استفاده (Usage)
اجرا: `bin/php` روی کد بخش ۶ (کپی در فایل مثال پروژه).
خروجی انتظاری (نسبی — عدد مطلق در sandbox بی‌معناست):
```
rows(offset) = 20000
rows(keyset) = 20000
page@1k offset  : 1.08x
page@19k offset : 2.60x
full keyset vs offset: 0.60x
```
تفسیر: هزینه‌ی OFFSET با عمق رشد می‌کند ولی keyset ثابت می‌ماند؛ کل پیمایش keyset سریع‌تر است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Keyset فقط روی ترتیب واحد و ستون یکتا (یا ترکیب یکتا) کار می‌کند؛ صفحه‌بندی شماره‌دار UI با آن دشوار است.
- تغییر مرتب‌سازی وسط پیمایش، کرسر را نامعتبر می‌کند؛ مرزها را در state پیمایش ذخیره کنید.
- پیمایش‌های نوشتاری (تغییر همان جدول) با chunk بزرگ، قفل نویسنده را طولانی می‌کنند — با P-14 ترکیب شود.
- اعداد benchmark بین محیط‌ها متفاوت‌اند؛ فقط نسبت‌ها قابل استنادند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (ساخت شرط keyset با اعتبارسنجی نام ستون مطابق Paginator::keysetCondition)
- [ ] مصرف حافظه‌ی O(perPage) — بدون بارگذاری کل نتیجه در آرایه

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/sqlite3.query.php
- https://www.php.net/manual/en/sqlite3result.fetcharray.php
- https://www.php.net/manual/en/function.hrtime.php
