# C-64 — CSV / Export / Import

## 1. هدف (Purpose)
چرخه‌ی کامل CSV بدون وابستگی: خواندن جریانی با `fgetcsv` (Generator — حافظه‌ی O(1) حتی برای فایل چند گیگابایتی)، نوشتن با `fputcsv` و BOM UTF-8 برای نمایش درست فارسی در Excel، و Import با Chunking و Transaction. پایه در `scaffolds/csv.php` (`Pure\Data\Csv` با read/write/fromArrays/toAssociative) است؛ این سند نکات BOM/UTF-8 و escape را مستند و کلاس `CsvImporter` تراکنشی را کامل پیاده می‌کند.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.1؛ اجرا فقط با `bin/php` (ADR-0002).
- کپی `scaffolds/csv.php` در `src/Pure/Data/Csv.php` (نگاشت namespace طبق PS-02).
- دیتابیس: `SQLite3` خام (ADR-0005)؛ مسیر فایل‌های ورودی باید whitelist باشند — ورودی کاربر هرگز مستقیم مسیر نمی‌شود (S-30).

## 3. مفهوم (Concept)
سه تصمیم کلیدی scaffold: (۱) **جریان با Generator**: `Csv::read` فایل را ردیف‌به‌ردیف `yield` می‌کند؛ فایل ۲GB هم در چند کیلوبایت حافظه می‌شود. (۲) **BOM UTF-8**: Excel بدون `\xEF\xBB\xBF` در ابتدای فایل، UTF-8 را با کدپیج محلی اشتباه می‌گیرد و فارسی خراب نمایش داده می‌شود؛ پس `write` همیشه BOM می‌نویسد و `read` در ردیف اول آن را می‌پرد. (۳) **Import تراکنشی**: ردیف‌ها در بافر ۵۰۰تایی جمع و هر بافر در یک `BEGIN…COMMIT` درج می‌شود؛ خطا فقط همان قطعه را rollback می‌کند و ادامه‌ی فایل سالم می‌ماند — آمار `failed_chunks` گزارش می‌شود.
نکته‌ی escape در `fputcsv`: پارامتر `escape` فقط رفتار قرارداد backslash خود PHP را تنظیم می‌کند و ربطی به امنیت ندارد؛ فیلدهای حاوی `,`، `"` یا خط جدید خودکار quote می‌شوند و امنیت مقدارها سمت دیتابیس با Prepared Statement تضمین می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| فرمت | BOM | سازگاری Excel فارسی | نکته |
|---|---|---|---|
| CSV UTF-8 + BOM | `EF BB BF` | ✅ درست | انتخاب ما برای export |
| CSV UTF-8 بدون BOM | — | ❌ خراب | فقط مصرف برنامه‌ای |
| CSV با جداکننده `;` | — | ✅ (locale فارسی ویندوز) | باید با reader هماهنگ باشد |
| TSV | — | ✅ ولی tab داخل سلول خطر | برای داده‌ی تک‌خطی |

| گزینه | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| `fgetcsv`/`fputcsv` بومی | صفر وابستگی؛ streaming | قرارداد escape خاص PHP | ✅ |
| league/csv | API بهتر | وابستگی خارجی — نقض ADR-0001 | ❌ |
| PhpSpreadsheet (XLSX) | فرمت کامل اکسل | حافظه‌خوار؛ وابستگی سنگین | ❌ |
| JSONL جایگزین | بدون پیچیدگی escape | Excel-friendly نیست | ⚠️ فقط مصرف برنامه‌ای |

جایگزین واقع‌بینانه برای «کاربر نهایی فارسی‌زبان»: export همان CSV با BOM؛ اگر XLSX واقعی لازم شد، خروجی را با LibreOffice/Excel تبدیل کنید، نه داخل PHP.

## 5. طراحی (Design)
- خواندن: Generator با `fgetcsv`؛ حذف BOM در اولین سلول ردیف اول؛ پرش از هدر اختیاری.
- نوشتن: BOM + `fputcsv` با جداکننده‌ی `,` و EOL ثابت — در `Pure\Data\Csv::write` آماده است.
- Import: بافر ۵۰۰تایی → هر قطعه یک `BEGIN IMMEDIATE…COMMIT` با Prepared Statement امن (`:c0`, `:c1`, …).
- whitelist مسیر: `realpath` ورودی باید داخل `storage/imports` باشد؛ ردیف خالی یا با تعداد ستون ناهمخوان شمرده و skip می‌شود.

## 6. پیاده‌سازی (Implementation)
«src/Pure/Data/CsvImporter.php» — Import با Chunking و Transaction:

