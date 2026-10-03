# 0-1 — خلاصه‌ی تحقیق (Research Summary): PHP خالص در Sandbox

## 1. هدف (Purpose)
این سند خلاصه‌ی تحقیق اولیه است: نیازمندی‌های واقعی پروژه‌های PHP خالص، محدودیت‌های sandbox، و الگوهای برگرفته از مخزن مرجع `php-zero-dep` — به‌عنوان پایه‌ی طراحی این مهارت.

## 2. پیش‌نیازها (Prerequisites)
- `docs/00-overview/environment-setup.md` (جزئیات عملیاتی محیط)
- `AGENTS.md` (قیدهای سازمانی) و `RULES.json` (منبع حقیقت)

## 3. مفهوم (Concept)
مخزن مرجع (https://github.com/andrbi102/php-zero-dep) چهار اصل را اثبات می‌کند که این مهارت نیز آن‌ها را بومی کرده است:
1. **مخزن = مهارت**: SKILL.md/manifest.json در ریشه؛ docs، scaffolds، examples، ADR و tests بخشی از همان مخزن‌اند؛ نصب مخزن یعنی نصب مهارت.
2. **افشای تدریجی**: SKILL.md → RULES.json → سند موضوعی → scaffold.
3. **مدل سازمانی**: فازها، نقش‌ها، وظایف اتمیک، شوراها با وتوی امنیتی مطلق (AGENTS.md).
4. **امنیت به‌عنوان پیش‌فرض** و **محدودیت‌های صادقانه**: ادعای «کامل بودن» بی‌معناست؛ محدودیت‌ها مستند می‌شوند.

## 4. تحلیل گزینه‌ها (Trade-offs) — فاصله‌ی PHP خالص با «اکوسیستم فریم‌ورک‌محور»
| نیاز رایج | در اکوسیستم Composer | در PHP خالص این مخزن |
|---|---|---|
| Autoload | Composer PSR-4 | `spl_autoload_register` دستی (scaffolds/autoloader.php) |
| Router | کتابخانه (FastRoute و ...) | روتر دستی با کامپایل regex (scaffolds/router.php) |
| DI | Container کتابخانه‌ای | Reflection سبک (scaffolds/container.php) |
| Test | PHPUnit | Mini Test Runner خودکفا (scripts/test-runner.php) |
| DB Migration | Doctrine/Phinx | Migrator دستی (docs C-16) |
| Queue | کتابخانه + Redis | صف فایل‌محور (docs C-48) |
هزینه‌ی واقعی: نگهداشت خودکفا = مسئولیت پشتیبانی با ما؛ سود: صفر نفوذSupply-Chain، اجرا در هر محیطی بدون root.

## 5. طراحی (Design) — محدودیت‌های مستندشده‌ی sandbox (تحقیق عملی)
این موارد در همین sandbox آزمایش/تأیید شدند:
- `php` روی PATH نیست؛ نصب بدون root در `bin/` با باینری استاتیک `static-php-cli` (شاخه `gnu-bulk`) — لیست نسخه‌ها با curl قابل کشف است (تأیید شد: php-8.4.23-cli موجود).
- REST API ماریادی‌بی (`downloads.mariadb.org/rest-api/mariadb/all-releases/`) پاسخ JSON با فیلد `status` می‌دهد (تأیید شد)؛ کشف نسخه‌ی stable با python3.
- هدرهای dev غایب‌اند (libxml2، oniguruma، libcurl، ...) → بیلد کامل php-src غیرعملی؛ بیلد حداقلی فقط با sqlite3/openssl ممکن ولی توصیه‌نشده.
- پردازش‌ها (MariaDB، FPM، nginx، تونل، `php -S`) در هر نشست دوباره استارت می‌شوند؛ فایل‌ها ماندگارند.
- بیلد استاتیک `sqlite3` دارد ولی `pdo_sqlite` معمولاً ندارد → الگوی دسترسی: `new SQLite3(...)` یا MariaDB کاربر-فضا.
- Composer/Docker/systemd/apt در دسترس نیستند و استفاده نمی‌شوند.

## 6. پیاده‌سازی (Implementation)
پیامد تحقیق روی طراحی مخزن:
1. همه‌ی راه‌حل‌ها «کاربر-فضایی» و نسبی به `$PROJECT_ROOT` هستند (اسکریپت‌های scripts/).
2. هر کامپوننت از کامپوننت‌های مرجع موجود شروع می‌شود (COMPONENTS-MATRIX.md) — بازاختراع ممنوع.
3. هر سند بخش «Limitations» دارد که صادقانه مرزها را می‌گوید.
4. شمارش‌ها و مجوزها فقط در RULES.json.

## 7. مثال استفاده (Usage)
یک ایجنت تازه‌وارد با این ترتیب مطالعه می‌کند: SKILL.md → این سند → environment-setup.md → scaffolds → docs موضوعی. نتیجه: بدون دانش قبلی از sandbox، در ۴ گام محیط آماده می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- این تحقیق برای sandbox لینوکسی Debian/glibc معتبر است؛ روی Windows/macOS الگوی نصب متفاوت است.
- نسخه‌های منتشرشده‌ی static-php-cli تغییر می‌کنند؛ اسکریپت‌ها همیشه «کشف» می‌کنند نه هاردکد.
- این مخزن جایگزین فریم‌ورک نیست؛ جایگزین «وابستگی» است — مسئولیت پشتیبانی با تیم پروژه است.

## 9. چک‌لیست کیفیت (Checklist)
- [x] بدون وابستگی خارجی
- [x] سازگار با PHP 8.x
- [x] اجراشدنی با bin/php
- [x] ادعاها با آزمایش عملی در sandbox تأیید شده‌اند
- [x] محدودیت‌ها صادقانه مستند شده‌اند

## 10. منابع و ارجاعات (References)
- مخزن مرجع: https://github.com/andrbi102/php-zero-dep
- باینری‌های استاتیک: https://github.com/static-php/static-php-cli و https://dl.static-php.dev/static-php-cli/gnu-bulk/
- PHP Docs: https://www.php.net/manual/ (فقط مرجع، نه وابستگی)
