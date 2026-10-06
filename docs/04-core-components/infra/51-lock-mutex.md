# C-51 — Lock / Mutex

## 1. هدف (Purpose)
همگام‌سازی عملیات حساس بین پردازه‌ها: قفل فایل با `flock` (پیش‌فرض)، مرور مفهومی قفل DB با `SELECT ... FOR UPDATE`، قفل APCu برای همان پروسه و رفع Race Condition در عملیات حساس (مثل شمارنده، اعتبارسنجی یکتا، نوشتن گزارش). پیاده‌سازی مرجع: `scaffolds/mutex.php` (کلاس `Pure\Infra\FileMutex`) با helper امن `withLock`.

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/mutex.php` در `src/Pure/Infra/` و دایرکتوری قفل نوشتن‌پذیر (`storage/locks/` یا tmp).
- آشنایی با اتمیک بودن `flock` و آزادسازی خودکار در پایان پروسه (سند T-06).
- برای قفل DB: اتصال PDO/SQLite با تراکنش (سند C-12/C-13).
- sandbox: همه‌ی پردازه‌ها با `bin/php` استارت می‌شوند و قفل فقط روی یک فایل‌سیستم معتبر است.

## 3. مفهوم (Concept)
- **Race Condition**: دو Request هم‌زمان «بخوان → تصمیم → بنویس» را اجرا کنند، نتیجه به ترتیب زمانی حساس است (مثلاً دو بار ثبتِ یکتای همان ایمیل یا دوبار کسر موجودی).
- **FileMutex با flock**: هر قفل یک فایل `name.lock`؛ `flock(LOCK_EX | LOCK_NB)` در حلقه با مکث ۱۰ms تا timeout — غیرمسدودکننده به‌جای انتظار بی‌پایان؛ آزادسازی تضمینی با `finally` در `withLock`.
- **قفل DB (مفهومی)**: درون تراکنش `SELECT * FROM accounts WHERE id=? FOR UPDATE` ردیف را قفل می‌کند تا commit/rollback؛ قوی‌تر از فایل است اما به اتصال فعال و موتور تراکنشی نیاز دارد (MyISAM/SQLite حالت‌های محدودتری دارند).
- **قفل APCu**: `apcu_add('lock:key', 1, 60)` اتمیک است و برای قفل‌های کوتاه درون یک pool FPM مناسب است؛ در CLI هر پروسه‌ی `bin/php` حافظه‌ی جدا دارد، پس بین پردازه‌های sandbox معتبر نیست.
- **Deadlock**: قفل‌ها را همیشه به یک ترتیب به‌دست بگیرید و با timeout رها کنید؛ `withLock` هرگز قفل را فراموش نمی‌کند (finally).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | محدوده‌ی اعتبار | مزیت | عیب | تصمیم |
|---|---|---|---|---|
| FileMutex (flock) | همه‌ی پروسه‌های یک ماشین | بدون وابستگی؛ self-releasing | فقط یک فایل‌سیستم | پیش‌فرض |
| DB `FOR UPDATE` | همه‌ی اتصال‌های DB | قوی؛ با داده هم‌محل | هزینه‌ی تراکنش؛ اتصال لازم | عملیات مالی |
| APCu | یک pool FPM | فوق‌سریع | غیرماندگار؛ CLI معتبر نیست | قفل‌های کوتاه درون request |
| Semaphore (sysvsem) | سیستم | بومی | نصب/چندپلتفرمی نبودن | رد |

مقایسه با جایگزین: Redis lock (SET NX) توزیع‌شده است اما وابستگی خارجی دارد (ADR-0001) و در sandbox سرویس ندارد؛ برای تک‌سرور FileMutex و برای تراکنش‌های حساس قفل DB کافی است.

## 5. طراحی (Design)
```
FileMutex(dir)
 ├─ acquire(name, timeout)  → fopen(c+) → حلقه‌ی flock(LOCK_EX|LOCK_NB) + usleep(10ms)
 ├─ release(name)           → flock(LOCK_UN) + fclose + unset
 ├─ withLock(name, fn, t)   → acquire → try/finally { release }  ← آزادسازی تضمینی
 └─ path(name)              → پاک‌سازی / \ .. NUL از نام (ضد Path Traversal)
مثال حساس: ذخیره‌ی «رزرو صندلی» زیر withLock + اعتبارسنجی یکتا درون قفل
DB: BEGIN → SELECT ... FOR UPDATE → UPDATE → COMMIT (مفهومی، بدون کد تولیدی)
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Infra;

