# P-13 — Connection Management

## 1. هدف (Purpose)
مدیریت اتصال دیتابیس: اتصال Lazy با `LazyPDO` (مکمل `scaffolds/pdo-factory.php`)، محدود کردن تعداد اتصال به یک اتصال به‌ازای هر پروسه، و تنظیم درست Timeoutها.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x، درایور `pdo_mysql` (MariaDB در sandbox) و اجرا با `bin/php`.
- مطالعه‌ی `scaffolds/pdo-factory.php` (کلاس `Pure\Db\PDOFactory`) و سند P-11.
- برای اجرای کامل بخش benchmark، متغیر `BENCH_DSN` باید تنظیم شود؛ بدون آن اسکریپت به‌صورت ایمن skip می‌کند.

## 3. مفهوم (Concept)
ساخت شیء PDO یعنی باز کردن اتصال شبکه (TCP + هندشیک احراز هویت) — هزینه‌ای چند‌ده میلی‌ثانیه‌ای. دو مشکل رایج:
1) **اتصال eager**: چون `PDOFactory` را در سازنده‌ی Controller/Service می‌سازیم، حتی مسیرهایی که به دیتابیس نمی‌روند هم هزینه‌ی اتصال می‌پردازند. راه‌حل: wrapper تنبل که اتصال را فقط در اولین فراخوانی واقعی باز می‌کند.
2) **چند اتصال تصادفی**: هر `new PDO` یک اتصال جدید است؛ اگر چند سرویس مستقیم PDO بسازند، تعداد اتصال‌ها منفجر می‌شود. راه‌حل: یک LazyPDO به‌ازای هر پروسه (از Container بگیرید — `scaffolds/container.php`)، نه ساخت پراکنده.
**Timeoutها**: `PDO::ATTR_TIMEOUT` فقط زمان اتصال است؛ سمت MariaDB باید `connect_timeout`، `wait_timeout` و در سطح کوئری `max_execution_time` تنظیم شود. **Persistent** (`ATTR_PERSISTENT`) اتصال را بین درخواست‌های FPM نگه می‌دارد اما در sandbox (بدون حافظه‌ی مشترک بین Requestها و پروسه‌های ephemeral) بی‌اثر است و ریسک نشت وضعیت (تراکنش باز، قفل) دارد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| راهبرد | زمان اولین کوئری | اتصال‌های باز | ریسک / هزینه | توصیه |
|---|---|---|---|---|
| Eager در سازنده | اتصال همیشه پرداخت می‌شود | ۱ حتی بدون استفاده | اتصال بیهوده در مسیرهای غیر DB | پرهیز |
| Lazy (این سند) | اتصال فقط در اولین کوئری | ۱ فقط در صورت نیاز | proxy کامل API نیست | توصیه‌شده |
| Singleton دستی | مثل Lazy | ۱ اگر رعایت شود | خطای انسانی در ساخت مجدد | از Container استفاده کنید |
| Persistent (FPM) | صفر در درخواست‌های بعدی | یکی به‌ازای هر (host,user,db) | نشت وضعیت تراکنش/قفل | فقط FPM پایدار |
| Pool بیرونی (سطح زیرساخت) | کم | کنترل‌شده | بهره‌برداری عملیاتی جدا | مقیاس بالا |

جایگزین Lazy یعنی «همیشه اتصال» یا «اتصال در هر کوئری» — هر دو بدترند: اولی هزینه‌ی بیهوده، دومی فاجعه‌ی round-trip است.

## 5. طراحی (Design)
- `LazyPDO` با `Closure` سازنده؛ اولین `conn()` اتصال را باز می‌کند و نگه می‌دارد (`??=` یعنی حداکثر یک اتصال).
- API پرکاربرد (prepare/query/exec/transaction) صریح تایپ‌شده؛ بقیه با `__call` شفاف عبور می‌کند.
- شمارنده‌ی `openCount()` برای اثبات «حداکثر یک اتصال» در benchmark.
- Timeout سه‌لایه: `ATTR_TIMEOUT` (اتصال)، پارامتر `connect_timeout` در DSN، و `max_execution_time` سِشن برای کوئری‌ها.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Db;

// LazyPDO: اتصال تنبل — مکمل scaffolds/pdo-factory.php؛ اتصال فقط در اولین استفاده باز می‌شود
final class LazyPDO
{
    private ?\PDO $pdo = null;
    private int $opens = 0;

    /** @param \Closure():\PDO $factory سازنده‌ی اتصال؛ فقط یک‌بار فراخوانی می‌شود */
    public function __construct(private readonly \Closure $factory) {}

