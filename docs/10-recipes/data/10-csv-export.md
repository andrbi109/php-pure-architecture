# R-10 — CSV Export

## 1. هدف (Purpose)
خروجی‌گرفتن CSV جریانی از دیتابیس در PHP خالص با حافظه O(1): رعایت Header، درج BOM برای سازگاری با Excel، حفاظت در برابر CSV Injection و پشتیبانی از فرمت‌های مختلف (دلی‌میتر/Enclosure سفارشی، Excel-safe، TSV).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+؛ scaffoldها: `autoloader.php`، `response.php`، `pdo-factory.php`، `repository.php`.
- MariaDB کاربر-فضا روی پورت 13306 با `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY = false`؛ اجرا فقط با `bin/php` و `bin/php -S`.

## 3. مفهوم (Concept)
به‌جای ساخت رشته کامل در حافظه، با `fputcsv` مستقیماً به `php://output` می‌نویسیم و هر ردیف بلافاصله flush می‌شود؛ حافظه O(1) می‌ماند. BOM سه‌بایتی `\xEF\xBB\xBF` در ابتدا Excel را برای UTF-8 آماده می‌کند. سلول‌هایی که با `= + - @` شروع می‌شوند فرمول Excel تزریق می‌پذیرند (CSV Injection) و با پیشوند `'` خنثی می‌شوند. نام فایل در `Content-Disposition` باید sanitize شود تا Header Injection ناممکن گردد.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | انتخاب |
| --- | --- | --- | --- |
| Streaming با fputcsv | حافظه O(1)؛ دانلود فوری | هدر پس از شروع قابل تغییر نیست | ✅ |
| آرایه + implode | ساده‌ترین کد | OOM روی رکورد زیاد | ❌ |
| تولید XLSX دستی | قالب‌بندی کامل | پیچیده؛ خارج از هدف | ❌ |
| SELECT … INTO OUTFILE | سریع‌ترین حالت | دسترسی ویژه DB؛ خارج از PHP | — |

## 5. طراحی (Design)
جریان: `begin(headers + BOM) → row(header) → unbuffered cursor → هر ردیف: safeCell → fputcsv → flush هر ۱۰۰۰ ردیف → closeCursor`. ساختار: `app/export/CsvExporter.php`، `app/bin/export-demo.php` و مسیر `GET /admin/users.csv` در `app/routes.php`.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — کلاس Exporter، هدرهای دانلود و نام فایل امن
```php
<?php declare(strict_types=1); // app/export/CsvExporter.php
final class CsvExporter
{
    /** @var resource */
    private $out;
    private int $count = 0;
    public function __construct(private string $filename = 'export.csv', private string $delimiter = ',', private string $enclosure = '"') {}

    public function begin(bool $bom = true): void
    {
        while (ob_get_level() > 0) { ob_end_clean(); }   // هدر باید اول ارسال شود!
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $this->safeName() . '"');
        header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
        $this->out = fopen('php://output', 'w');
        if ($bom) fwrite($this->out, "\xEF\xBB\xBF");    // BOM برای Excel
    }
    private function safeName(): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $this->filename) ?? '';
        return $name !== '' ? $name : 'export.csv';
    }
}
```

### گام ۲ — حفاظت CSV Injection و نوشتن ردیف
```php
<?php declare(strict_types=1); // داخل CsvExporter
public static function safeCell(string|int|float|null $v): string
{
    $s = (string) $v;
    // Excel مقدارهایی که با = + - @ شروع می‌شوند را به‌عنوان فرمول اجرا می‌کند
    if ($s !== '' && strspn($s[0], '=+-@') === 1) $s = "'" . $s;
    return $s;
}
public function row(array $cells): void
{
    fputcsv($this->out, array_map(self::safeCell(...), $cells), $this->delimiter, $this->enclosure, '\\');
    $this->count++;
}
```

