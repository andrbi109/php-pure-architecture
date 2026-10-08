# COMPLIANCE — جدول سازگاری صفر وابستگی (Zero Dependency Compliance)

منبع حقیقت شمارش‌ها: `RULES.json`. نتایج زیر از اجرای واقعی ابزارهای اعتبارسنجی مخزن روی PHP 8.4.23 (باینری استاتیک static-php-cli، گام ۱ سند محیط) به‌دست آمده است و پس از رفع نقد عمیق v1.1.0 به‌روزرسانی شده است (reviews/fixes-applied-v1.2.0.md).

## ۱. شمارش‌های مخزن (تولید مکانیکی از محتوا)
| دسته | الزام (REQUIRED TOPICS) | واقعی | وضعیت |
|---|---|---|---|
| معماری‌ها (docs/01) | ≥۱۶ | ۱۶ + README کاتالوگ = **۱۷** | ✅ |
| ویژگی‌های PHP 8.x (docs/02) | پوشش ۸.۰ تا ۸.۴ | **۳** | ✅ |
| ساختار پروژه (docs/03) | پوشش کامل | **۳** | ✅ |
| کامپوننت‌های هسته (docs/04) | ≥۶۶ | **۶۶** | ✅ |
| امنیت (docs/05) | ≥۵۲ | **۵۲** | ✅ |
| عملکرد (docs/06) | ≥۳۹ | **۳۹** | ✅ |
| تست (docs/07) | ≥۳۵ | **۳۵** | ✅ |
| دیپلوی (docs/08) | ≥۳۵ | **۳۵** | ✅ |
| الگوها (docs/09) | کاتالوگ | **۲** | ✅ |
| نمای کلی (docs/00) | research + environment | **۲** | ✅ |
| Recipes (docs/10) | ≥۴۹ | **۴۹** | ✅ |
| ADR (قالب MADR) | ≥۱۰ | **۱۲** | ✅ |
| references/ | ۷ فایل | **۷** | ✅ |
| scaffolds/ (PHP خودکفا) | پوشش کامپوننت‌ها | **۴۲** | ✅ |
| scripts/ (محیط+ابزار) | ۱۳ فایل | **۱۳** | ✅ |
| templates/ | ۵ فایل | **۵** | ✅ |
| tests/ مخزن | ۷ درگاه (۶ فایل php در tests/ + verify-php-env در scripts/) | **۶+۱** | ✅ |
| reviews/ | آرتیفکت نقد و probeها | **۵** | ✅ |
| **جمع اسناد** (docs+ADR+references) | — | **۳۲۲** | ✅ |

## ۲. جدول Zero Dependency Compliance
| قاعده | سیاست (RULES.json) | وضعیت مخزن | ابزار راستی‌آزمایی |
|---|---|---|---|
| Composer / Packagist | ممنوع در کل چرخه‌ی حیات | ✅ صفر composer.json / composer.lock | `bin/php scripts/scan-dependencies.php` |
| npm / yarn / node_modules | ممنوع | ✅ صفر package.json / node_modules | همان |
| vendor/ | ممنوع | ✅ صفر پوشه vendor | همان |
| namespace خارجی در use | فقط Pure\، App\، Tests\ | ✅ صفر تخلف | همان |
| require/include خارج از پروژه | ممنوع | ✅ صفر تخلف | همان |
| ارجاع به vendor/autoload.php | ممنوع | ✅ صفر (به‌جز رشته‌ی تشخیصی در خود اسکنر) | همان |
| توابع ممنوع (eval/exec/shell_exec/system/passthru/proc_open/popen) | ممنوع در کد تولیدی | ✅ صفر فراخوانی (متد SQLite3::exec و تعریف LazyPDO::exec مجاز — دیتابیس، نه شل) | `bin/php tests/security-audit.php` |
| declare(strict_types=1) | در همه‌ی فایل‌های PHP — و فقط یک‌بار در هر فایل (چک duplicate) | ✅ صفر تکرار، صفر غیبت | همان |
| rand/mt_rand | ممنوع (random_bytes/random_int) | ✅ صفر | همان |
| unserialize روی ورودی | ممنوع | ✅ صفر | همان |
| Composer install/require/update در کد | ممنوع | ✅ صفر | همان |

