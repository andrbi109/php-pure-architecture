# T-18 — Time Control

## 1. هدف (Purpose)
تست منطق زمان‌محور (TTL کش، انقضای توکن، پنجره‌های کاری) «بدون sleep»: زمان با انتزاع `Clock` تزریق می‌شود و در تست با `FrozenClock` منجمد یا به‌صورت کنترل‌شده جلو می‌رود. نتیجه: تست‌ها سریع، قطعی و بدون خواب مصنوعی اجرا می‌شوند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- آشنایی با `DateTimeImmutable` و تفاوت آن با `DateTime` (تغییرناپذیری)
- درک مشکل: فراخوانی مستقیم `time()`/`new DateTimeImmutable()` در عمق کد، تست را غیرقطعی می‌کند

## 3. مفهوم (Concept)
قانون ساده: «کد، زمان را نمی‌فهمد؛ زمان تزریق می‌شود». یک interface کوچک با متد `now(): DateTimeImmutable` کافی است. در تولید `SystemClock` زمان واقعی می‌دهد؛ در تست `FrozenClock` همان لحظه‌ای را که شما تعیین می‌کنید. برای TTL، تست باید مرزهای دقیق را بررسی کند: ثانیه ۵۹ (زنده) و ثانیه ۶۰ (منقضی) — چیزی که با sleep یا صبر واقعی غیرممکن/کند بود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | قطعیت | سرعت تست | تغییر کد تولیدی |
|---|---|---|---|
| تزریق Clock (Frozen) | کامل | بسیار سریع | یک interface + سازنده |
| `sleep()` در تست | متغیر | بسیار کند (ثانیه‌ها) | صفر |
| کم کردن TTL به میلی‌ثانیه | شکننده | متوسط | منطق تست را آلوده می‌کند |

مقایسه با جایگزین: sleep تست را هم کند و هم پرنوسان می‌کند (زمان‌بندی CPU متغیر است)؛ کاهش TTL برای تست، رفتار تولیدی را عوض می‌کند. تزریق Clock تنها گزینه‌ای است که «کد تولیدی همان کدی می‌ماند که در تست اجرا می‌شود».

## 5. طراحی (Design)
- `interface Clock { now(): DateTimeImmutable }`؛ `SystemClock` برای تولید، `FrozenClock` برای تست.
- `FrozenClock::advanceSeconds()` زمان منجمد را جلو می‌برد — «سفر در زمان» کنترل‌شده.
- `TtlCache` (سبک، فقط برای نمایش) انقضا را فقط با Clock محاسبه می‌کند؛ هیچ `time()` مستقیمی ندارد.

## 6. پیاده‌سازی (Implementation)
```php
<?php

declare(strict_types=1);

// tests/testing/T18TimeControlTest.php — انتزاع Clock (سند T-18)
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;

interface Clock
{
    public function now(): \DateTimeImmutable;
}

/** تولید: زمان واقعی سیستم */
final class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable { return new \DateTimeImmutable('now'); }
}

/** تست: ساعت منجمد + جلو بردن کنترل‌شده */
final class FrozenClock implements Clock
{
    public function __construct(private \DateTimeImmutable $now) {}

    public function now(): \DateTimeImmutable { return $this->now; }
    public function advanceSeconds(int $s): void { $this->now = $this->now->modify("+{$s} seconds"); }
}

/** کش TTL مبتنی بر Clock تزریقی — بدون time() مستقیم */
final class TtlCache
{
    /** @var array<string, array{expires: int, value: mixed}> */
    private array $store = [];

    public function __construct(private readonly Clock $clock) {}

    public function set(string $key, mixed $value, int $ttl): void
    {
        $this->store[$key] = ['expires' => $this->clock->now()->getTimestamp() + $ttl, 'value' => $value];
    }
    public function get(string $key): mixed
    {
        $entry = $this->store[$key] ?? null;
        if ($entry === null) { return null; }
        if ($entry['expires'] <= $this->clock->now()->getTimestamp()) {
            unset($this->store[$key]); // منقضی
            return null;
        }
        return $entry['value'];
    }
}

final class TtlCacheTimeTest extends TestCase
{
    public function testEntryExpiresWithoutSleep(): void
    {
        $clock = new FrozenClock(new \DateTimeImmutable('2025-01-01T10:00:00+00:00'));
        $cache = new TtlCache($clock);
        $cache->set('session', 'token-xyz', 60);
        $this->assertSame('token-xyz', $cache->get('session')); // هنوز زنده

        $clock->advanceSeconds(59);
        $this->assertSame('token-xyz', $cache->get('session')); // مرز پیش از انقضا

        $clock->advanceSeconds(1); // مجموع ۶۰ ثانیه
        $this->assertNull($cache->get('session'), 'TTL دقیقاً منقضی شده است');
    }

    public function testSystemClockSatisfiesContract(): void
    {
        $clock = new SystemClock();
        $this->assertInstanceOf(Clock::class, $clock);
        $this->assertMatchesRegex('/^\d{4}-\d{2}-\d{2}$/', $clock->now()->format('Y-m-d'));
    }
}
```

## 7. مثال استفاده (Usage)
فایل را در `tests/testing/` ذخیره کنید:

```bash
bin/php scripts/test-runner.php tests/testing
```

خروجی انتظاری:

```
== TtlCacheTimeTest
  PASS testEntryExpiresWithoutSleep
  PASS testSystemClockSatisfiesContract
--------------------------------------------------
Tests: 2 | Passed: 2 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `scaffolds/cache.php` (FileCache) درون‌ساخت از `time()` استفاده می‌کند و Clock تزریق نمی‌گیرد؛ برای تست TTL آن، منطق را در کلاس مشابه تزریق‌پذیر بازطراحی کنید یا سطح انتزاع اضافه کنید.
- `DateTimeImmutable::modify()` روی مرزهای ماه/سال رفتار ویژه دارد؛ در تست‌های مرزی از مقدار زمان امن (مثل روز اول ماه) استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ sleep() در تست استفاده نشده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/class.datetimeimmutable.php
- https://www.php.net/manual/en/language.oop5.interfaces.php
