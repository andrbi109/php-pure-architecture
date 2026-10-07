# T-29 — Test Organization

## 1. هدف (Purpose)
قواعد یکنواخت ساختار پوشه‌ها، نام‌گذاری و گروه‌بندی تست‌ها تا هر تست در چند ثانیه «پیدا، اجرا و فیلتر» شود. مخزن فقط یک runner ساده دارد که `tests/*Test.php` را در یک سطح می‌گردد؛ پس نظم پوشه و نام‌ها مستقیماً به قابلیت اجرا وصل است، نه صرفاً زیبایی‌شناسی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با Attributes و `bin/php` + `scripts/test-runner.php` (T-01، ADR-0009).
- الزامات runner: نام فایل `*Test.php`، کلاس تمام‌شده با `Test`، متدهای `test*`، کشف غیربازگشتی (یک سطح)؛ و آشنایی با Reflection API.

## 3. مفهوم (Concept)
سه لایه‌ی تست با سه پوشه جدا می‌شوند تا زمان اجرا و دامنه‌ی شکست قابل تفسیر بماند:
- `tests/Unit` — کلاس‌های خالص، بدون I/O، میلی‌ثانیه‌ای؛ اکثریت سوئیت.
- `tests/Integration` — تعامل دو ماژول واقعی (Validator+Repo، Cache+Filesystem)؛ چند ثانیه — و `tests/Feature` — سناریوی کاربر از Front Controller تا Response؛ کندتر و کم‌تعداد.
نام‌گذاری: فایل `ValidatorTest.php` ⇔ کلاس `ValidatorTest` ⇔ متد `test_rejects_invalid_email` (جمله‌ی رفتاری، snake_case). گروه‌بندی با Attribute سفارشی `#[Group(...)]` روی کلاس/متد و استخراج با Reflection انجام می‌شود؛ runner فعلی فقط `--filter` روی نام فایل دارد، پس گروه‌ها ابزار انتخاب آگاهانه‌ی ما هستند (مثلاً ساخت لیست اجرا در درِ CI).

## 4. تحلیل گزینه‌ها (Trade-offs)
| رویکرد ساختار | یافتن تست | اجرای انتخابی | ریسک |
|---|---|---|---|
| بر اساس نوع تست (Unit/Integration/Feature) — انتخاب مخزن | آسان؛ هر پوشه یک سطح سرعت | `runDir` هر پوشه جدا | تست‌های یک فیچر پخش می‌شوند |
| بر اساس فیچر (Users/Orders/…) | ماژول‌محور | نیاز به فیلتر داخلی | کشف غیربازگشتی را دور می‌زند |
| فقط integration با پیاده‌سازی واقعی | متوسط | غیرمستقیم | کشف خطا دیر و پرهزینه |
| جایگزین ابزاری (PHPUnit+Groups) | عالی | عالی | وابستگی خارجی — ممنوع (ADR-0001) |
مقایسه: ساختار نوع‌محور دقیقاً با سقف runner سازگار است (`bin/php scripts/test-runner.php tests/Unit`) و زمان‌بندی CI را لایه‌لایه ممکن می‌کند؛ هزینه‌ی آن پخش‌شدن فیچرهاست که با نام‌گذاری رفتاری و Attribute جبران می‌شود.

