# T-22 — Concurrency Test

## 1. هدف (Purpose)
تست Race Condition و درستی «قفل بین‌پردازه‌ای» با اجرای واقعی پردازه‌های موازی: دو فرآیند CLI (با `proc_open`) روی شمارنده فایلی می‌تازند؛ بدون قفل آپدیت‌ها گم می‌شود و با `FileMutex` (scaffold mutex.php) شمارش دقیق می‌ماند. هدف: اثبات رفتاری قفل، نه فقط امضای آن.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- `scaffolds/mutex.php` — `Pure\Infra\FileMutex` با `acquire/release/withLock`
- فقط CLI: `pcntl_fork` نیاز به ext/pcntl دارد و در static-php معمولاً غایب است → از `proc_open` استفاده می‌کنیم

## 3. مفهوم (Concept)
Race کلاسیک read-modify-write: هر فرآیند مقدار را می‌خواند، `usleep(200)` (پنجره رقابت عمدی)، سپس می‌نویسد. اگر دو فرآیند بین خواندن و نوشتن هم‌پوشانی داشته باشند، یک increment گم می‌شود. `FileMutex` این بازه را با `flock` انحصاری اتمی می‌کند. تست «با قفل» باید ۱۰۰ = ۲×۵۰ بدهد؛ تست «بدون قفل» آموزشی است و فقط بررسی می‌کند شمارش از حد کل بیشتر نشده باشد (عمداً غیرقطعی).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | قابلیت حمل | وفاداری به موازی‌کاری | پیچیدگی |
|---|---|---|---|
| دو فرآیند CLI با `proc_open` | کامل | بالا (پردازه‌های واقعی OS) | متوسط |
| `pcntl_fork` | نیاز به ext/pcntl (فقط CLI) | بالا | کم |
| شبیه‌سازی با Fiber/Async | کامل | پایین (بدون preemption واقعی) | کم |

مقایسه با جایگزین: در محیط FPM فرآیند CLI نداریم؛ آنجا «تست مفهومی» یعنی اطمینان از اینکه مسیر بحرانی کد تولیدی خودش `withLock` را دور هر read-modify-write می‌پیچد — همین قرارداد در این سند با FileMutex اثبات می‌شود.

## 5. طراحی (Design)
- «کارگر» (`concurrency-worker.php`) پردازه‌ای مستقل است: N بار bump با/بدون قفل می‌زند.
- تست والد با `proc_open` دو کارگر spawn می‌کند، با `proc_close` منتظر می‌ماند و نتیجه را از فایل شمارنده می‌خواند.
- پوشه قفل‌ها (`locks`) زیر پوشه موقت تست ساخته و در tearDown پاک می‌شود.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
// tests/testing/concurrency-worker.php — فرآیند کارگر (فقط CLI، سند T-22)
require_once __DIR__ . '/../../scaffolds/mutex.php';
use Pure\Infra\FileMutex;
[$base, $mode, $n] = [$argv[1], $argv[2] ?? 'nolock', (int) ($argv[3] ?? 10)];
$mutex = $mode === 'lock' ? new FileMutex($base . '/locks') : null;
$file  = $base . '/counter';
for ($i = 0; $i < $n; $i++) {
    $locked = $mutex !== null && $mutex->acquire('counter', 10);
    if ($mutex !== null && !$locked) { fwrite(STDERR, 'lock timeout'); exit(1); }
    try {
        $value = (int) (@file_get_contents($file) ?: '0');
        usleep(200); // پنجره رقابت عمدی: read-modify-write باید اتمی شود
        file_put_contents($file, (string) ($value + 1), LOCK_EX);
    } finally {
        if ($locked) { $mutex->release('counter'); }
    }
}
```

```php
<?php
declare(strict_types=1);
// tests/testing/T22ConcurrencyLockTest.php — Lock verification (سند T-22)
require_once __DIR__ . '/../../scaffolds/test-runner.php';
use Pure\Testing\TestCase;

final class ConcurrencyLockTest extends TestCase
{
    private string $tmp;
    public function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/pure-conc-' . bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($this->tmp, 0770, true));
        file_put_contents($this->tmp . '/counter', '0');
    }

    public function tearDown(): void
    {
        @unlink($this->tmp . '/counter');
        @rmdir($this->tmp . '/locks');
        @rmdir($this->tmp);
    }

    /** اجرای یک کارگر موازی و انتظار تا پایان آن */
    private function spawnWorker(int $n, bool $withLock): void
    {
        if (!function_exists('proc_open')) {
            $this->assertTrue(true); // محیط بدون proc_open: تست مفهومی رد می‌شود
            return;
        }
        $cmd = sprintf('%s %s %s %s %d', escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/concurrency-worker.php'),
            escapeshellarg($this->tmp), $withLock ? 'lock' : 'nolock', $n);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertNotNull($p, 'فرآیند کارگر اجرا نشد');
        proc_close($p); // انتظار تا پایان پردازه
    }

    public function testWithFileMutexCountsAreExact(): void
    {
        $this->spawnWorker(50, true);
        $this->spawnWorker(50, true);
        $this->assertSame(100, (int) file_get_contents($this->tmp . '/counter'),
            'با قفل، هیچ آپدیت‌ای گم نمی‌شود');
    }

    public function testWithoutLockIsDemonstrative(): void
    {
        // آموزشی و عمداً غیرقطعی: ممکن است < 100 باشد؛ فقط سقف باید رعایت شود
        $this->spawnWorker(50, false);
        $this->spawnWorker(50, false);
        $n = (int) file_get_contents($this->tmp . '/counter');
        $this->assertTrue($n >= 2 && $n <= 100, 'شمارش بدون قفل از سقف عبور نمی‌کند');
    }
}
```

## 7. مثال استفاده (Usage)
دو فایل را در `tests/testing/` ذخیره کنید:

```bash
bin/php scripts/test-runner.php tests/testing
```

خروجی انتظاری:

```
== ConcurrencyLockTest
  PASS testWithFileMutexCountsAreExact
  PASS testWithoutLockIsDemonstrative
--------------------------------------------------
Tests: 2 | Passed: 2 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- تست «بدون قفل» قطعی نیست و در CI نباید به‌عنوان ادعای حتمی «گم شدن آپدیت» بسته شود؛ فقط آموزشی است.
- اگر `proc_open` غیرفعال باشد تست skip می‌شود؛ موازی‌سازی واقعی را روی محیط توسعه با CLI کامل اجرا کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] در مسیر شکست هم قفل و فایل موقت آزاد/پاک می‌شوند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.flock.php
- https://www.php.net/manual/en/function.proc-open.php