use RuntimeException;

final class FileMutex
{
    /** @var array<string, resource> دستگیره‌های قفل‌های گرفته‌شده در همین شیء */
    private array $handles = [];

    public function __construct(
        private readonly string $dir,
    ) {
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('cannot create mutex directory: ' . $dir);
        }
    }

    /** گرفتن قفل انحصاری تا timeout ثانیه (غیرمسدودکننده با مکث ۱۰ms) */
    public function acquire(string $name, int $timeoutSeconds = 5): bool
    {
        if (isset($this->handles[$name])) { return true; } // قفل تکراری در همین شیء
        $handle = fopen($this->path($name), 'c+');
        if ($handle === false) { return false; }
        $deadline = microtime(true) + max(0, $timeoutSeconds);
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) { fclose($handle); return false; }
            usleep(10_000);
        }
        $this->handles[$name] = $handle;
        return true;
    }

    /** آزادسازی و بستن قفل */
    public function release(string $name): void
    {
        if (!isset($this->handles[$name])) { return; }
        flock($this->handles[$name], LOCK_UN);
        fclose($this->handles[$name]);
        unset($this->handles[$name]);
    }

    /** اجرای تابع زیر قفل؛ آزادسازی در finally تضمین می‌شود */
    public function withLock(string $name, callable $fn, int $timeout = 5): mixed
    {
        if (!$this->acquire($name, $timeout)) {
            throw new RuntimeException('cannot acquire lock: ' . $name);
        }
        try { return $fn(); } finally { $this->release($name); }
    }

    /** مسیر امن فایل قفل — ضد Path Traversal (بدون / \ .. NUL) */
    private function path(string $name): string
    {
        $safe = str_replace(['/', '\\', "\0", '..'], '_', $name);
        return rtrim($this->dir, '/\\') . '/' . $safe . '.lock';
    }
}

// --- نمونه‌ی رفع Race Condition: شمارنده‌ی بازدید ایمن ---
final class SafeCounter
{
    public function __construct(private readonly FileMutex $mutex, private readonly string $file) {}

    /** «بخوان + جمع + بنویس» به‌صورت اتمیک زیر قفل انجام می‌شود */
    public function increment(): int
    {
        return (int) $this->mutex->withLock('counter-' . basename($this->file), function (): int {
            $count = is_file($this->file) ? (int) file_get_contents($this->file) : 0;
            file_put_contents($this->file, (string) (++$count), LOCK_EX);
            return $count;
        });
    }
}
```

## 7. مثال استفاده (Usage)
```bash
$ bin/php -r '
require "scaffolds/mutex.php";
$m = new Pure\Infra\FileMutex("storage/locks");
// شبیه‌سازی دو رقیب: قفل اول گرفته می‌شود، دومی با timeout صفر رد می‌شود
var_dump($m->acquire("report"));
$m2 = new Pure\Infra\FileMutex("storage/locks");
var_dump($m2->acquire("report", 0));
$m->release("report");
var_dump($m2->acquire("report", 0));'
bool(true)
bool(false)
bool(true)
```
دستور دوم (باLock): `echo $m->withLock("counter", fn () => 42, 1);` → `42` — اجرای تابع زیر قفل با آزادسازی تضمینی.
سناریوی شکست: `withLock("report", fn, 0)` وقتی قفل نزد پردازه‌ی دیگر است → `RuntimeException: cannot acquire lock: report` — caller تصمیم retry/۴۲۹ می‌گیرد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- قفل فایل فقط در یک فایل‌سیستم معتبر است و در NFS اطمینان‌پذیر نیست؛ چند سرور → قفل DB یا Redlock.
- در sandbox پردازه‌ها ephemeral هستند: پس از پایان نشست `bin/php` قفل خودکار آزاد می‌شود (رفتار flock) و APCu بین دو اجرا حافظه‌ی مشترک ندارد؛ قفل APCu در این سند فقط مفهومی است.
- قفل DB (`SELECT ... FOR UPDATE`) را فقط درون تراکنش کوتاه بگیرید؛ قفل‌های طولانی گلوگاه است.
- نام قفل از ورودی کاربر هرگز مستقیم به `path()` نرسد؛ پاک‌سازی traversal داخل کلاس انجام می‌شود ولی کلید را خودتان نرمال کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] آزادسازی قفل در finally تضمین شده و نام قفل ضد Path Traversal پاک‌سازی می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.flock.php
- https://www.php.net/manual/en/function.usleep.php
- https://www.php.net/manual/en/function.apcu-add.php
