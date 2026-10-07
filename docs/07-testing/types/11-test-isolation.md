# T-11 — Test Isolation

## 1. هدف (Purpose)
تضمین این‌که هر تست مستقل باشد و نتیجه به ترتیب اجرا وابسته نباشد؛ به‌همراه الگوی استاندارد مدیریت فایل‌ها و پوشه‌های موقت با `sys_get_temp_dir` + `uniqid` و پاک‌سازی تضمینی.

## 2. پیش‌نیازها (Prerequisites)
- سند T-01..T-04 (Runner با نمونه‌سازی تازه به‌ازای هر تست)
- scaffold `scaffolds/test-runner.php`
- دست نوشتن روی `sys_get_temp_dir()`

## 3. مفهوم (Concept)
- تست ایزوله = با هر ورودی، نتیجه‌ی ثابت: هیچ state مشترکی (static، فایل، DB، زمان) بین تست‌ها نشت نکند.
- Runner در T-03 برای هر متد نمونه‌ی تازه می‌سازد؛ پس property های نمونه خودکار ریست می‌شوند — ممنوعیت اصلی: **static قابل‌نوشتن**.
- ترتیب اجرا در Runner الفبایی و عمدی است؛ تستی که «اول اجرا شدن» را فرض کند، مینی‌بمب ساعتی است.
- فایل موقت باید **نام یکتا** داشته باشد: `sys_get_temp_dir() . '/pure-test-' . uniqid('', true)` — دو تست هم‌زمان/متوالی برخورد نمی‌کنند.
- پاک‌سازی در `tearDown` (سند T-03: اجرا با `finally` حتی بعد از FAIL).

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی ایزولاسیون | دامنه | هزینه | ریسک باقی‌ماندن |
|---|---|---|---|
| نام یکتا + teardown حذف | فایل/پوشه | بسیار کم | تقریباً صفر |
| پوشه‌ی ثابت مشترک | فایل | کم | برخورد و نشت state |
| DB :memory: per test | داده | کم | صفر (T-06/T-10) |
| Rollback تراکنش | داده | کم | تستِ خودِ تراکنش ناممکن |

**مقایسه با جایگزین:** پوشه‌ی ثابت مثل `/tmp/pure-test` ساده به‌نظر می‌رسد اما در اجرای موازی و پس از FAIL های نیمه‌کاره آلوده می‌شود؛ پسوند `uniqid` + حذف بازگشتی، هر دو مشکل برخورد و باقی‌ماندن را می‌بندد.

## 5. طراحی (Design)
- متد `makeTempDir()`: ساخت پوشه‌ی یکتا و نگه‌داری مسیر در property نمونه.
- متد `removeDirectory()`: حذف بازگشتی با `RecursiveIteratorIterator::CHILD_FIRST`.
- `tearDown()` اگر property خالی نبود، پاک‌سازی می‌کند و property را null می‌کند.
- کمک‌هزینه‌ی SKIP اگر ساخت پوشه ممکن نشد — نه FAIL ساختگی.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Pure\Testing\TestCase;

final class IsolationDemoTest extends TestCase
{
    private ?string $tempDir = null;

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/pure-test-' . uniqid('', true);
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            $this->markTestSkipped('ساخت پوشه‌ی موقت ممکن نشد: ' . $dir);
        }
        return $this->tempDir = $dir;
    }

    private function removeDirectory(string $dir): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== null && is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
        $this->tempDir = null;
    }

    public function testWritesOwnFileOnly(): void
    {
        $dir = $this->makeTempDir();
        file_put_contents($dir . '/a.txt', 'A');
        $this->assertTrue(is_file($dir . '/a.txt'));
        $this->assertCount(1, glob($dir . '/*'));
    }

    public function testStartsEmptyBecauseOfUniqueName(): void
    {
        $dir = $this->makeTempDir();
        $this->assertFalse(is_file($dir . '/a.txt')); // نام یکتا → بدون برخورد با تست قبل
        $this->assertCount(0, glob($dir . '/*'));
    }

    public function testCleanupRemovesEverything(): void
    {
        $dir = $this->makeTempDir();
        file_put_contents($dir . '/nested.txt', 'x');
        $this->removeDirectory($dir);
        $this->tempDir = null; // جلوگیری از پاک‌سازی دوباره در tearDown
        $this->assertFalse(is_dir($dir));
    }
}
```

## 7. مثال استفاده (Usage)

اجرا:

```bash
bin/php scripts/test-runner.php tests/ --filter=IsolationDemoTest
bin/php scripts/test-runner.php tests/ --filter=IsolationDemoTest::testStartsEmptyBecauseOfUniqueName
```

خروجی انتظاری:

```
PASS  IsolationDemoTest::testStartsEmptyBecauseOfUniqueName
PASS  IsolationDemoTest::testWritesOwnFileOnly
PASS  IsolationDemoTest::testCleanupRemovesEverything
3 passed, 0 failed, 0 skipped
```

اجرای خط دوم (فقط یک متد) باید همان PASS باشد — مدرک بی‌نیازی از ترتیب.

## 8. محدودیت‌ها و هشدارها (Limitations)
- اگر تست با FATAL کرش کند `tearDown` اجرا نمی‌شود؛ به باقی‌ماندن در `/tmp` حساس نباشید (نام یکتا این را حل می‌کند). `uniqid` بر پایه‌ی زمان است؛ در اجرای هم‌زمان روی چند process، پسوند `random_bytes` را اضافه کنید.
- clock/time و sleep در تست ایزوله نیستند؛ برای «زمان» سند time-control را ببینید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن — پوشه با مجوز 0700 فقط در sys_get_temp_dir ساخته می‌شود
- [ ] پاک‌سازی بازگشتی تضمینی در tearDown حتی پس از FAIL

## 10. منابع و ارجاعات (References)
- sys_get_temp_dir — https://www.php.net/manual/en/function.sys-get-temp-dir.php
- uniqid — https://www.php.net/manual/en/function.uniqid.php
- RecursiveIteratorIterator — https://www.php.net/manual/en/class.recursiveiteratoriterator.php