### گام ۳ — Streaming از دیتابیس با Cursor بدون‌بافر
```php
<?php declare(strict_types=1); // داخل CsvExporter
public function fromQuery(\PDO $pdo, string $sql, array $params, array $header): int
{
    $this->begin();
    $this->row($header);
    $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false); // بدون بافر
    $st = $pdo->prepare($sql);
    $st->execute($params);
    foreach ($st as $r) {                 // fetch تک‌ردیفی؛ حافظه O(1)
        $this->row(array_values((array) $r));
        if ($this->count % 1000 === 0) flush();
    }
    $st->closeCursor();
    fclose($this->out);
    return $this->count - 1;              // منهای سطر هدر
}
```

### گام ۴ — فرمت‌های مختلف و Endpoint دانلود
```php
<?php declare(strict_types=1); // فرمت‌ها
$excel = new CsvExporter('users-excel.csv', delimiter: ';');  // Excel فارسی
$tsv   = new CsvExporter('users.tsv', delimiter: "\t");
$pipe  = new CsvExporter('users-pipe.csv', delimiter: '|', enclosure: "'");
```
```php
<?php declare(strict_types=1); // app/routes.php
$router->get('/admin/users.csv', function () use ($pdo): never {
    (new CsvExporter('users.csv'))->fromQuery(
        $pdo,
        'SELECT id, name, email FROM users WHERE created_at >= :since ORDER BY id',
        ['since' => '2025-01-01'],
        ['id', 'name', 'email'],
    );
    exit;
});
```
```php
<?php declare(strict_types=1); // app/bin/export-demo.php — بدون وب‌سرور
require __DIR__ . '/../../scaffolds/autoloader.php';
require __DIR__ . '/../../scaffolds/pdo-factory.php';
ob_start();
(new CsvExporter('users.csv'))->fromQuery(
    Pure\Db\PDOFactory::fromConfig([           // سندباکس: MariaDB کاربر-فضا روی پورت 13306
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306,
        'database' => 'app_db', 'username' => 'app', 'password' => 'app', 'charset' => 'utf8mb4',
    ]),
    'SELECT id, name, email FROM users ORDER BY id',
    [],
    ['id', 'name', 'email'],
);
file_put_contents(__DIR__ . '/../storage/users.csv', (string) ob_get_clean());
echo "done\n";
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t app/public
curl -i localhost:8080/admin/users.csv
bin/php app/bin/export-demo.php
```
خروجی انتظاری:
```
HTTP/1.1 200 OK
Content-Type: text/csv; charset=UTF-8
Content-Disposition: attachment; filename="users.csv"
```
```csv
id,name,email
1,علی,ali@example.com
2,'=SUM(1+1),bad@x.com
```
توجه: سلول فرمول‌دار به `'=SUM(1+1)` تبدیل شده است (خنثی‌سازی Injection) و فایل با BOM شروع می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- بعد از اولین بایت خروجی، هدر قابل تغییر نیست؛ همه اعتبارسنجی‌ها و خطاها **قبل از begin** کنترل شوند.
- Cursor بدون‌بافر اتصال را تا پایان Export مشغول می‌کند؛ Query موازی روی همان اتصال اجرا نشود.
- `pdo_sqlite` غایب است؛ از کلاس SQLite3 (fetch تک‌ردیفی با `query`) یا MariaDB کاربر-فضا روی پورت 13306 استفاده کنید؛ `php -S` تک‌نخی است و Export سنگین با محدودیت ردیف اجرا شود.
- پردازش‌ها ephemeral هستند و تونل موقت ممکن است پاسخ را بافر کند؛ برای تست حجم مستقیماً با curl دریافت کنید و همه‌چیز فقط با bin/php اجرا شود.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (خنثی‌سازی CSV Injection، sanitize نام فایل، Prepared Statement، no-store و nosniff)
- [ ] BOM UTF-8 درج می‌شود و حافظه O(1) با Cursor بدون‌بافر و flush دوره‌ای حفظ می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.fputcsv.php
- https://www.php.net/manual/en/pdo.mysql.php
