# T-23 — Snapshot / Golden Test

## 1. هدف (Purpose)
ثبت خروجی مورد انتظار یک عملیات پیچیده (رندر فاکتور، خروجی API، ساخت Query) در «فایل طلایی» و مقایسه خودکار در اجرای بعدی. هدف: خواناترین شکل ادعا برای خروجی‌های حجیم — به‌جای ده‌ها assert، یک مقایسه کامل + دیف واقعی در شکست.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- `Pure\Testing\AssertionFailed` از runner (برای پیام شکست خوانا)
- قاعده: خروجی snapshot باید قطعی باشد — هیچ `time()`/`random_bytes`/UUID در آن نباشد

## 3. مفهوم (Concept)
اولین اجرا خروجی را در `snapshots/*.snap.json` می‌نویسد (حالت ثبت)؛ اجراهای بعدی همان خروجی را دوباره می‌سازند و بایت‌به‌بایت با فایل طلایی مقایسه می‌کنند. فلگ `--update-snapshot` (خوانده‌شده از `argv`) ثبت دوباره را اجباری می‌کند تا تغییر عمدی خروجی با بازبینی git تأیید شود — الگوی Approval Testing: خروجی واقعی را می‌بینی و تأیید می‌کنی.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | خوانایی شکست | نگهداری | مناسب برای |
|---|---|---|---|
| Snapshot فایل JSON + دیف git | عالی | کم | خروجی حجیم و ساختاری |
| assert دستی فیلد به فیلد | متوسط | زیاد در schemaهای بزرگ | واریانت‌های کم‌فیلد |
| فقط checksum/hash | ضعیف (دیف ندارد) | کم | محتوای باینری |

مقایسه با جایگزین: hash خروجی کوچک و سریع است اما هنگام شکست هیچ اطلاعی از «چه چیزی عوض شد» نمی‌دهد؛ JSON snapshot با `git diff` دقیقاً محل تغییر را نشان می‌دهد و بازبینی انسانی را ممکن می‌کند.

## 5. طراحی (Design)
- `Snapshot::fromCli(dir)`: فلگ `--update-snapshot` را از `argv` می‌خواند.
- `assertMatches(name, actual)`: نوشتن در حالت ثبت؛ مقایسه دقیق رشته JSON (Pretty + UTF-8) در حالت اجرا.
- مورد تحت تست `InvoiceRenderer`: فقط محاسبات صحیح (intdiv برای مالیات) تا خروجی هرگز بین محیط‌ها نوسان نکند.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
// tests/testing/T23SnapshotTest.php — Snapshot / Golden Test (سند T-23)
require_once __DIR__ . '/../../scaffolds/test-runner.php';
use Pure\Testing\AssertionFailed;
use Pure\Testing\TestCase;
/** Snapshot store: ثبت و مقایسه خروجی طلایی */
final class Snapshot
{
    public function __construct(
        private readonly string $dir,
        private readonly bool $update = false,
    ) {}
    public static function fromCli(string $dir): self
    {
        $update = in_array('--update-snapshot', $GLOBALS['argv'] ?? [], true);
        return new self($dir, $update);
    }
    /** حالت ثبت: نوشتن؛ حالت اجرا: مقایسه بایت‌به‌بایت */
    public function assertMatches(string $name, mixed $actual): void
    {
        @mkdir($this->dir, 0770, true);
        $file = $this->dir . '/' . $name . '.snap.json';
        $actualJson = json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        if ($this->update || !is_file($file)) {
            file_put_contents($file, $actualJson);
            fwrite(STDERR, "snapshot '{$name}' ثبت شد؛ اجرای بعدی مقایسه می‌کند\n");
            return;
        }
        if ((string) file_get_contents($file) !== $actualJson) {
            throw new AssertionFailed("snapshot '{$name}' mismatch — با --update-snapshot به‌روزرسانی کنید");
        }
    }
}
/** مورد تحت تست: رندر فاکتور — فقط عدد صحیح تا snapshot قطعی بماند */
final class InvoiceRenderer
{
    /** @return array<string, mixed> */
    public function render(array $invoice): array
    {
        $total = 0;
        foreach ($invoice['items'] as $item) {
            $total += $item['price'] * $item['qty'];
        }
        $tax = intdiv($total * 9, 100); // مالیات ۹٪ با حساب صحیح، بدون float
        return [
            'customer' => $invoice['customer'],
            'lines'    => count($invoice['items']),
            'total'    => $total,
            'tax'      => $tax,
            'grand'    => $total + $tax,
        ];
    }
}

final class InvoiceSnapshotTest extends TestCase
{
    private Snapshot $snap;
    public function setUp(): void
    {
        $this->snap = Snapshot::fromCli(__DIR__ . '/snapshots');
    }

    public function testInvoiceOutputMatchesGoldenFile(): void
    {
        $invoice = [
            'customer' => 'شرکت نمونه',
            'items'    => [
                ['name' => 'میزبان‌یاری', 'price' => 1200000, 'qty' => 2],
                ['name' => 'دامنه', 'price' => 450000, 'qty' => 1],
            ],
        ];
        $this->snap->assertMatches('invoice-basic', (new InvoiceRenderer())->render($invoice));
    }
}
```

## 7. مثال استفاده (Usage)
فایل را در `tests/testing/` ذخیره کنید:

```bash
# اجرای اول (حالت ثبت) و اجراهای بعدی (مقایسه):
bin/php scripts/test-runner.php tests/testing
# تغییر عمدی خروجی و به‌روزرسانی فایل طلایی:
bin/php scripts/test-runner.php tests/testing --update-snapshot
```

خروجی انتظاری:

```
== InvoiceSnapshotTest
  PASS testInvoiceOutputMatchesGoldenFile
--------------------------------------------------
Tests: 1 | Passed: 1 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- هر عنصر غیرقطعی (زمان، UUID، ترتیب ناپایدار) snapshot را بین اجراها می‌شکند؛ آن‌ها را نرمال‌سازی یا حذف کنید.
- فایل طلایی باید در git ثبت شود؛ مقایسه فقط با همان انکودینگ معتبر است (Pretty/UTF-8 ثابت).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] فایل snapshot در مخزن git نگه‌داری و با دیف بازبینی می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.json-encode.php
- https://www.php.net/manual/en/function.file-put-contents.php
