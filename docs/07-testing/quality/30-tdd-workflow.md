# T-30 — TDD Workflow

## 1. هدف (Purpose)
نهادینه‌کردن چرخه‌ی Red–Green–Refactor در مخزن: اول تست، بعد کمترین کد سبزکننده، بعد تمیزکاری با سپر تست‌ها. نمونه‌ی کامل این سند افزودن یک Rule جدید (slug) به Validator با `RuleObject` است؛ نشان می‌دهد تست‌ها «بعد از کد» نوشته نمی‌شوند بلکه «طرح‌های رفتار» هستند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `bin/php` با `scripts/test-runner.php` (T-01، ADR-0009).
- Scaffold اعتبارسنج: `scaffolds/validator.php` و interface `Pure\Validation\RuleObject` (سند C-29) با قرارداد: `passes(field, value, data): ?string` — خطا یا null.
- عادت اجرای سریع تست: پس از هر گام کوچک، نه پس از هر روز.

## 3. مفهوم (Concept)
چرخه‌ی سه‌گانه:
1) **Red**: تستی برای رفتارِ هنوز‌موجود می‌نویسیم و می‌بینیم شکست بخورد — شکست، امضای گام است نه حادثه. اگر تست بدون اجرا سبز شد، گام را بازطراحی کنید.
2) **Green**: کمترین کد ممکن که همین تست را سبز کند؛ هوشمندی ممنوع، عمومیت‌دهی بعداً می‌آید.
3) **Refactor**: با سوئیت سبز، نام‌ها/شرط‌ها/تکرارها را تمیز کنید؛ رفتار ثابت می‌ماند چون تست‌ها سپرند.
فاصله‌ی هر گام باید دقیقه‌ای باشد؛ در این مقیاس، سوئیت همیشه تازگی دارد و هر FAIL یعنی آخرین تغییر، نه «جایی در ۳۰۰ فایل».

## 4. تحلیل گزینه‌ها (Trade-offs)
| رویکرد | سرعت رسیدن به کد | کیفیت طراحی | ریسک |
|---|---|---|---|
| TDD (این سند) | کندتر در شروع | تست‌پذیر از جنس استفاده‌ی واقعی | وسواس پوشش/تست شکننده |
| Code-First + تست بعدی | سریع‌تر | طراحی اغلب تست‌ناپذیر | حفره‌های رفتاری مرزی |
| Spike + استخراج تست | مناسب اکتشاف | پس‌گرفتن دشوار | Spike بی‌سپر رها می‌شود |
مقایسه با جایگزین: Code-First «دانش ضمنیِ نیاز» را در کد قفل می‌کند و تست بعدی اغلب کپیِ کد است نه رفتار؛ TDD ابتدا رفتار را در قالب ادعای اجراشدنی ثبت می‌کند. هزینه‌ی آن سربار اولیه است که با تشخیص سریع‌تر باگ و طراحی تمیزتر جبران می‌شود؛ برای نواحی اکتشافی، Spike کوتاه و سپس TDD ترکیب درست است.

