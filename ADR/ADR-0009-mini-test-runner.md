# ADR-0009 — Mini Test Runner خودکفا به‌جای PHPUnit

> Date: 2026-10-07 | Status: Accepted | Council: شورای کیفیت

## Context (زمینه)
PHPUnit — استاندارد de-facto تست PHP — یک وابستگی Composer است و ADR-0001 هر وابستگی بیرونی را ممنوع می‌کند؛ نصب PHPUnit (خودش + وابستگی‌هایش) در sandbox بدون Composer عملاً ناممکن است و اگر هم با کپی دستی انجام شود، مخزن چند صد فایل vendored می‌گرفت. بدون تست خودکار، مخزن «داربست قابل اعتماد» نیست: هر تغییر در scaffolds/skeleton باید با اجرای سریع تأیید شود. به یک runner سبک، خودکفا و قابل کپی در هر پروژه نیاز است که TestCase، assertionها و گزارش قبول/رد را در یک فایل PHP فراهم کند و با `bin/php scripts/test-runner.php` اجرا شود.

## Decision Drivers (عوامل تصمیم)
- ممنوعیت Composer/Packagist — PHPUnit قابل نصب نیست (ADR-0001).
- اجرای تست باید با یک فرمان و بدون هیچ وابستگی ممکن باشد.
- assertionهای رایج: برابری، true/false، exception، مقایسه‌ی آرایه.
- گزارش متنی روشن (نام تست، وضعیت، خطا) و کد خروج برای CI/اسکریپت.
- کپی‌پذیری: runner باید در هر پروژه‌ی مشتق مستقیم استفاده شود.
- اجرای تست‌های audit مخزن (security/dependency) با همان runner.
- عادت‌های ذهنی PHPUnit باید تا حد ممکن حفظ شود (نام متدها/Assertionها).
- خروجی قابل تجزیه (شمار قبول/رد + کد خروج) برای اسکریپت‌های CI.
- فیلتر اجرا (فقط یک کلاس/تست) برای چرخه‌ی دیباگ سریع.

## Considered Options (گزینه‌ها)
| گزینه | مزیت | عیب |
|---|---|---|
| PHPUnit با vendoring دستی | API کامل و آشنا | صدها فایل vendored؛ نقض ADR-0001؛ به‌روزرسانی دستی |
| تست‌های plain PHP بدون runner | صفر زیرساخت | بدون گزارش/خروج منظم؛ بدون شمارش شکست‌ها |
| Mini Test Runner خودکفا | یک فایل؛ assertionهای آشنا؛ خروجی منظم | قابلیت‌های PHPUnit (mock/dataProvider) ندارند |
| runner شخصی per-project بدون کد مشترک | آزادی کامل | ناسازگاری گزارش‌ها؛ نگهداشت چند runner |

## Decision (تصمیم)
تست همه‌ی پروژه‌های مخزن با Mini Test Runner خودکفا اجرا می‌شود (`scaffolds/test-runner.php`، کپی هر پروژه در `scripts/test-runner.php`): کلاس پایه‌ی `TestCase` با متدهای `assertTrue/assertFalse/assertSame/assertEquals/assertThrows/…`، متدهای تست با پیشوند `test*` کشف می‌شوند، هر تست در try/catch اجرا و گزارش متنی (تعداد قبول/رد + جزئیات خطا) چاپ می‌شود؛ کد خروج غیرصفر در وجود شکست برای اسکریپت‌ها. تست‌های مخزن در `tests/` و تست‌های اسکلت در `examples/skeleton-project/tests/` با همین runner سبز نگه داشته می‌شوند. PHPUnit فقط به‌عنوان «مرجع مفهومی» مانند PSR تلقی می‌شود.

اهمیت این تصمیم در جریان کاری مخزن دیده می‌شود: سه audit خودکار (`tests/dependency-scan.php`، `tests/security-audit.php`، `tests/smoke-test.php`) و تست‌های اسکلت همه با همین runner اجرا می‌شوند؛ «سبز بودن تست‌ها» سیگنال مکانیکی اعتبار هر تغییر در مخزن است — اگر runner وابسته‌داشت، این سیگنال هم شکننده می‌شد.

## Rationale (دلیل)
قیمت واقعی PHPUnit در این محیط فقط دانلود نیست: وابستگی حل‌شده‌ی نسخه‌ها، vendor/ و ریسک شکست در هر نشست تازه — در برابر نیاز اصلی که «تأیید سریع صحت» است نه «تمام امکانات آزمون». runner تک‌فایلی این نیاز را با هزینه‌ی نگهداشت نزدیک صفر می‌پردازد و چون خودش کد مخزن است، با همان قواعد audit می‌شود. حفظ نام‌گذاری آشنا (test*، assertSame و…) هزینه‌ی ذهنی مهاجرت را نزدیک صفر می‌کند؛ اگر روزی پروژه‌ای از sandbox خارج شد و Composer داشت، مهاجرت به PHPUnit مکانیکی است.

## Consequences (پیامدها)
**مثبت:**
- `bin/php scripts/test-runner.php` در هر نشست بدون نصب کار می‌کند.
- runner خودش subject of audit است: خوانا، کوچک، بدون وابستگی.
- کد خروج مناسب برای اسکریپت‌ها و بازبینی ایجنت‌ها.
- auditهای مخزن (سکیوریتی/وابستگی) در هر تغییر سریع قابل اجرا‌اند.
- گزارش متنی روشن: نام تست + پیام خطا با محل دقیق assertion.
**منفی:**
- بدون mock builder/dataProvider/setup تزریقی؛ تست‌های پیچیده دستی‌تر نوشته می‌شوند.
- رفتار جزئی با PHPUnit متفاوت است (مثلاً strict بودن assertSame).
- تست‌های دیتا-محور باید با حلقه‌ی دستی نوشته شوند (بدون dataProvider).
**خنثی:**
- تست‌های integration با همین runner + سرور توسعه اجرا می‌شوند.
- امکان افزودن assertionهای اختصاصی پروژه به‌سادگی در TestCase ممکن است.

## Compliance (پیوند)
- پیاده‌سازی: `scaffolds/test-runner.php` و `scripts/test-runner.php`.
- تست‌های مخزن: `tests/smoke-test.php` و `tests/security-audit.php`؛ نمونه‌ی پروژه: `examples/skeleton-project/tests/` و `scripts/test-runner.php` اسکلت.
- سند: `docs/06-testing/` (T-01) در صورت وجود و `AGENTS.md` (قاعده اجرای تست).
- تصمیم‌های وابسته: ADR-0001 (صفر وابستگی) و ADR-0002 (فراخوانی با bin/php).
- قواعد اجرای تست در هر نشست: `docs/00-overview/environment-setup.md` (گام ۴).
- نمونه‌ی تست اسکلت: `examples/skeleton-project/tests/Unit/UserRepositoryTest.php`.
