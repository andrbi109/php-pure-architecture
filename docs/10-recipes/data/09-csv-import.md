# R-09 — CSV Import

## 1. هدف (Purpose)
درون‌ریزی امن فایل‌های CSV حجیم به دیتابیس در PHP خالص: خواندن Chunked با حافظه O(1)، اعتبارسنجی هر ردیف، گزارش خطای خط‌محور و درج Transactional تضمین‌شده در هر دسته.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+؛ scaffoldها: `autoloader.php`، `csv.php`، `validator.php`، `pdo-factory.php`، `transaction-manager.php`، `logger.php`.
- جدول مقصد `users(name, email, age)` در MariaDB کاربر-فضا (پورت 13306) یا کلاس SQLite3؛ فایل ورودی UTF-8 بدون BOM و پوشه پایدار `app/storage/errors`.

## 3. مفهوم (Concept)
فایل با `fopen`/`fgetcsv` به‌صورت جریانی خوانده می‌شود (هرگز `file()` یا خواندن کامل در حافظه) تا مصرف حافظه O(1) بماند. ردیف‌ها در دسته‌های ۵۰۰تایی اعتبارسنجی و درون یک Transaction درج می‌شوند؛ ردیف خراب فقط خودش رد می‌شود و با شماره خط در گزارش ثبت می‌گردد. کل عملیات با Run ID (`random_bytes`) قابل ردیابی است و خلاصه `{total, inserted, rejected}` برگردانده می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | انتخاب |
| --- | --- | --- | --- |
| Chunked + Transaction per chunk | حافظه O(1)؛ خطای محدود به دسته | کمی پیچیده‌تر | ✅ |
| file() + یک Transaction بزرگ | کد ساده‌تر | OOM روی فایل بزرگ؛ بازگشت کامل | ❌ |
| LOAD DATA INFILE | فوق‌سریع | بدون اعتبارسنجی ردیفی؛ دسترسی ویژه | — |
| INSERT تک‌به‌تک بدون Transaction | ساده | بسیار کند؛ حالت ناقص | ❌ |

## 5. طراحی (Design)
جریان: `fopen → [chunk 500] → RowValidator → [ok: buffer → BEGIN → INSERT → COMMIT | bad: errors[{line,reason}]] → flush باقی‌مانده → گزارش JSON با Run ID`. ساختار: `app/import/CsvReader.php`، `RowValidator.php`، `CsvImporter.php`، `app/bin/import-users.php` و `app/storage/errors/`.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — باز کردن فایل و نقشه هدر
```php
<?php declare(strict_types=1); // app/import/CsvReader.php
final class CsvReader
{
    /** @return array{0:resource,1:array<string,int>}|null */
    public function open(string $path, array $expected): ?array
    {
        $h = fopen($path, 'r');
        if ($h === false) return null;
        if (($header = fgetcsv($h, 0, ',', '"', '\\')) === false) { fclose($h); return null; }
        $map = [];
        foreach ($header as $i => $name) {
            if (in_array($name, $expected, true)) $map[$name] = $i;
        }
        if (count($map) !== count($expected)) { fclose($h); return null; } // هدر ناقص
        return [$h, $map];
    }
}
```

### گام ۲ — اعتبارسنجی ردیف
```php
<?php declare(strict_types=1); // app/import/RowValidator.php
final class RowValidator
{
    /** @return array<string,mixed>|null null یعنی ردیف رد شده */
    public function validate(array $row, array $map): ?array
    {
        $email = trim((string) ($row[$map['email']] ?? ''));
        $name  = trim((string) ($row[$map['name']] ?? ''));
        $age   = (int) ($row[$map['age']] ?? -1);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) return null;
        if ($name === '' || mb_strlen($name) > 100 || $age < 0 || $age > 130) return null;
        return ['name' => $name, 'email' => $email, 'age' => $age];
    }
}
```

