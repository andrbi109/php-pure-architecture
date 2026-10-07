# T-35 — Smoke Test و Security Audit

## 1. هدف (Purpose)
معرفی عملی سه اسکریپت دروازه‌ی مخزن — `tests/smoke-test.php`، `tests/security-audit.php`، `tests/dependency-scan.php` — توضیح کاری هرکدام، نحوه‌ی اجرا و ادغامشان در درِ تحویل (Delivery Gate). این سه، «حلقه‌ی آخر» سوئیت‌اند: قبل از هر اجرای تست واحد، سلامت محیط، بهداشت امنیتی کد و پاکی وابستگی را تضمین می‌کنند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `bin/php` (ADR-0002)؛ اجرا از ریشه‌ی مخزن.
- سندهای مرتبط: ADR-0001 (zero-dependency)، ADR-0006 (strict_types)، T-31 (CI Integration)، T-01/T-02 (Mini Test Runner).
- هیچ نصب یا تنظیمی لازم نیست؛ سه اسکریپت خودکفا و بدون وابستگی‌اند.

## 3. مفهوم (Concept)
سه دروازه، سه لایه‌ی دفاع مستقل:
- **Smoke Test** (`tests/smoke-test.php`): تست دود — «آیا مخزن اصلاً روشن می‌شود؟» ده بخش سلامت با توابع کمکی `section()/expect()`: Autoloader، Router (match/params/reverse)، Request/Response، Middleware Pipeline، Container+Validator+Config، QueryBuilder، Crypto (sodium)، Cache+Logger، RateLimiter و حتی خودِ TestRunner. هر بخش PASS/FAIL چاپ می‌کند و exit code غیرصفر یعنی مخزن ناسالم است.
- **Security Audit** (`tests/security-audit.php`): پویش ایستا با `token_get_all` (نه regex خام، تا داخل رشته‌ها و کامنت‌ها فریب نخورد): (۱) `declare(strict_types=1)` در همه‌ی فایل‌های PHP، (۲) توابع ممنوع `eval/exec/shell_exec/system/passthru/proc_open/popen`، (۳) randomness ناامن `rand/mt_rand/srand` (باید `random_bytes/random_int` باشد)، (۴) هشدار `unserialize` روی داده‌ی کاربر. هر تخلف ثبت و exit غیرصفر می‌شود.
- **Dependency Scan** (`tests/dependency-scan.php`): نقطه‌ی ورود به `scripts/scan-dependencies.php` — تضمین نبود `composer.json`/`vendor/`/`package.json`/namespace خارجی در کل مخزن؛ قلب ADR-0001 در قالب یک تست.

## 4. تحلیل گزینه‌ها (Trade-offs)
| دروازه | سرعت | آنچه می‌گیرد | آنچه نمی‌گیرد |
|---|---|---|---|
| Smoke Test | ثانیه‌ای | خرابی ساختاری/سcaffold شکسته | رفتارهای جزئی و باگ‌های منطقی |
| Security Audit | ثانیه‌ای | الگوهای خطرناک کد | منطق مجوزدهی و باگ‌های درون‌منطقی |
| Dependency Scan | ثانیه‌ای | هر نشست وابستگی | کیفیت/امنیت وابستگی (که وجود ندارد!) |
| اجرای کامل سوئیت (T-29 لایه‌ها) | ده‌ثانیه‌ای | رفتار دقیق | سرعت |
مقایسه با جایگزین: می‌شد هر سه در یک runner ادغام شوند؛ اما جداسازی، پیام شکست را دقیق می‌کند («اسکن وابستگی قرمز شد» بدون ابهام) و امکان اجرای مستقل هر دروازه در pre-commit/CI را می‌دهد. هزینه‌اش سه فایل ورودی سبک است که T-35 با تست نگهبان، از غیبت‌شدن محافظت می‌کند.

