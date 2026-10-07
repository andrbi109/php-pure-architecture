# T-01 — Mini Test Runner

## 1. هدف (Purpose)
ساخت Test Runner سبکی که فایل‌های `*Test.php` را در `tests/` کشف می‌کند، متدهای `test*` را با Reflection اجرا می‌کند، گزارش `PASS/FAIL/SKIP` چاپ می‌کند و برای CI کد خروج درست (0/1) برمی‌گرداند؛ پایه‌ی اجرای تست‌های اسناد T-05 تا T-12.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x از مسیر `bin/php`
- scaffold `scaffolds/test-runner.php` + نقطه‌ی ورود CLI `scripts/test-runner.php` — کلاس‌های `Pure\Testing\TestRunner`، `Pure\Testing\TestCase` و `Pure\Testing\SkippedTestError`
- پوشه‌ی `tests/` با قرارداد «هر فایل فقط یک کلاس `*Test`»

## 3. مفهوم (Concept)
- **کشف و بارگذاری:** پیمایش بازگشتی و انتخاب فایل‌های پایان‌یافته با `Test.php`؛ سپس `require_once` و استخراج FQCN با Regex روی سورس.
- **اجرا:** فراخوانی هر متد `public` آغاز‌شده با `test`، به ترتیب الفبایی برای تکرارپذیری.
- **سه حالت:** `PASS` بدون استثنا؛ `FAIL` با استثنای assert یا غیرمنتظره؛ `SKIP` با `markTestSkipped()`.
- **Exit Code و فیلتر:** حتی یک FAIL یعنی کد خروج `1`؛ `--filter=رشته` فقط شناسه‌های `Class` یا `Class::method` شامل رشته را اجرا می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | وابستگی | گزارش تجمیعی | Exit Code CI | sandbox |
|---|---|---|---|---|
| Mini Runner (این سند) | صفر | بله — کد در کنترل ما | بله | بله |
| PHPUnit | Composer | بله ولی سیاه‌جعبه | بله | خیر — نصب ممنوع |
| `assert()` پراکنده | صفر | خیر — توقف در اولین خطا | غیرقابل‌اتکا | نیمه |

**مقایسه با جایگزین:** PHPUnit قدرتمند است اما نصب آن قرارداد «بدون وابستگی خارجی» را می‌شکند؛ `assert()` خام گزارش تجمیعی و SKIP ندارد. Mini Runner با چند ده خط کد هر دو نیاز را پوشش می‌دهد.

## 5. طراحی (Design)
- API عمومی: `TestRunner::run(string $dir, string $filter = ''): int`.
- سه وظیفه‌ی مجزا: کشف فایل‌ها، اجرای یک کلاس، گزارش پایانی و کد خروج.
- استثناها در سطح متد گرفته می‌شوند تا ادامه‌ی تست‌ها تضمین شود؛ `SkippedTestError` کلاس مستقل است تا SKIP با FAIL اشتباه نشود (اسناد T-06 و T-10).

## 6. پیاده‌سازی (Implementation)

هسته‌ی Runner (هم‌راستا با `scaffolds/test-runner.php`):

```php
<?php
declare(strict_types=1);

namespace Pure\Testing;

use RecursiveDirectoryIterator, RecursiveIteratorIterator, RuntimeException, Throwable;

final class TestRunner
{
    private int $pass = 0, $fail = 0, $skip = 0;
    public function run(string $dir, string $filter = ''): int
    {
        if (!is_dir($dir)) { throw new RuntimeException("دایرکتوری تست یافت نشد: {$dir}"); }
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)) as $item) {
            if ($item->isFile() && str_ends_with($item->getFilename(), 'Test.php')) { $files[] = $item->getPathname(); }
        }
        sort($files);
        foreach ($files as $file) {
            require_once $file;
            if (preg_match('/namespace\s+([\w\\\\]+);.*?\bclass\s+(\w+)/s', (string) file_get_contents($file), $m) !== 1) { continue; }
            if (str_ends_with($class = $m[1] . '\\' . $m[2], 'Test')) { $this->runClass($class, $filter); }
        }
        printf("\n%d passed, %d failed, %d skipped\n", $this->pass, $this->fail, $this->skip);
        return $this->fail === 0 ? 0 : 1;
    }
    private function runClass(string $class, string $filter): void
    {
        $object = new $class();
        $methods = array_values(array_filter((array) get_class_methods($object), static fn (string $m): bool => str_starts_with($m, 'test')));
        sort($methods);
        foreach ($methods as $method) {
            $id = "{$class}::{$method}";
            if ($filter !== '' && !str_contains($id, $filter) && !str_contains($class, $filter)) { continue; }
            try { $object->$method(); echo "PASS  {$id}\n"; $this->pass++; }
            catch (SkippedTestError $e) { echo "SKIP  {$id}  ({$e->getMessage()})\n"; $this->skip++; }
            catch (Throwable $e) { echo "FAIL  {$id} — " . get_class($e) . ': ' . $e->getMessage() . "\n"; $this->fail++; }
        }
    }
}
```

نقطه‌ی ورود `scripts/test-runner.php` (تجزیه‌ی argv و اجرا):

```php
#!/usr/bin/env php
<?php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/test-runner.php';
$path = null; $filter = '';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--filter=')) { $filter = substr($arg, 9); }
    elseif ($path === null) { $path = $arg; }
}
exit((new Pure\Testing\TestRunner())->run($path ?? 'tests', $filter));
```

## 7. مثال استفاده (Usage)

نمونه‌ی `tests/SampleTest.php`:

```php
<?php
declare(strict_types=1);
use Pure\Testing\TestCase;

final class SampleTest extends TestCase
{
    public function testSum(): void { $this->assertSame(4, 2 + 2); } // assertion ها: سند T-02
    public function testSkipWithoutDriver(): void
    { $this->markTestSkipped('pdo_sqlite در این sandbox موجود نیست'); }
}
```

اجرا:

```bash
bin/php scripts/test-runner.php tests/
bin/php scripts/test-runner.php tests/ --filter=SampleTest
```

خروجی انتظاری:

```
PASS  SampleTest::testSum
SKIP  SampleTest::testSkipWithoutDriver  (pdo_sqlite در این sandbox موجود نیست)
1 passed, 0 failed, 1 skipped
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- کشف کلاس با Regex است؛ قرارداد «هر فایل یک کلاس تست» را نقض نکنید. اجرا ترتیبی و تک‌فرآیندی است؛ موازی‌سازی پشتیبانی نمی‌شود.
- تست‌های SKIP در CI موفق شمرده می‌شوند؛ تعداد SKIP را مانیتور کنید تا پنهان نماند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط SPL و هسته‌ی PHP)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — فقط مسیر tests/ را می‌خواند و eval ندارد
- [ ] Exit Code درست برای CI (0 موفق / 1 شکست)

## 10. منابع و ارجاعات (References)
- RecursiveDirectoryIterator — https://www.php.net/manual/en/class.recursivedirectoryiterator.php
- Reflection — https://www.php.net/manual/en/book.reflection.php
- Using PHP from the command line — https://www.php.net/manual/en/features.commandline.usage.php
