# T-03 — Test Lifecycle

## 1. هدف (Purpose)
تعریف چرخه‌ی حیات تست در Mini Runner: `setUp/tearDown` برای هر متد و `setUpBeforeClass/tearDownAfterClass` به‌صورت static برای کل کلاس، تا Fixture ها به‌صورت خودکار آماده و پاک‌سازی شوند.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01 (Runner) و T-02 (assertion ها)
- scaffold `scaffolds/test-runner.php`
- آشنایی با متدهای static و `finally` در PHP 8.x

## 3. مفهوم (Concept)
- Runner برای **هر متد تست یک نمونه‌ی تازه** می‌سازد؛ پس property های نمونه به‌طور طبیعی بین تست‌ها نشت نمی‌کنند.
- `setUp()` پیش از هر تست اجرا می‌شود — جای ساخت Fixture (آرایه‌ها، فایل موقت، اتصال).
- `tearDown()` پس از هر تست — حتی پس از FAIL — با `finally` اجرا می‌شود؛ پاک‌سازی تضمینی.
- `setUpBeforeClass()` یک‌بار پیش از اولین تست کلاس (اتصال سنگین، کش آماده‌سازی) و `tearDownAfterClass()` یک‌بار پس از آخرین تست.
- این دو متد باید **public static** باشند تا `is_callable` از بیرون آن‌ها را ببیند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| دامنه‌ی Fixture | سهمیه | ایزولاسیون | هزینه |
|---|---|---|---|
| property نمونه در `setUp` | هر تست | عالی — هر بار تازه | کم |
| static در `setUpBeforeClass` | هر کلاس | خطر نشت بین متدها | کمتر — برای منابع سنگین |
| سراسری (فایل مشترک) | کل اجرا | ضعیف — وابسته به ترتیب | کمترین |

**مقایسه با جایگزین:** PHPUnit همین semantics را دارد؛ تفاوت این‌جاست که ما چرخه را با `finally` و نمونه‌سازی به‌ازای هر تست، صریحاً در Runner پیاده می‌کنیم تا هیچ پاک‌سازی‌ای وابسته به رفتار توسعه‌دهنده نباشد.

## 5. طراحی (Design)
- ترتیب برای هر کلاس: `setUpBeforeClass` → (هر تست: `setUp` → `test*` → `tearDown`) → `tearDownAfterClass`.
- فراخوانی با `method_exists` و `is_callable` — کلاس‌هایی که hook ندارند بدون خطا اجرا می‌شوند.
- قرار دادن `tearDown` در `finally` شرط اصلی «Cleanup خودکار» است.
- Fixture سبک در property نمونه؛ فقط منابع پرهزینه در static.

## 6. پیاده‌سازی (Implementation)

قطعه‌ی چرخه در `TestRunner::runClass` (جایگزین حلقه‌ی ساده‌ی T-01):

```php
$object = new $class();
if (is_callable([$class, 'setUpBeforeClass'])) { $class::setUpBeforeClass(); }
foreach ($methods as $method) {
    if (method_exists($object, 'setUp')) { $object->setUp(); }
    try {
        $object->$method();
        echo "PASS  {$class}::{$method}\n";
        $this->pass++;
    } catch (SkippedTestError $e) {
        echo "SKIP  {$class}::{$method}\n";
        $this->skip++;
    } catch (Throwable $e) {
        echo "FAIL  {$class}::{$method}\n";
        $this->fail++;
    } finally {
        if (method_exists($object, 'tearDown')) { $object->tearDown(); }
    }
}
if (is_callable([$class, 'tearDownAfterClass'])) { $class::tearDownAfterClass(); }
```

نمونه‌ی کامل با هر چهار hook:

```php
<?php
declare(strict_types=1);

use Pure\Testing\TestCase;

final class LifecycleDemoTest extends TestCase
{
    private static int $classFixture = 0;
    private array $fixture = [];

    public static function setUpBeforeClass(): void { self::$classFixture = 0; }
    public static function tearDownAfterClass(): void { self::$classFixture = 0; }

    protected function setUp(): void { $this->fixture = ['user' => 'ali', 'roles' => ['admin']]; }
    protected function tearDown(): void { $this->fixture = []; }

    public function testFixtureIsAvailable(): void
    {
        $this->assertSame('ali', $this->fixture['user']);
        self::$classFixture++;
    }

    public function testFixtureIsFreshForEachTest(): void
    {
        $this->assertSame(['admin'], $this->fixture['roles']);
        $this->assertTrue(self::$classFixture >= 1);
    }
}
```

## 7. مثال استفاده (Usage)

اجرا:

```bash
bin/php scripts/test-runner.php tests/ --filter=LifecycleDemoTest
```

خروجی انتظاری:

```
PASS  LifecycleDemoTest::testFixtureIsAvailable
PASS  LifecycleDemoTest::testFixtureIsFreshForEachTest

2 passed, 0 failed, 0 skipped
```

بررسی ترتیب: یک `echo` موقت در هر hook اضافه کنید تا ترتیب `BeforeClass → setUp → test → tearDown` را ببینید.

## 8. محدودیت‌ها و هشدارها (Limitations)
- state در static بین کلاس‌ها هم نشت می‌کند؛ static را فقط برای منابع سنگین و read-only استفاده کنید.
- اگر `setUp` استثنا پرتاب کند، آن تست FAIL ثبت می‌شود اما `tearDown` همچنان اجرا می‌شود.
- `tearDownAfterClass` پس از یک `setUpBeforeClass` ناموفق اجرا نمی‌شود؛ منابع آن را داخل خود hook محافظت کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — پاک‌سازی در tearDown از باقی‌ماندن فایل/اتصال جلوگیری می‌کند
- [ ] tearDown در finally اجرا می‌شود حتی در مسیر FAIL/SKIP

## 10. منابع و ارجاعات (References)
- method_exists — https://www.php.net/manual/en/function.method-exists.php
- Static Keyword — https://www.php.net/manual/en/language.oop5.static.php
- finally در Exception ها — https://www.php.net/manual/en/language.exceptions.php