## 5. طراحی (Design)
ترتیب اجرا در دروازه (fail-fast، هر مرحله exit 0 لازم):
```
۱) bin/php tests/dependency-scan.php    — پاکی وابستگی (سریع‌ترین، بنیادی‌ترین)
۲) bin/php tests/security-audit.php     — بهداشت امنیتی ایستا
۳) bin/php tests/smoke-test.php         — سلامت زمان اجرا
۴) bin/php scripts/test-runner.php tests/Unit ... — سوئیت کامل (T-31)
```
تست نگهبان `DeliveryGateTest` قرارداد سه اسکریپت را می‌بندد: موجود بودن، strict بودن، قابل پارس بودن با `token_get_all` و مارکرهای قراردادی (`[smoke]`، لیست `BANNED`، ارجاع به `scan-dependencies.php`) — بدون اجرای اسکریپت‌ها (اجرایشان مسئول دروازه‌ی واقعی است، نه سوئیت واحد).

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/DeliveryGateTest.php`

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;

/** نگهبان درِ تحویل: سه اسکریپت دروازه موجود، سالم و مطابق قرارداد باشند */
final class DeliveryGateTest extends TestCase
{
    private const SCRIPTS = [
        'smoke' => __DIR__ . '/../../tests/smoke-test.php',
        'audit' => __DIR__ . '/../../tests/security-audit.php',
        'scan' => __DIR__ . '/../../tests/dependency-scan.php',
    ];

    public function test_gate_scripts_exist_and_are_strict(): void
    {
        foreach (self::SCRIPTS as $name => $path) {
            $this->assertTrue(is_file($path), "اسکریپت دروازه «{$name}» غایب است");
            $head = (string) substr((string) file_get_contents($path), 0, 512);
            $this->assertStringContains('declare(strict_types=1)', $head,
                "«{$name}» باید strict_types داشته باشد (ADR-0006)");
        }
    }

    public function test_gate_scripts_are_parseable_php(): void
    {
        foreach (self::SCRIPTS as $name => $path) {
            $tokens = token_get_all((string) file_get_contents($path));
            $this->assertTrue(count($tokens) > 10, "«{$name}» باید توکن‌های قابل پارس داشته باشد");
        }
    }

    public function test_gate_contract_markers_are_intact(): void
    {
        $smoke = (string) file_get_contents(self::SCRIPTS['smoke']);
        $this->assertStringContains('[smoke]', $smoke, 'برچسب خروجی smoke-test');
        $audit = (string) file_get_contents(self::SCRIPTS['audit']);
        $this->assertStringContains('BANNED', $audit, 'لیست توابع ممنوع audit');
        $scan = (string) file_get_contents(self::SCRIPTS['scan']);
        $this->assertStringContains('scan-dependencies.php', $scan, 'نقطه‌ی ورود واقعی اسکن');
    }
}
```
مثال ادغام در pre-commit (سبک‌ترین شکل دروازه):
```bash
bin/php tests/dependency-scan.php && bin/php tests/security-audit.php \
  && bin/php tests/smoke-test.php && bin/php scripts/test-runner.php tests/Unit
```

## 7. مثال استفاده (Usage)
اجرا و خروجی انتظاری (از ریشه‌ی مخزن):
```
$ bin/php tests/dependency-scan.php
[dependency-scan] اجرای اسکن از scripts/scan-dependencies.php ...
... (گزارش اسکن؛ exit 0 یعنی هیچ وابستگی خارجی نیست)

$ bin/php tests/security-audit.php
... (فهرست تخلف‌ها؛ خروجی خالی و exit 0 یعنی مخزن بهداشتی است)

$ bin/php tests/smoke-test.php
[smoke] PHP 8.x (cli)
  PASS  Autoloader::register + بارگذاری کلاس Pure
  PASS  Router: match + params + reverse url
  ... (۱۰ بخش) ...
```
و سوئیت نگهبان:
```
$ bin/php scripts/test-runner.php tests/Unit --filter=DeliveryGateTest
== DeliveryGateTest
  PASS test_gate_scripts_exist_and_are_strict
  PASS test_gate_scripts_are_parseable_php
  PASS test_gate_contract_markers_are_intact
Tests: 3 | Passed: 3 | Failed: 0
```
هر دستور دروازه غیرصفر = توقف تحویل؛ جزئیات خط لوله کامل در T-31 (`scripts/ci-local.sh`).

## 8. محدودیت‌ها و هشدارها (Limitations)
- Audit ایستا «الگو» می‌بیند نه «رفتار»؛ منطق مجوز و CSRF را فقط تست‌های سناریو (T-32) می‌بندند.
- نگهبانِ این سند اسکریپت‌ها را «اجرا» نمی‌کند (خودش باید سریع و بدون side-effect بماند)؛ اجرا فقط در دروازه‌ی واقعی.
- Smoke Test به scaffoldها وابسته است؛ تغییر نام فایل‌های scaffold باید هم‌زمان آن را به‌روز کند — تست نگهبان مارکرها این را گوشزد می‌کند.
- Dependency Scan به مسیر نسبی ریشه وابسته است؛ از ریشه‌ی مخزن اجرا شود، نه از پوشه‌های دیگر.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (پویش فقط‌خواندنی؛ بدون اجرای کد متفرقه)
- [ ] اختصاصی: هیچ دروازه‌ای از درِ تحویل حذف یا غیرفعال نمی‌شود — حذف یعنی شکست CI

## 10. منابع و ارجاعات (References)
- php.net — token_get_all: https://www.php.net/manual/function.token-get-all.php
- php.net — RecursiveDirectoryIterator: https://www.php.net/manual/class.recursivedirectoryiterator.php
- php.net — EXIT_STATUS (کدهای خروج CLI): https://www.php.net/manual/features.commandline.php