### گام ۳ — Importer با Chunk و Run ID
```php
<?php declare(strict_types=1); // app/import/CsvImporter.php
final class CsvImporter
{
    private const CHUNK = 500;
    public function __construct(private \PDO $pdo, private RowValidator $v, private string $errorDir) {}
    public function import(string $path, array $expected): array
    {
        $opened = (new CsvReader())->open($path, $expected);
        if ($opened === null) throw new RuntimeException('فایل یا هدر نامعتبر است');
        [$h, $map] = $opened;
        $runId = bin2hex(random_bytes(8));
        $st    = $this->pdo->prepare('INSERT INTO users (name, email, age) VALUES (:n, :e, :a)');
        $total = $ok = $bad = 0; $line = 1; $errors = []; $buffer = [];
        while (($row = fgetcsv($h, 0, ',', '"', '\\')) !== false) {
            $line++; $total++;
            $clean = $this->v->validate($row, $map);
            if ($clean === null) { $bad++; $errors[] = ['line' => $line, 'reason' => 'invalid']; continue; }
            $buffer[] = $clean;
            if (count($buffer) >= self::CHUNK) $this->flush($st, $buffer, $ok);
        }
        $this->flush($st, $buffer, $ok);
        fclose($h);
        $this->writeReport($runId, $errors);
        return ['run' => $runId, 'total' => $total, 'inserted' => $ok, 'rejected' => $bad];
    }
}
```

### گام ۴ — Flush تراکنشی، گزارش خطا و Command اجرا
```php
<?php declare(strict_types=1); // داخل CsvImporter
private function flush(\PDOStatement $st, array &$buffer, int &$ok): void
{
    if ($buffer === []) return;
    $this->pdo->beginTransaction();
    try {
        foreach ($buffer as $r) {
            $st->execute(['n' => $r['name'], 'e' => $r['email'], 'a' => $r['age']]);
        }
        $this->pdo->commit();
        $ok += count($buffer);
    } catch (Throwable $e) {
        $this->pdo->rollBack();
        // Logger instance method است (سند C-44) — در کلاس واقعی به‌صورت وابستگی تزریق شود
        (new Pure\Logging\Logger(__DIR__ . '/../storage/logs/import.log', 0))->error('csv_chunk_failed', ['msg' => $e->getMessage()]);
    } finally {
        $buffer = [];
    }
}
private function writeReport(string $runId, array $errors): void
{
    if (!is_dir($this->errorDir)) @mkdir($this->errorDir, 0770, true);
    file_put_contents($this->errorDir . "/import-$runId.json",
        (string) json_encode($errors, JSON_UNESCAPED_UNICODE));
}
```
```php
<?php declare(strict_types=1); // app/bin/import-users.php
foreach (['autoloader', 'pdo-factory', 'logger'] as $s) require __DIR__ . "/../../scaffolds/$s.php";
$pdo = Pure\Db\PDOFactory::fromConfig([ // سندباکس: MariaDB کاربر-فضا روی پورت 13306
    'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306,
    'database' => 'app_db', 'username' => 'app', 'password' => 'app', 'charset' => 'utf8mb4',
]);
$imp = new CsvImporter($pdo, new RowValidator(), __DIR__ . '/../storage/errors');
print_r($imp->import(__DIR__ . '/../data/users.csv', ['name', 'email', 'age']));
```

## 7. مثال استفاده (Usage)
```bash
bin/php app/bin/import-users.php
```
ورودی `app/data/users.csv`:
```csv
name,email,age
علی,ali@example.com,30
بد,,25
```
خروجی انتظاری: `Array ( [run] => 9f3a1b2c4d5e6f70 [total] => 2 [inserted] => 1 [rejected] => 1 )`
محتوای `app/storage/errors/import-<run>.json`: `[{"line":3,"reason":"invalid"}]`

## 8. محدودیت‌ها و هشدارها (Limitations)
- فایل باید UTF-8 بدون BOM باشد؛ BOM ابتدای فایل نام ستون اول را خراب می‌کند — قبل از import حذف شود.
- `pdo_sqlite` غایب است؛ از کلاس SQLite3 یا MariaDB کاربر-فضا روی پورت 13306 استفاده کنید.
- خطای وسط یک Chunk کل آن دسته را رد می‌کند؛ برای رفتار ردیف‌محور، Constraintهای UNIQUE را پیش‌اعتبارسنجی کنید.
- پردازش‌ها ephemeral هستند؛ ورودی/گزارش در مسیر پایدار نگه داشته شود و import با ذخیره آخرین خط، resume‌پذیر طراحی شود.
- `php -S` و تونل موقت در این Recipe نقشی ندارند؛ اجرا فقط CLI با bin/php.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، سقف طول فیلدها، گزارش بدون داده خام حساس، مجوز 0770 برای پوشه گزارش)
- [ ] مصرف حافظه مستقل از حجم فایل است و Run ID + گزارش خط‌محور تولید می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.fgetcsv.php
- https://www.php.net/manual/en/pdo.transactions.php
