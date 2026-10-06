# C-66 — PDF سبک

## 1. هدف (Purpose)
تولید PDF ساده‌ی لاتین با نوشتن مستقیم ساختار PDF نسخه ۱.۴: header (`%PDF-1.4`)، پنج object (Catalog/Pages/Page/Font/Content Stream با Helvetica)، جدول xref و trailer — بدون هیچ کتابخانه‌ای، فقط رشته‌سازی دقیق با آفست بایتی. کاربرد: گزارش‌ها و رسیدهای ساده‌ی لاتین. محدودیت صریح و عمدی: **متن فارسی و UTF-8 در این روش پشتیبانی نمی‌شود**؛ برای اسناد فارسی، جایگزین §8 (HTML چاپ‌پذیر) توصیه می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.1؛ اجرا فقط با `bin/php` (ADR-0002) — هیچ پسوندی لازم نیست؛ خروجی یک رشته‌ی متنی است.
- ذخیره‌ی فایل در `storage/pdf` با مجوز 0770؛ نام فایل با whitelist (S-30)، هرگز از ورودی خام کاربر.
- تست صحت: بررسی `%PDF-1.4` و `%%EOF` و باز شدن در Reader استاندارد (Adobe/مرورگر).

## 3. مفهوم (Concept)
فایل PDF مجموعه‌ای از object است که در انتهای فایل با جدول xref (آفست بایتی هر object از ابتدای فایل) و trailer (اشاره به Root = Catalog) فهرست می‌شوند. ساختار حداقلی ما: Catalog (1) → Pages (2) → Page (3) با MediaBox A4 (595×842 point) → Font Helvetica Type1 با انکودینگ WinAnsiEncoding (4) → Content Stream (5) با دستورات متن: `BT` شروع، `/F1 size Tf` انتخاب فونت، `x y Td` مکان، `(…) Tj` نوشتن، `ET` پایان.
متن باید escape شود: `\` و `(` و `)`. چون WinAnsi فقط ۲۵۶ نویسه‌ی لاتین دارد، هر بایت خارج از `\x20–\x7E` (شامل همه‌ی حروف فارسی) عمداً به `?` تبدیل می‌شود — یعنی سند کریپت‌شدن فارسی را مخفی نمی‌کند، صادقانه نشان می‌دهد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| نوشتن مستقیم PDF | صفر وابستگی؛ خروجی PDF واقعی؛ ~۷۰ خط کد | فقط لاتین؛ تک‌صفحه؛ بدون تصویر/لینک | ✅ برای گزارش سبک |
| FPDF/tfpdf | فارسی (tfpdf) با فونت TTF | وابستگی خارجی — نقض ADR-0001 | ❌ در این لایه |
| dompdf | HTML→PDF | فریم‌ورک سنگین؛ حافظه‌خوار | ❌ |
| wkhtmltopdf | کیفیت بالا | باینری سیستمی جدا | ❌ |
| HTML چاپ‌پذیر | فارسی کامل با فونت سیستم؛ سند C-33 | «PDF» نیست؛ چاپ به عهده‌ی کاربر | ✅ جایگزین رسمی فارسی |

جایگزین فارسی به‌طور عملی: خروجی صفحه‌ی HTML با CSS چاپ (`@media print`) بسازید؛ کاربر با «چاپ به PDF» مرورگر سند فارسی کامل می‌گیرد — برای این پروژه‌ی zero-dependency توصیه‌ی رسمی است.

## 5. طراحی (Design)
- متد `text(x, y, size, str)` دستورات را در بافر content جمع می‌کند؛ `render()` پنج object را با شماره‌گذاری بایت‌دقیق می‌سازد.
- xref با فرمت ثابت `%010d 00000 n` و ورودی 0 به‌صورت آزاد (`f`)؛ trailer با `/Size 6` و `/Root 1 0 R`.
- escape متن: `\` → `\\`، `(` → `\(`، `)` → `\)`؛ هر کاراکتر خارج `\x20–\x7E` → `?`.
- مختصات y ورودی از بالای صفحه است (رایج در UI) و در دستور به فاصله از پایین تبدیل می‌شود (`PAGE_H - y`).

## 6. پیاده‌سازی (Implementation)
«src/Pure/Infra/Pdf/PdfLight.php» — کد کامل حداقلی:

```php
<?php
declare(strict_types=1);
namespace Pure\Infra\Pdf;