    public function conn(): \PDO { // اتصال را حداکثر یک‌بار باز می‌کند
        if ($this->pdo === null) { $this->pdo = ($this->factory)(); $this->opens++; }
        return $this->pdo;
    }
    public function isConnected(): bool { return $this->pdo !== null; }
    public function openCount(): int { return $this->opens; } // انتظار: حداکثر ۱ در هر پروسه
    public function prepare(string $sql): \PDOStatement { return $this->conn()->prepare($sql); }
    public function query(string $sql): \PDOStatement { return $this->conn()->query($sql); }
    public function exec(string $sql): int|false { return $this->conn()->exec($sql); }
    public function beginTransaction(): bool { return $this->conn()->beginTransaction(); }
    public function commit(): bool { return $this->conn()->commit(); }
    public function rollBack(): bool { return $this->conn()->rollBack(); }
    public function lastInsertId(): string|false { return $this->conn()->lastInsertId(); }
    public function __call(string $method, array $args): mixed { return $this->conn()->{$method}(...$args); } // API باقی‌مانده شفاف
}

// ---------- benchmark نسبی: ساخت بی‌اتصال در برابر اولین استفاده ----------
for ($w = 0; $w < 1000; $w++) { (new LazyPDO(static fn() => throw new \RuntimeException('warmup')))->isConnected(); } // warmup ساخت اشیاء
$make = static function (): LazyPDO {
    return new LazyPDO(static function (): \PDO {
        $dsn = getenv('BENCH_DSN') ?: '';
        if ($dsn === '') { throw new \RuntimeException('BENCH_DSN تنظیم نشده است'); }
        return new \PDO($dsn, getenv('BENCH_USER') ?: 'root', getenv('BENCH_PASS') ?: '', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_TIMEOUT => 3, // timeout اتصال (ثانیه)؛ سمت سرور هم wait_timeout را تنظیم کنید
        ]);
    });
};
$s = hrtime(true); $lazy = $make(); $dC = hrtime(true) - $s;
printf("constructor: %.3fms | isConnected=%s (بدون اتصال شبکه)\n", $dC / 1e6, var_export($lazy->isConnected(), true));
$s = hrtime(true);
try {
    $rows = $lazy->query('SELECT 1')->fetchAll(\PDO::FETCH_ASSOC); // اینجا اتصال واقعی باز می‌شود
    printf("first use  : %.1fms | opens=%d | rows=%d\n", (hrtime(true) - $s) / 1e6, $lazy->openCount(), count($rows));
} catch (\RuntimeException $e) { echo "skipped: {$e->getMessage()} — برای اجرای کامل BENCH_DSN را تنظیم کنید\n"; }
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی constructor در برابر first-use معتبر است.
```

## 7. مثال استفاده (Usage)

```bash
bin/php lazy-pdo.php
# با MariaDB فعال:
# export BENCH_DSN='mysql:host=127.0.0.1;dbname=test;charset=utf8mb4'
```

خروجی انتظاری:

```text
constructor: 0.006ms | isConnected=false (بدون اتصال شبکه)
first use  : 8.4ms | opens=1 | rows=1
```

| مرحله | نسبت زمان | اتصال باز |
|---|---|---|
| ساخت LazyPDO | ~1.00x (تقریباً صفر) | ۰ |
| اولین کوئری (first use) | ~۱۰۰۰x ساخت | ۱ |
| کوئری‌های بعدی در همان پروسه | بدون هزینه‌ی اتصال | ۱ (تغییری نمی‌کند) |

## 8. محدودیت‌ها و هشدارها (Limitations)
- `LazyPDO` جایگزین type-hint `\PDO` نمی‌شود؛ در امضاهای عمومی، interface داخلی یا `LazyPDO` را بپذیرید.
- `__call` شفاف است اما متدهای جدید PDO (مثل getAttribute خاص) را چک کنید؛ متدهای پرکاربرد صریح پیاده شده‌اند.
- در sandbox پروسه‌ها ephemeral و بدون حافظه‌ی مشترک بین Requestها هستند؛ persistent اتصال در `php -S` تک‌نخی سود واقعی ندارد.
- فراموشی timeout سمت سرور (`wait_timeout`) یعنی اتصال‌های مرده؛ در پروسه‌های طولانی قبل از استفاده دوباره، سلامت اتصال را بسنجید.
- `ATTR_TIMEOUT` فقط زمان اتصال است؛ برای مهلت خود کوئری باید `max_execution_time` سِشن ست شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] حداکثر یک اتصال به‌ازای هر پروسه باز می‌شود (openCount=1)

## 10. منابع و ارجاعات (References)
- PDO::__construct و ATTR_TIMEOUT: https://www.php.net/manual/en/pdo.construct.php
- PDO Connections (اتصال‌های Persistent): https://www.php.net/manual/en/pdo.connections.php
- PDO::getAttribute: https://www.php.net/manual/en/pdo.getattribute.php
