# ADR-0005 — درایور SQLite3 به‌جای PDO SQLite و MariaDB کاربر-فضا برای رابطه‌ای واقعی

> Date: 2026-12-17 | Status: Accepted | Council: شورای داده

## Context (زمینه)
باینری استاتیک static-php-cli (ADR-0002) مجموعه‌ی اکستنشن‌های وب را کامل دارد اما یک استثنای مهم: **`pdo_sqlite` معمولاً غایب است** در حالی که `sqlite3` همیشه موجود است. در مقابل، برای «رابطه‌ای واقعی» (تراکنش هم‌زمان چند نویسنده، سرور جدا از پروسه‌ی PHP، پرس‌وجوی گزارشی سنگین) SQLite ذاتاً کافی نیست و در sandbox باید MariaDB بدون root بالا بیاید: tarball glibc کاربر-فضا در `opt/mariadb` با datadir ماندگار در `opt/mariadb-data` و پورت 13306 و احراز هویت socket بدون رمز. کد لایه‌ی داده باید این دو واقعیت را بدون «ifهای پراکنده» در کل پروژه مدیریت کند.

ثبت تجربی محیط، این تصمیم را قطعی می‌کند: بررسی `bin/php -m` بیلد استاتیک نشان می‌دهد `sqlite3` هست و `pdo_sqlite` نیست — یعنی هر کدی که PDO برای SQLite فرض کند در اولین اجرا با «driver not found» می‌میرد؛ تصمیم باید پیش از نوشتن کد گرفته شود، نه در میانه‌ی دیباگ.

## Decision Drivers (عوامل تصمیم)
- نبود `pdo_sqlite` در بیلد استاتیک؛ بودن قطعی `sqlite3`.
- نیاز به API آماده‌سازی دستور (prepared statement) در هر دو درایور.
- MariaDB فقط کاربر-فضا: بدون systemd/apt؛ پورت غیرممتاز 13306.
- احراز هویت socket auth (`<os-user>@localhost`) بدون رمز در توسعه.
- ماندگاری datadir ولی ephemeral بودن پروسه‌ی سرور در هر نشست.
- یکنواختی لایه‌ی Repository در رویارویی با دو بک‌اند متفاوت.
- قابلیت تست بدون دیتابیس: SQLite درون‌حافظه (`:memory:`) برای تست‌های واحد.
- حفظ prepared statement به‌عنوان خط پایه امنیتی در هر دو درایور (ADR-0008).
- دستورات خاص هر موتور (UPSERT و…) باید در لایه‌ی مشترک صورت‌بندی شوند.

## Considered Options (گزینه‌ها)
| گزینه | مزیت | عیب |
|---|---|---|
| بیلد php-src با pdo_sqlite (گام ۵) | API یکنواخت PDO | بیلد طولانی و شکننده فقط برای یک اکستنشن؛ نقض روح ADR-0002 |
| PDO_MySQL برای همه‌چیز | یک درایور | توسعه‌ی سبک بدون دیتابیس بی‌مورد سنگین می‌شود |
| ext/sqlite3 برای SQLite + mysqli/PDO_MySQL برای MariaDB | هم‌را با باینری استاتیک؛ بدون بیلد اضافه | دو API متفاوت باید پشت یک لایه‌ی مشترک مخفی شوند |
| SQLite3 + یک Adapter شبیه‌PDO برای SQLite | API یکنواخت در همه‌جا | کد اضافه برای شبیه‌سازی؛ ارزش حاشیه‌ای کم |

## Decision (تصمیم)
برای SQLite از `ext/sqlite3` (`new SQLite3(...)`) با `prepare/bindParam/execute` استفاده می‌شود؛ استفاده از PDO برای SQLite ممنوع است چون درایورش در باینری استاتیک وجود ندارد. برای رابطه‌ی واقعی، MariaDB کاربر-فضا با اسکریپت‌های `setup-mariadb.sh`/`mariadb-start.sh` روی **پورت 13306** بالا می‌آید و از PHP با `mysqli` (socket، بدون رمز، `host=localhost`) یا PDO_MySQL وصل می‌شویم. لایه‌ی Repository/QueryBuilder به‌گونه‌ای نوشته می‌شود که سینتکس placeholder مشترک (`?`) داشته باشد و تفاوت درایور فقط در یک Factory (`scaffolds/pdo-factory.php` و آداپتور SQLite3) خلاصه شود؛ هیچ کد اپلیکیشنی مستقیماً درایور را انتخاب نمی‌کند.

## Rationale (دلیل)
«جنگیدن با باینری» برای pdo_sqlite هزینه‌ی بیلد کامل را بدون سود می‌پردازد؛ ext/sqlite3 همان سه قابلیت مورد نیاز لایه‌ی داده را می‌دهد: prepared statement، تراکنش (`exec('BEGIN'/'COMMIT')`) و نتیجه‌ی fetchable. انتخاب MariaDB به‌جای «SQLite در همه‌جا» هم پاسخ به محدودیت هم‌نویسی SQLite است (lock کل فایل در نوشتن هم‌زمان) و هم شبیه‌سازی واقعی‌تر production. پورت 13306 (غیر 3306) از تداخل با سرویس‌های سیستمی احتمالی جلوگیری می‌کند و socket auth در توسعه، مدیریت رمز را از چرخه خارج می‌کند. قرار دادن تفاوت درایور در Factory یعنی مهاجرت SQLite→MariaDB فقط یک تغییر پیکربندی است.

## Consequences (پیامدها)
**مثبت:**
- کار بدون بیلد اضافه؛ هر دو درایور هم‌را با باینری استاتیک‌اند.
- مسیر ارتقای روشن: SQLite برای نمونه‌سازی → MariaDB برای هم‌نویسی واقعی.
- تست واحد سریع با SQLite درون‌حافظه؛ تست integration با MariaDB نشست.
- prepared statement به‌عنوان خط پایه در هر دو مسیر (SECURITY-CHECKLIST).
- پیام خطای شفاف در نبود درایور، در bootstrap و پیش از رسیدن به کد اپلیکیشن.
**منفی:**
- دو API درایور باید پشت لایه‌ی مشترک نگه داشته شود؛ دیسیپلین لازم است.
- MariaDB در هر نشست باید دوباره استارت شود (پروسه‌ها ephemeral).
- تفاوت‌های ظریف دو API (نوع بازگشتی، fetch mode) باید در Adapterها تست‌شده باشد.
**خنثی:**
- datadir ماندگار است؛ داده‌های MariaDB بین نشست‌ها حفظ می‌شوند.
- اگر روزانه pdo_sqlite در بیلد استاتیک منتشر شود، آداپتور بدون تغییر کد اپلیکیشن جابه‌جا می‌شود.

## Compliance (پیوند)
- آداپتورها: `scaffolds/pdo-factory.php`، `scaffolds/repository.php`، `scaffolds/query-builder.php`، `scaffolds/transaction-manager.php`.
- راه‌اندازی MariaDB: `scripts/setup-mariadb.sh`، `scripts/mariadb-start.sh`، `scripts/mariadb-stop.sh`.
- سند کامل: `docs/00-overview/environment-setup.md` (گام ۲ و محدودیت‌های §8) و `docs/04-core-components/` (سند C-12).
- قواعد: `RULES.json` (static_binary_note) و `templates/env-config.json`.
- نمونه‌ی اتصال socket: `docs/00-overview/environment-setup.md` گام ۲ (کد mysqli بدون رمز).
- تست دیتابیس: `examples/skeleton-project/tests/Unit/UserRepositoryTest.php` و `tests/smoke-test.php`.