/** تولید PDF ۱.۴ حداقلی — فقط متن لاتین با Helvetica (WinAnsi) */
final class PdfLight
{
    private const PAGE_W = 595;  // A4 بر حسب point
    private const PAGE_H = 842;

    private array $ops = []; // بافر دستورات content stream

    /** افزودن یک خط متن؛ ورودی y از بالای صفحه، خروجی به فاصله از پایین تبدیل می‌شود */
    public function text(int $x, int $y, int $size, string $str): self
    {
        // فقط نویسه‌های چاپ‌شدنی لاتین؛ بقیه (شامل فارسی) عمداً به ? تبدیل می‌شوند
        $esc = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'],
            preg_replace('/[^\x20-\x7E]/', '?', $str) ?? '');
        $this->ops[] = sprintf('BT /F1 %d Tf %d %d Td (%s) Tj ET', $size, $x, self::PAGE_H - $y, $esc);
        return $this;
    }

    /** ساخت رشته‌ی کامل PDF: پنج object + xref بایت‌دقیق + trailer */
    public function render(): string
    {
        $content = implode("\n", $this->ops);
        $objs = [
            '<< /Type /Catalog /Pages 2 0 R >>',                    // 1: Catalog
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',            // 2: Pages
            sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] ' .
                '/Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>', self::PAGE_W, self::PAGE_H), // 3: Page
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>', // 4: Font
            sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($content), $content), // 5: Content
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $body) { // ثبت آفست بایتی هر object
            $offsets[$i + 1] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$body}\nendobj\n";
        }
        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n"; // ورودی 0: آزاد
        foreach ($offsets as $off) {
            $pdf .= sprintf("%010d 00000 n \n", $off);
        }
        $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";
        return $pdf;
    }
}
```

## 7. مثال استفاده (Usage)

```php
<?php
// bin/php examples/pdf-demo.php
require __DIR__ . '/../src/Pure/Infra/Pdf/PdfLight.php';
use Pure\Infra\Pdf\PdfLight;

$pdf = (new PdfLight())
    ->text(72, 100, 18, 'Order Receipt #1234')
    ->text(72, 130, 12, 'Total: EUR 42.00')
    ->text(72, 150, 10, "Non-Latin chars become ?: \xC3\xA9\xD8\xB3")
    ->render();
// تست انتظاری: ساختار سر و ته فایل
var_dump(str_starts_with($pdf, '%PDF-1.4'), str_ends_with($pdf, '%%EOF'));
file_put_contents(__DIR__ . '/../storage/pdf/receipt-1234.pdf', $pdf);
```

خروجی انتظاری:
```text
bool(true)
bool(true)
```
فایل ساخته‌شده باید در Adobe/مرورگر باز شود و یک صفحه‌ی A4 با سه خط متن Helvetica نشان دهد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- **فارسی/UTF-8 پشتیبانی نمی‌شود**: فونت Type1 استاندارد فقط WinAnsi است و RTL، اتصال حروف و شکل‌دهی عربی وجود ندارد؛ برای فارسی HTML چاپ‌پذیر بسازید (§4) یا یک Reader/کتابخانه‌ی TTF معرفی کنید.
- تک‌صفحه و بدون تصویر/لینک/جدول است؛ صفحه‌ی دوم یعنی افزودن object Page و Content دوم به `/Kids` و `Count`.
- بدون فشرده‌سازی (`/Filter /FlateDecode` نداریم)؛ برای متن زیاد، حجم فایل بزرگ می‌شود — افزودن `gzcompress` روی stream گام بعدی طبیعی است.
- این کلاس جایگزین اعتبارسنجی ورودی کاربر نیست؛ escape فقط برای نحو PDF است، نه امنیت محتوا.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (escape کامل متن، ذخیره در مسیر whitelist، بدون eval/exec)
- [ ] تست انتظاری خروجی با `%PDF-1.4` و `%%EOF` در Usage آمده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.sprintf.php
- https://www.php.net/manual/en/function.strlen.php
- https://www.php.net/manual/en/function.file-put-contents.php
