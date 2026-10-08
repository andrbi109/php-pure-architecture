# Probe Log — شواهد اجرایی نقد نسخه 1.0.0 (آرتیفکت F27)

نقد کامل در [critique-v1.0.0.md](critique-v1.0.0.md) و نقشه‌ی رفع در [fixes-applied-v1.1.0.md](fixes-applied-v1.1.0.md).
این فایل خروجی probeهای اجرایی نقد را به‌صورت قابل audit آرتیفکت می‌کند (رفع F27: «Consultation Log» بدون آرتیفکت نباشد).

محیط اجرای نقد: PHP 8.4.23 استاتیک (static-php-cli gnu-bulk، 62 extension)، sandbox بدون root.

## ۱) اجرای دروازه‌های کیفیت پیش از نقد

| گام | فرمان | نتیجه مشاهده‌شده |
|---|---|---|
| Pre-Flight | `test -x bin/php` | ENV_NOT_READY (طبق انتظار) |
| نصب PHP | `bash scripts/setup-php-env.sh` | ✅ PHP 8.4.23، 62 اکستنشن، دانلود 38.9MB |
| درگاه ۱ | `bin/php scripts/verify-php-env.php` | ✅ exit 0؛ `pdo_sqlite=false`، `sqlite3=true` |
| درگاه ۲ | `bin/php tests/smoke-test.php` | ✅ 10/10 PASS (نسخه‌ی قدیمی runner — زیرپوشه‌ها نادیده می‌ماندند) |
| درگاه ۳ | `bin/php tests/security-audit.php` | ✅ 83 فایل، صفر تخلف |
| درگاه ۴ | `bin/php tests/dependency-scan.php` | ✅ 83 فایل، صفر تخلف |
| Quick Start گام ۲ README | `bash scripts/serve.sh` در ریشه | ❌ «public/index.php یافت نشد» — F24 |
| تست اسکلت (پیش‌فرض) | `bin/php scripts/test-runner.php` | ⚠️ 5/5 PASS؛ `tests/Unit/UserRepositoryTest.php` (۳ تست) هرگز اجرا نشد — F19 |
| اجرای اسکلت | `bin/php -S` + curl | ✅ `/`=200، `/nope`=404 امن، `/users`=200، `/users/42` و `POST /api/users`=503 (بدون DB) |
| بوت‌استرپ | `bootstrap-project.php --arch=mvc` | ⚠️ پروژه ساخته شد ولی `src/Controller` و ... هرگز ساخته نشدند — F2 |

## ۲) probeهای یافته‌ها (خلاصه)

| probe | یافته | نتیجه |
|---|---|---|
| `method_exists('Pure\Db\PDOFactory','mysql')` | F1 | false — API موهومی |
| `method_exists(new Validator,'rule')` / `'valid'` | F1 | false / false |
| `method_exists(Request,'query')` | F1 | false (property است) |
| probe فتال `Class "App\Models\UserStatus" not found` | F21 | تأیید — پنهان زیر graceful degradation |
| FileCache: set سه کلید + `flushPrefix("user:")` | F7 | «حذف‌شده: 0» و `user:1` موجود (انتظار: 2) |
| autowire کلاس با `string $name = "default"` | F8 | RuntimeException «cannot resolve $name» |
| declare تکراری c1/c2 (کامنت بینابینی) | F9 | اجرا می‌شود؛ با statement بینابینی فتال compile |
| QueryBuilder `where('1=1 OR 1=1', '=', 1)` | F15 | از blacklist می‌گذشت |
| `UserRepositoryTest` صریح در tests/Unit | F19 | 3 تست (2 skip با pdo_sqlite غایب) |

## ۳) اجرای پس از رفع (v1.1.0)

| درگاه | فرمان | نتیجه |
|---|---|---|
| درگاه ۲ | `bin/php tests/smoke-test.php` | ✅ 18/18 PASS — شامل ۸ regression جدید F7/F8/F13/F14/F15/F16/F17/F22 |
| درگاه ۳ | `bin/php tests/security-audit.php` | ✅ صفر تخلف + چک جدید declare تکراری |
| درگاه ۵ | `bin/php tests/docs-api-check.php` | ✅ صفر الگوی موهومی در بلوک‌های php سندها |
| درگاه ۶ | `bin/php tests/consistency-test.php` | ✅ شمارش‌های RULES ↔ واقعیت + لینک‌های INDEX |
| تست اسکلت | `bin/php scripts/test-runner.php` (بازگشتی) | ✅ 8 تست: 5 PASS + 3 SKIP (شفاف — رفع F19) |
| اجرای اسکلت | `bin/php -S` + curl | ✅ `/`=200، POST بدون توکن با session فعال=419، JSON نامعتبر=400 |
| fallback | `bash scripts/serve.sh` در ریشه | ✅ پیام fallback به اسکلت نمونه — رفع F24 |
