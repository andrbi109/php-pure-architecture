# T-31 — CI Integration

## 1. هدف (Purpose)
تبدیل سوئیت تست به «دِرِ تحویل» (Gate): هر Push باید در یک مرحله، dependency-scan، security-audit، smoke-test و Mini Test Runner را اجرا کند و فقط با exit code صفر عبور کند. اهداف فرعی: معنای دقیق exit codeها، Fail on Warning (تبدیل notice/warning به شکست) و گزارش متنی قابل آرشیو — همه بدون وابستگی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `bin/php`؛ Mini Test Runner با `Pure\Testing\TestRunner` (T-01، ADR-0009).
- سه دروازه‌ی مخزن: `tests/dependency-scan.php`، `tests/security-audit.php`، `tests/smoke-test.php` (T-35).
- سیاست exit code مخزن: `0` سبز، `1` شکست تست، `2` پیکربندی نادرست (مثل نبود پوشه).

## 3. مفهوم (Concept)
CI چیزی جز «همان دستورات محلی با همان معنا» نیست؛ پس قرارداد exit code مقدس است: هر مرحله غیرصفر ⇒ توقف خط لوله. Mini Test Runner پس از گزارش `failed === 0 ? 0 : 1` برمی‌گرداند و `scripts/test-runner.php` برای پوشه‌ی ناموجود `2` می‌دهد؛ bash با `set -euo pipefail` این‌ها را خودکار محترم می‌شمارد.
دومین اصل، Fail on Warning است: در PHP پیش‌فرض، notice/warning سبزِ دروغین می‌سازند؛ با `set_error_handler` هر warning به `ErrorException` تبدیل می‌شود تا مسیر شکست تست را طی کند. سومین اصل، گزارش است: خروجی متنی PASS/FAIL کافی است؛ فقط باید به‌عنوان artifact ذخیره شود تا شکستِ نزدیک‌شده قابل مرور باشد.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | سرعت بازخورد | اعتبار دروازه | هزینه |
|---|---|---|---|
| اجرای هر لایه جدا (Unit/Integration/Feature) — انتخاب مخزن | شکست دقیقاً لایه‌ای گزارش می‌شود | بالا | سه فراخوانی runner |
| یک `runDir` واحد روی کل tests | سریع‌تر | گزارش مبهم، لایه‌ها مخلوط | کم |
| Fail on Warning روشن | کمی کندتر | بالا؛ سبزِ دروغین ممنوع | تنظیم هندلر |
| ابزار CI کامل (PHPUnit+Junit XML) | — | بالا | وابستگی — ممنوع (ADR-0001) |
مقایسه با جایگزین: runDir واحد ساده‌تر است اما وقتی ۱۲۰ تست Unit و ۵ تست Feature با هم می‌سوزند، علت در گزارش گم می‌شود؛ اجرای لایه‌ای با پوشه‌های T-29 هم‌سو است. ماتریس کامل ابزار در `references/testing-strategy.md` آمده است.