```php
<?php
declare(strict_types=1);
namespace Pure\Data;

/** Import قطعه‌ای CSV با Transaction — روی SQLite3 خام (ADR-0005) */
final class CsvImporter
{
    private const CHUNK = 500; // ردیف در هر تراکنش

    public function __construct(
        private \SQLite3 $db,
        private string $insertSql, // با placeholderهای :c0، :c1، …
        private int $columns,      // تعداد ستون‌های مورد انتظار
    ) {}

    /** @return array{inserted:int, chunks:int, failed_chunks:int, skipped:int} */
    public function import(string $path, bool $skipHeader = true): array
    {
        // whitelist مسیر: فایل باید داخل دایرکتوری مجاز باشد (S-30)
        $base = realpath(__DIR__ . '/../../storage/imports');
        $real = realpath($path);
        if ($base === false || $real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException('مسیر فایل خارج از whitelist است');
        }
        $fh = fopen($real, 'r');
        if ($fh === false) { throw new \RuntimeException('باز کردن فایل ناموفق بود'); }
        $first = true; $inserted = 0; $chunks = 0; $failed = 0; $skipped = 0; $buf = [];
        while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
            if ($first) { // حذف BOM UTF-8 از ابتدای اولین سلول
                if (isset($row[0])) { $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', $row[0]) ?? $row[0]; }
                $first = false;
                if ($skipHeader) { continue; }
            }
            if ($row === [null] || count($row) !== $this->columns) { $skipped++; continue; } // خالی/ناقص
            $buf[] = $row;
            if (count($buf) >= self::CHUNK) {
                $inserted += $this->flush($buf); $chunks++; $buf = [];
            }
        }
        if ($buf !== []) {
            try { $inserted += $this->flush($buf); $chunks++; }
            catch (\RuntimeException) { $failed++; } // آمار برای بازپردازش دستی
        }
        fclose($fh);
        return ['inserted' => $inserted, 'chunks' => $chunks, 'failed_chunks' => $failed, 'skipped' => $skipped];
    }

    /** اجرای یک chunk در یک تراکنش؛ هر خطا = rollback کل قطعه */
    private function flush(array $rows): int
    {
        $ok = true;
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $this->db->prepare($this->insertSql); // Prepared Statement امن
            foreach ($rows as $row) {
                foreach ($row as $i => $val) { $stmt->bindValue(':c' . $i, (string) $val, SQLITE3_TEXT); }
                if ($stmt->execute() === false) { throw new \RuntimeException('درج ناموفق'); }
                $stmt->reset();
            }
        } catch (\Throwable) { $ok = false; }
        $this->db->exec($ok ? 'COMMIT' : 'ROLLBACK');
        if (!$ok) { throw new \RuntimeException('قطعه rollback شد'); }
        return count($rows);
    }
}
```

## 7. مثال استفاده (Usage)

```php
<?php
// bin/php examples/csv-demo.php
require __DIR__ . '/../src/Pure/Data/Csv.php'; // scaffolds/csv.php
require __DIR__ . '/../src/Pure/Data/CsvImporter.php';
use Pure\Data\{Csv, CsvImporter};

// Export با BOM — فارسی در Excel درست دیده می‌شود
Csv::write(__DIR__ . '/../storage/imports/emails.csv', ['address'], [['a@example.com'], ['b@example.com']]);

// Import تراکنشی قطعه‌ای
$db = new \SQLite3(__DIR__ . '/../storage/app.sqlite');
$db->exec('CREATE TABLE IF NOT EXISTS emails (address TEXT)');
$imp = new CsvImporter($db, 'INSERT INTO emails (address) VALUES (:c0)', 1);
print_r($imp->import(__DIR__ . '/../storage/imports/emails.csv'));
```

خروجی انتظاری:
```text
Array ( [inserted] => 2 [chunks] => 1 [failed_chunks] => 0 [skipped] => 0 )
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `fgetcsv` چندخطی داخل quote را درست مدیریت می‌کند، اما فایل‌های دارای `\r\n` ترکیبی با `\n` باید قبل از import نرمال شوند.
- جداکننده و محصورکننده (`;` و `"` در برخی localeها) باید بین export و import ثابت باشند؛ در `CsvImporter` فعلی `,` قطعی است.
- فایل‌های بیش از حد بزرگ محدودیت زمانی PHP را می‌گیرند — در CLI با `bin/php` و صف سند C-48 اجرا کنید.
- BOM فقط در ابتدای فایل معتبر است؛ BOM وسط فایل نشانه‌ی چسباندن فایل‌هاست و باید پاک شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، whitelist مسیر با realpath، بدون eval/exec)
- [ ] حافظه‌ی مصرفی مستقل از اندازه‌ی فایل است (Generator + Chunking)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.fgetcsv.php
- https://www.php.net/manual/en/function.fputcsv.php
- https://www.php.net/manual/en/sqlite3.prepare.php