## 5. طراحی (Design)
مراحل این نمونه روی قاعده‌ی `slug`:
| گام | اقدام | معیار اتمام |
|---|---|---|
| RED-1 | تست پذیرش slug معتبر (`my-post-12`) | FAIL: کلاس/رفتار غایب |
| GREEN-1 | کمترین regex پاس‌کننده‌ی همان تست | PASS |
| RED-2 | تست‌های مرزی: خط تیره ابتدا/انتها/تکراری، غیررشته، رشته‌ی تهی | FAILهای هدفمند |
| GREEN-2 | تکمیل regex و گارد نوع | همه PASS |
| Refactor | پیام خطای خوانا + ادغام با Validator | سبز ماندن سوئیت |
قاعده‌ی `slug`: فقط `a-z0-9` با خط تیره‌ی بینی؛ الگوی `/^[a-z0-9]+(?:-[a-z0-9]+)*$/`.

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/SlugRuleTddTest.php` (وضعیت نهایی پس از سه چرخه)

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';
require_once __DIR__ . '/../../scaffolds/validator.php';

use Pure\Testing\TestCase;
use Pure\Validation\RuleObject;

/** قاعده‌ی جدید «slug» — محصول چرخه‌های Red/Green/Refactor */
final class SlugRule implements RuleObject
{
    public function passes(string $field, mixed $value, array $data): ?string
    {
        if (!is_string($value) || $value === '') {
            return "{$field} باید رشته‌ای غیرخالی باشد";
        }
        $ok = preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) === 1;
        return $ok ? null : "{$field} قالب slug ندارد (نمونه: my-post-12)";
    }
}

final class SlugRuleTddTest extends TestCase
{
    private SlugRule $rule;
    protected function setUp(): void { $this->rule = new SlugRule(); }

    public function test_accepts_valid_slug(): void
    {
        $this->assertNull($this->rule->passes('slug', 'my-post-12', []));
        $this->assertNull($this->rule->passes('slug', 'a', []));
    }

    public function test_rejects_uppercase_and_spaces(): void
    {
        $this->assertNotNull($this->rule->passes('slug', 'My Post', []));
        $this->assertNotNull($this->rule->passes('slug', 'hello world', []));
    }

    public function test_rejects_edge_dashes(): void
    {
        $this->assertNotNull($this->rule->passes('slug', '-x', []));
        $this->assertNotNull($this->rule->passes('slug', 'x-', []));
        $this->assertNotNull($this->rule->passes('slug', 'a--b', []));
    }

    public function test_rejects_non_string_and_empty(): void
    {
        $this->assertNotNull($this->rule->passes('slug', 42, []));
        $this->assertNotNull($this->rule->passes('slug', '', []));
    }

    public function test_error_message_mentions_field(): void
    {
        $err = (string) $this->rule->passes('slug', 'BAD SLUG', ['slug' => 'BAD SLUG']);
        $this->assertStringContains('slug', $err);
    }
}
```

## 7. مثال استفاده (Usage)
اجرا:
```
bin/php scripts/test-runner.php tests/Unit --filter=SlugRuleTddTest
```
خروجی انتظاری (وضعیت Green):
```
== SlugRuleTddTest
  PASS test_accepts_valid_slug
  PASS test_rejects_uppercase_and_spaces
  PASS test_rejects_edge_dashes
  PASS test_rejects_non_string_and_empty
  PASS test_error_message_mentions_field
Tests: 5 | Passed: 5 | Failed: 0
```
وضعیت Red هم شکل مشخص دارد: پیش از پیاده‌سازی، runner خط «Class "SlugRule" not found» یا FAIL ادعاها را چاپ و exit code را ۱ می‌کند — همین خروجی گام RED-1 است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- TDD برای کد اکتشافی/سpike، UI و اسکریپت‌های یک‌بارمصرف، سربار بی‌مورد است؛ قاعده‌ی مطلق نکنید.
- تست‌نویسی پس از کد اغلب «تست هم‌سو با کد» تولید می‌کند و باگ‌های مفهومی را می‌پوشاند.
- چرخه‌ی طولانی (>۱۵ دقیقه بدون اجرای تست) یعنی گام‌ها بزرگ‌اند؛ بشکنید.
- ادغام با Validator اصلی از طریق RuleObject است؛ قاعده‌ی `unique` الگوی DB-محور است و خارج از دامنه‌ی این تست.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (regex بدون بازگشت مهلک، گارد نوع ورودی)
- [ ] اختصاصی: هیچ رفتار جدیدی بدون یک RED ثبت‌شده ادغام نشود

## 10. منابع و ارجاعات (References)
- php.net — preg_match: https://www.php.net/manual/function.preg-match.php
- php.net — Interfaces: https://www.php.net/manual/language.oop5.interfaces.php
- php.net — match expression: https://www.php.net/manual/control-structures.match.php