## 5. طراحی (Design)
ترتیب مراحل (fail-fast): ۱) dependency-scan — نقض zero-dependency؟ توقف. ۲) security-audit — strict_types/توابع ممنوع/rand؟ توقف. ۳) smoke-test — سلامت scaffoldها؟ توقف. ۴) test-runner — Unit، سپس Integration، سپس Feature. ۵) آرشیو گزارش متنی در `tests/_reports/`.
در سطح PHP: `StrictErrors::install()` در ابتدای bootstrap تست و سپس اجرای runner. سیاست exit code به‌صورت تابع خالص `CiGate::exitCode()` مدل شده تا بدون subprocess تست‌پذیر باشد: پیکربندی بد (۲) بر شکست تست (۱) تقدم دارد.

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/CiGateTest.php`

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;
use Pure\Testing\TestRunner;
final class StrictErrors
{
    public static function install(): void
    { set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
        throw new ErrorException($msg, 0, $no, $file, $line); }); }
}

final class CiGate
{
    public static function exitCode(int $failed, int $misconfigured): int
    { return $misconfigured > 0 ? 2 : ($failed > 0 ? 1 : 0); }
}

final class BrokenFixture extends TestCase
{
    public function test_always_fails(): void { $this->assertTrue(false, 'شبیه‌سازی شکست برای gate'); }
}

final class CiGateTest extends TestCase
{
    public function test_exit_codes_follow_policy(): void
    {
        $this->assertSame(0, CiGate::exitCode(failed: 0, misconfigured: 0));
        $this->assertSame(1, CiGate::exitCode(failed: 3, misconfigured: 0));
        $this->assertSame(2, CiGate::exitCode(failed: 0, misconfigured: 1));
    }
    public function test_warning_is_promoted_to_failure(): void
    {
        StrictErrors::install();
        $this->assertThrows(ErrorException::class, static function (): void {
            trigger_error('deprecated usage example', E_USER_WARNING);
        }, 'Fail on Warning: warning باید مسیر شکست را طی کند');
    }
    public function test_runner_marks_broken_fixture_as_fail(): void
    {
        ob_start();
        (new TestRunner())->runClass(BrokenFixture::class);
        $out = (string) ob_get_clean();
        $this->assertStringContains('FAIL', $out);
        $this->assertStringContains('شبیه‌سازی شکست', $out);
    }
}
```
اسکریپت محلی معادل CI — `scripts/ci-local.sh`:
```bash
#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
bin/php tests/dependency-scan.php
bin/php tests/security-audit.php
bin/php tests/smoke-test.php
mkdir -p tests/_reports
for d in tests/Unit tests/Integration tests/Feature; do
  [ -d "$d" ] || continue
  bin/php scripts/test-runner.php "$d" | tee "tests/_reports/$(basename "$d").txt"
done
echo "[ci-local] همه‌ی مراحل سبز است."
```
خط لوله‌ی مفهومی — `.ci/pipeline.yaml`:
```yaml
stages: [gate, test, report]
gate:
  - bin/php tests/dependency-scan.php     # exit != 0 => توقف
  - bin/php tests/security-audit.php
  - bin/php tests/smoke-test.php
test:
  - bin/php scripts/test-runner.php tests/Unit
  - bin/php scripts/test-runner.php tests/Integration
  - bin/php scripts/test-runner.php tests/Feature
report:
  artifacts: [tests/_reports/*.txt]       # همیشه آپلود، حتی در شکست
```

## 7. مثال استفاده (Usage)
اجرا:
```
bin/php scripts/test-runner.php tests/Unit --filter=CiGateTest
```
خروجی انتظاری:
```
== CiGateTest
  PASS test_exit_codes_follow_policy
  PASS test_warning_is_promoted_to_failure
  PASS test_runner_marks_broken_fixture_as_fail
Tests: 3 | Passed: 3 | Failed: 0
```
و در دروازه: `bash scripts/ci-local.sh` باید آخرین خط `[ci-local] همه‌ی مراحل سبز است.` را چاپ کند؛ شکست هر مرحله به‌دلیل `set -e` خط‌لوله را همان‌جا با exit غیرصفر متوقف می‌کند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `StrictErrors::install()` سراسری است و تا پایان فرایند می‌ماند؛ تست‌های عمداً warning‌ساز باید خودشان بازگردانی کنند.
- Mini Test Runner خروجی JUnit XML ندارد؛ artifact متنی است — داشبوردسازی نیازمند تبدیل بیرونی (ممنوع در مخزن).
- `set -euo pipefail` مختص bash است؛ در runnerهای ویندوز از فراخوانی پله‌پله استفاده شود؛ و هرگز آستانه‌ی زمانی در دروازه قرار ندهید (T-33).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون exec/شبکه؛ گزارش‌ها محلی)
- [ ] اختصاصی: سبزِ دروغین ممنوع — هر warning در دروازه شکست است

## 10. منابع و ارجاعات (References)
- php.net — set_error_handler: https://www.php.net/manual/function.set-error-handler.php
- php.net — ErrorException: https://www.php.net/manual/class.errorexception.php
