# T-20 — Filesystem Test

## 1. هدف (Purpose)
تست کامپوننت‌های فایل‌محور (کش، لاگ، ذخیره‌سازی) در «پوشه موقت ایزوله» با پاک‌سازی تضمینی، و شبیه‌سازی خطای I/O بدون خرابکاری در محیط واقعی. هدف: هر تست از دیسک واقعی پروژه دور بماند و پس از اجرا هیچ اثری نگذارد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- `scaffolds/cache.php` — مورد تحت تست: `Pure\Infra\FileCache` (سند C-20)
- آشنایی با `sys_get_temp_dir()`، `mkdir()` و `chmod()`

## 3. مفهوم (Concept)
قرارداد سه‌مرحله‌ای: (۱) در `setUp()` پوشه‌ای یکتا زیر `sys_get_temp_dir()` با پسوند تصادفی بساز؛ (۲) تست‌ها فقط داخل همان پوشه کار کنند؛ (۳) در `tearDown()` به‌صورت بازگشتی پاک‌سازی کن — حتی اگر تست شکست بخورد، runner ما tearDown را اجرا می‌کند. شبیه‌سازی خطای I/O به‌دو روش: مسیری که با یک «فایل» اشغال شده (خطای قطعی حتی در محیط root) و «پوشه فقط‌خواندنی» مفهومی با `chmod 0550` (در محیط root اثر ندارد و باید skip شود).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | قطعیت | ایزولگی | ریسک |
|---|---|---|---|
| پوشه موقت با tearDown | بالا | کامل | ریسک نشت فایل اگر tearDown ضعیف باشد |
| RAM disk (/dev/shm) | بالا | کامل | عدم قابلیت حمل (مخصوص لینوکس) |
| Mock شدن توابع فایل | متوسط | بدون دیسک | نیاز به لایه انتزاع extra |

مقایسه با جایگزین: RAM disk سریع‌تر است اما portable نیست؛ پوشه موقت استاندارد با `sys_get_temp_dir()` روی همه محیط‌ها (CLI/FPM) کار می‌کند و هزینه دیسک برای تست کش ناچیز است.

## 5. طراحی (Design)
- نام پوشه با `bin2hex(random_bytes(4))` یکتا می‌شود تا اجرای موازی تست‌ها تداخل نکند.
- `rrmdir()` بازگشتی با `@chmod` قبل از حذف، پوشه‌های فقط‌خواندنی باقی‌مانده را هم پاک می‌کند.
- تست خطای I/O با «فایل در جای پوشه» قطعی است؛ تست chmod فقط وقتی اجرا می‌شود که کاربر root نباشد.

## 6. پیاده‌سازی (Implementation)
```php
<?php

declare(strict_types=1);

// tests/testing/T20FileCacheTest.php — تست FileCache با پوشه موقت (سند T-20)
require_once __DIR__ . '/../../scaffolds/cache.php';
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Infra\FileCache;
use Pure\Testing\TestCase;

final class FileCacheTest extends TestCase
{
    private string $tmp;

    public function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/pure-cache-test-' . bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($this->tmp, 0770, true), 'پوشه موقت ساخته نشد');
    }

    public function tearDown(): void
    {
        $this->rrmdir($this->tmp); // پاک‌سازی تضمینی حتی بعد از شکست
    }

    /** حذف بازگشتی؛ پوشه فقط‌خواندنی باقی‌مانده هم chmod و حذف می‌شود */
    private function rrmdir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $item) {
            if (is_dir($item)) { @chmod($item, 0770); $this->rrmdir($item); }
            else { @unlink($item); }
        }
        @chmod($dir, 0770);
        @rmdir($dir);
    }

    public function testSetGetDeleteRoundtrip(): void
    {
        $cache = new FileCache($this->tmp);
        $cache->set('user:1', ['name' => 'سارا']);
        $this->assertSame(['name' => 'سارا'], $cache->get('user:1'));
        $this->assertSame('fallback', $cache->get('missing', 'fallback'));
        $cache->delete('user:1');
        $this->assertNull($cache->get('user:1'));
    }

    public function testIOFailureIsReportedAsFalse(): void
    {
        // خطای قطعی I/O: مسیر dir توسط یک «فایل» اشغال شده است
        $blocked = $this->tmp . '/blocked';
        file_put_contents($blocked, 'not a dir');
        $cache = new FileCache($blocked);
        $this->assertFalse($cache->set('k', 'v'), 'خطای I/O باید false بدهد نه استثنا');
    }

    public function testReadOnlyDirIsConceptual(): void
    {
        // در محیط root، chmod اثر ندارد؛ تست مفهومی فقط برای کاربر عادی
        if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
            $this->assertTrue(true); // skip مفهومی
            return;
        }
        $ro = $this->tmp . '/readonly';
        $this->assertTrue(mkdir($ro, 0550, true));
        $cache = new FileCache($ro);
        $this->assertFalse($cache->set('k', 'v'));
    }
}
```

## 7. مثال استفاده (Usage)
فایل را در `tests/testing/` ذخیره کنید:

```bash
bin/php scripts/test-runner.php tests/testing
```

خروجی انتظاری (روی محیط root):

```
== FileCacheTest
  PASS testSetGetDeleteRoundtrip
  PASS testIOFailureIsReportedAsFalse
  PASS testReadOnlyDirIsConceptual
--------------------------------------------------
Tests: 3 | Passed: 3 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- در محیط root مجوزها نادیده گرفته می‌شوند؛ سناریوی فقط‌خواندنی آنجا اجرا نمی‌شود (skip مفهومی).
- تست موازی روی همان tmp امن است (نام یکتا) اما پاک‌سازی اجراهای کشته‌شده (SIGKILL) باقی می‌ماند؛ گاهی tmp را دستی تمیز کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] پوشه موقت همیشه در tearDown پاک‌سازی می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.sys-get-temp-dir.php
- https://www.php.net/manual/en/function.mkdir.php
- https://www.php.net/manual/en/function.chmod.php