## 5. طراحی (Design)
ساختار هدف:
```
tests/
  Unit/           ValidatorTest.php  CacheStoreContractTest.php
  Integration/    ValidatorRepoTest.php
  Feature/        RegisterFlowTest.php
  smoke-test.php  security-audit.php  dependency-scan.php   (دروازه‌ها)
```
قواعد نام‌گذاری:
| عنصر | قاعده | مثال |
|---|---|---|
| فایل/کلاس | `*Test.php` / `*Test` | `RateLimiterTest.php` |
| متد | `test_` + رفتار قابل‌خواندن | `test_blocks_fourth_attempt` |
| Regression | `test_issue_<id>_*` | `test_issue_42_tax_rounding` (T-34) |
| گروه کلاس/متد | `#[Group('db','slow')]` | روی کلاس یا متد |
Attribute `Group` با `string ...$names` هر دو شکل `#[Group('slow')]` و `#[Group('fast','export')]` را معتبر می‌کند؛ کلاس نمونه عمداً بدون پسوند `Test` نام‌گذاری شده تا runner آن را اجرا نکند.

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/GroupFilterTest.php`

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';

use Pure\Testing\TestCase;
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class Group
{
    public readonly array $names;
    public function __construct(string ...$names) { $this->names = $names; }
}
final class GroupFilter
{
    /** @return string[] متدهای test* حامل گروه مشخص (گروه کلاس + گروه متد) */
    public static function methods(string $class, string $group): array
    {
        $ref = new \ReflectionClass($class);
        $classGroups = self::groupsOf($ref->getAttributes(Group::class));
        $out = [];
        foreach ($ref->getMethods() as $m) {
            if (!str_starts_with($m->getName(), 'test')) { continue; }
            $methodGroups = self::groupsOf($m->getAttributes(Group::class));
            if (in_array($group, array_merge($classGroups, $methodGroups), true)) {
                $out[] = $m->getName();
            }
        }
        return $out;
    }
    private static function groupsOf(array $attrs): array
    { return $attrs === [] ? [] : $attrs[0]->newInstance()->names; }
}

#[Group('db')]
final class ReportFlowSample extends TestCase
{
    #[Group('slow', 'export')]
    public function test_export_large_report(): void {}
    #[Group('fast')]
    public function test_calc_report_total(): void {}
}
final class GroupFilterTest extends TestCase
{
    public function test_class_level_group_applies_to_all_methods(): void
    {
        $this->assertContains('test_calc_report_total', GroupFilter::methods(ReportFlowSample::class, 'db'));
    }
    public function test_method_level_groups_are_selectable(): void
    {
        $this->assertSame(['test_export_large_report'], GroupFilter::methods(ReportFlowSample::class, 'slow'));
        $this->assertSame(['test_export_large_report'], GroupFilter::methods(ReportFlowSample::class, 'export'));
        $this->assertSame(['test_calc_report_total'], GroupFilter::methods(ReportFlowSample::class, 'fast'));
    }
    public function test_unknown_group_matches_nothing(): void
    {
        $this->assertSame([], GroupFilter::methods(ReportFlowSample::class, 'nonexistent'));
    }
}
```

## 7. مثال استفاده (Usage)
اجرا:
```
bin/php scripts/test-runner.php tests/Unit --filter=GroupFilterTest
```
خروجی انتظاری:
```
== GroupFilterTest
  PASS test_class_level_group_applies_to_all_methods
  PASS test_method_level_groups_are_selectable
  PASS test_unknown_group_matches_nothing
Tests: 3 | Passed: 3 | Failed: 0
```
اجرای لایه‌ای در CI (سازگار با کشف غیربازگشتی):
```
bin/php scripts/test-runner.php tests/Unit && \
bin/php scripts/test-runner.php tests/Integration && \
bin/php scripts/test-runner.php tests/Feature
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- runner گروه را مستقیماً نمی‌فهمد؛ انتخاب گروهی فعلاً با `--filter` روی نام فایل یا ساخت لیست با `GroupFilter` انجام می‌شود.
- کلاس نمونه با پسوند `Test` در همین فایل هرگز تعریف نشود؛ وگرنه runner اجرایش می‌کند.
- کشف غیربازگشتی است: فایل در زیرپوشه‌ی نادرست یعنی «تست گمشده‌ی خاموش»؛ و یک تست نباید در دو لایه تکرار شود — هم‌پوشانی Unit/Integration یعنی مرز abstraction اشتباه است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون I/O خارجی در این لایه‌ی ساختاری)
- [ ] اختصاصی: هر فایل تست در پوشه‌ی هم‌سطح با سرعت اجرایش قرار گیرد (Unit/Integration/Feature)

## 10. منابع و ارجاعات (References)
- php.net — Attributes: https://www.php.net/manual/language.attributes.php
- php.net — ReflectionClass: https://www.php.net/manual/class.reflectionclass.php
