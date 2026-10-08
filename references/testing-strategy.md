# راهنمای ارجاعی استراتژی تست

سند ارجاعی کوتاه برای «چه چیزی را چگونه تست کنیم». سند کامل سیاست در `docs/07-testing/` (T-25 تا T-35) است؛ اینجا فقط نقشه‌ی سریع.

## هرم تست

شکل هدف توزیع ادعاها در مخزن:

| لایه | سهم هدف | دامنه | سرعت | محل اجرا |
|---|---|---|---|---|
| Unit | ~۷۰٪ | یک کلاس/تابع خالص، بدون I/O | میلی‌ثانیه | `tests/Unit` |
| Integration | ~۲۰٪ | تعامل دو ماژول واقعی (Validator+Repo، Cache+Filesystem) | ثانیه‌ای | `tests/Integration` |
| Feature | ~۱۰٪ | سناریوی کاربر از Front Controller تا Response | چند ثانیه | `tests/Feature` |
| E2E/دستی | کمینه | مرورگر واقعی، فقط برای نسخه‌های اصلی | دقیقه‌ای | خارج از سوئیت |

قاعده‌ی هرم: هرچه بالاتر، کمتر — تست‌های پرهزینه را در Feature متمرکز نکنید؛ رفتار جزئی در Unit بسته می‌شود (T-29). کشف runner غیربازگشتی است، پس هر لایه مستقیم با `runDir` اجرا می‌شود.

## جدول ابزار مخزن

| ابزار | مسیر | نقش | سند مرجع |
|---|---|---|---|
| Mini Test Runner | `scripts/test-runner.php` (+ `scaffolds/test-runner.php`) | کشف `*Test.php`، اجرای `test*`، گزارش PASS/FAIL، exit code | T-01/T-02، ADR-0009 |
| Smoke Test | `tests/smoke-test.php` | سلامت scaffoldها در ۱۰ بخش | T-35 |
| Security Audit | `tests/security-audit.php` | پویش ایستا: strict_types، توابع ممنوع، rand ناامن، unserialize | T-35، T-32 |
| Dependency Scan | `tests/dependency-scan.php` → `scripts/scan-dependencies.php` | تضمین zero-dependency | T-35 |
| Mutator دستی | الگوی `docs/07-testing/advanced/25-mutation-testing.md` | سنجش کیفیت تست‌ها (Mutation Score) | T-25 |
| Contract Suite | الگوی `docs/07-testing/advanced/26-contract-testing.md` | تست مشترک همه‌ی پیاده‌سازی‌های یک interface | T-26 |
| Fuzzer سبک | الگوی `docs/07-testing/advanced/27-fuzz-testing.md` | ورودی خصمانه + بودجه‌ی زمانی | T-27 |
| Coverage دستی | Xdebug فقط در Development | نقشه‌ی نواحی تست‌نشده | T-28 |
| درِ CI | الگوی `scripts/ci-local.sh` (T-31) | ترتیب دروازه‌ها + fail-fast | T-31، T-35 |

## پنج قاعده

1. هر باگ رفع‌شده، یک تست دائمی `test_issue_<id>_*` دارد و هرگز بی‌مجوز حذف نمی‌شود (T-34).
2. هر interface عمومی، یک سوئیت قرارداد مشترک دارد؛ پیاده‌سازی جدید فقط با پاس‌کردن آن ادغام می‌شود (T-26).
3. چهار دفاع امنیتی CSRF/IDOR/RateLimit/InputValidation ادعای اجراشدنی دارند؛ امنیت بدون تست ادعا نیست (T-32).
4. درِ تحویل به‌ترتیب dependency-scan → security-audit → smoke-test → test-runner اجرا می‌شود و فقط exit code صفر عبور است؛ warning هم شکست است (T-31، T-35).
5. Coverage هدف نیست بلکه نقشه است؛ کیفیت ادعاها با Mutation و مرور سنجیده می‌شود، نه با درصد (T-25، T-28).

## دستورات کلیدی

```
bin/php scripts/test-runner.php tests/Unit                # سوئیت واحد
bin/php scripts/test-runner.php tests/Unit --filter=Name  # اجرای انتخابی
bin/php tests/dependency-scan.php                         # دروازه‌ی وابستگی
bin/php tests/security-audit.php                          # دروازه‌ی امنیت
bin/php tests/smoke-test.php                              # دروازه‌ی سلامت
```

## ارجاعات

- `docs/07-testing/advanced/25-mutation-testing.md` (T-25)
- `docs/07-testing/advanced/26-contract-testing.md` (T-26)
- `docs/07-testing/advanced/27-fuzz-testing.md` (T-27)
- `docs/07-testing/quality/28-coverage.md` (T-28)
- `docs/07-testing/quality/29-test-organization.md` (T-29)
- `docs/07-testing/quality/30-tdd-workflow.md` (T-30)
- `docs/07-testing/quality/31-ci-integration.md` (T-31)
- `docs/07-testing/special/32-security-testing.md` (T-32)
- `docs/07-testing/special/33-performance-testing.md` (T-33)
- `docs/07-testing/special/34-regression-test.md` (T-34)
- `docs/07-testing/special/35-smoke-and-audit.md` (T-35)
- `ADR/ADR-0009-mini-test-runner.md`، `ADR/ADR-0001-zero-dependency-policy.md`
- php.net — PHP CLI: https://www.php.net/manual/features.commandline.php