## ۳. نتایج اعتبارسنجی اجرایی (PHP 8.4.23 static، 62 extension)
| درِ کیفیت | فرمان | نتیجه |
|---|---|---|
| نسخه و اکستنشن‌ها | `bin/php scripts/verify-php-env.php` | ✅ php_ok=true، بدون ext مفقود؛ `pdo_sqlite=false`، `sqlite3=true` (مطابق سند C-12) |
| تست دود مخزن | `bin/php tests/smoke-test.php` | ✅ 26/26 PASS (+ ۹ regression جدید نقد N1 تا N9 شامل probe رفتاری Unix socket) |
| امنیت‌سنجی | `bin/php tests/security-audit.php` | ✅ صفر تخلف (+ چک declare تکراری) |
| اسکن وابستگی | `bin/php tests/dependency-scan.php` | ✅ صفر تخلف |
| مهار توهم API | `bin/php tests/docs-api-check.php` | ✅ صفر تخلف: blocklist ۹ الگو + whitelist بازتابی روی ۱۶۲ فراخوانی `Pure\...` در ۶۷۸ بلوک php سندها (درگاه ۵ — رفع F1/F20/N7) |
| سازگاری مخزن | `bin/php tests/consistency-test.php` | ✅ شمارش‌های RULES ↔ واقعیت + لینک‌های INDEX + هم‌خوانی نسخه + md5 اسکلت ↔ scaffolds + رفرنس‌های اسکلت (درگاه ۶) |
| انتگراسیون DB واقعی | `bash tests/integration-test.sh` | ✅ 6/6 PASS روی MariaDB 11.8.3: save→find→hydrate enum→update→findActive→delete end-to-end (درگاه ۷ — رفع N1/N2/N3) |
| **مسیر write با DB واقعی** | همان درگاه ۷ | ✅ **اجرا شد و تأیید شد** — ردیف صادقانه‌ی «قابلیت» (نه فقط «تست»)؛ اگر MariaDB نصب/استارت نباشد، درگاه SKIP صادقانه می‌دهد و این ردیف باید به‌صورت «اجرا نشد» خوانده شود |
| تست اسکلت | `examples/skeleton-project: bin/php scripts/test-runner.php` | ✅ 8 تست: **۵ PASS + ۳ SKIP** (شفاف — tests/Unit/UserRepositoryTest با pdo_sqlite غایب skip می‌شود؛ رفع F19؛ مسیر DB اکنون با درگاه ۷ پوشیده است) |
| سرور توسعه | `bash scripts/serve.sh` در ریشه | ✅ fallback خودکار به اسکلت (رفع F24)؛ `HEAD /`=200 (رفع N4)، 404 با هدرهای امنیتی (رفع N4)، بدون `X-Powered-By` (رفع N5)، 500 عمومی بدون درز SQLSTATE با پیش‌فرض APP_DEBUG=unset (رفع N8) |
| نصب PHP استاتیک | `bash scripts/setup-php-env.sh 8.4.23 cli` | ✅ دانلود ۳۸.۹MB و `install -m 0755` موفق |
| نصب + استارت MariaDB | `setup-mariadb.sh` + `mariadb-start.sh` | ✅ MariaDB 11.8.3 فضای کاربر؛ readiness با `SELECT 1` و provisioning idempotent user/db (رفع N6) |
| داربست پروژه | `bin/php scripts/bootstrap-project.php --arch=mvc` | ✅ پوشه‌های معماری (src/Controller/Model/View) ساخته می‌شوند (رفع F2)؛ PDOFactory در نقشه‌ی کپی (هم‌تراز اسکلت)؛ تست ۵+۳ SKIP |

> صداقت در سطح قابلیت: ردیف «مسیر write با DB واقعی» همان چیزی است که نقد v1.1.0 خواسته بود (§۵) — سبز بودن درگاه‌های unit هیچ‌چیز درباره‌ی چرخه‌ی INSERT واقعی نمی‌گفت؛ حالا این ادعا در درگاه ۷ اجرایی و قابل بازتولید است.

## ۴. تبعیت از قالب و قواعد سند
- هر سند docs/ با قالب ۱۰-بخشی (`RULES.json → document_template_sections`) — INDEX.md از H1 واقعی هر سند تولید شده است.
- کدها با `declare(strict_types=1)` و PHP 8.x (Enum/Match/readonly/Constructor Promotion در اسکلت و scaffoldها).
- محدودیت‌های sandbox در بخش Limitations اسناد مربوطه مستند شده‌اند (مثال: pdo_sqlite غایب، php -S تک‌نخی، پردازش‌های ephemeral).
- خط پایه امنیتی (Prepared Statement، htmlspecialchars ENT_QUOTES 'UTF-8'، ARGON2ID، کوکی سخت، hash_equals) در اسناد امنیت با جفت «کد ناامن ❌ / امن ✅» پیاده شده است.

## ۵. مرزهای شفاف (Limitations صادقانه)
- «صفر وابستگی» شامل ابزارهای **تست/عملکرد خارجی** (wrk، hey، Xdebug) نمی‌شود که صرفاً «ابزار تست» هستند و در کد/محصول دخالتی ندارند (سند P-31 و T-35).
- Docker فقط «هدف دیپلوی» است (D-34/D-35)؛ کد پروژه هیچ وابستگی به Docker ندارد.
- MariaDB/MySQL و nginx محصولات نصب‌شده در فضای کاربر هستند (زیرساخت، نه وابستگی کد) و فقط با اسکریپت‌های مخزن راه‌اندازی می‌شوند.
