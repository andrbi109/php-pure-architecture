# ADR-0003 — Front Controller به‌عنوان نقطه‌ی ورود پیش‌فرض پروژه‌های وب

> Date: 2026-12-17 | Status: Accepted | Council: شورای معماری

## Context (زمینه)
در sandbox دو سرور در دسترس است: `php -S` برای توسعه (تک‌نخی) و nginx+PHP-FPM برای production-like. هر دو قابلیت `try_files ... /index.php` / rewrite کامل را ندارند یا پیکربندی آن‌ها فرق می‌کند: `php -S` با router script رفتار متفاوتی با assetهای استاتیک دارد و nginx با `try_files` مسیرهای غیرموجود را به یک فایل می‌فرستد. اگر هر صفحه‌ی پروژه یک فایل PHP جدا در ریشه باشد، این تفاوت‌ها باعث رفتار ناهمگون بین توسعه و production-like می‌شوند و نقاط ورود متعدد، امنیت، session bootstrap و error handling را به‌صورت پراکنده می‌کنند. مخزن به یک الگوی ورود یکسان برای «همه‌ی پروژه‌های وب» نیاز دارد.

در sandbox این مسئله فقط معماری نیست؛ عملیاتی هم هست: ایجنت‌ها در هر نشست سرویس را دوباره استارت می‌کنند (`serve.sh`) و انتظار دارند «همان URL همیشه همان پاسخ» بدهد؛ چند نقطه‌ی ورود یعنی چند صفحه‌ی تعریف نشده برای هر URL و خطاهای رندوم در بازبینی بصری.

## Decision Drivers (عوامل تصمیم)
- یکسان بودن رفتار بین `php -S` و nginx+PHP-FPM (ADR-0010).
- تمرکز bootstrap: autoloader، config، session، error handler فقط یک‌بار.
- مرز امنیتی واحد: ممنوعیت دسترسی مستقیم به فایل‌های `src/` از وب.
- ردیابی واحد چرخه‌ی درخواست: یک ورود = یک رکورد لاگ کامل.
- سازگاری با router script خود `php -S` بدون پیکربندی اضافه.
- امکان پیاده‌سازی هر معماری بالاسری (MVC/ADR/Pipeline) روی یک ورود واحد.
- سادگی برای تیم‌های ۱-۳ نفره که مخاطب اصلی این مخزن‌اند.
- امکان ثبت routeها با Attribute/جدول ساده بدون پیکربندی سرور.
- سازگاری با بازبینی ایجنت و اسکرین‌شات: یک URL ریشه، یک صفحه‌ی فرود پایدار.

## Considered Options (گزینه‌ها)
| گزینه | مزیت | عیب |
|---|---|---|
| چند اسکریپت ورود (page-per-file) | بدون روتینگ؛ سادگی اولیه | bootstrap تکراری؛ امنیت پراکنده؛ رفتار متفاوت در دو سرور |
| Front Controller (index.php واحد) | bootstrap مرکزی؛ routing واحد؛ امنیت متمرکز | یک لایه‌ی روتینگ باید نوشته شود (scaffolds/router.php) |
| Micro-kernel با پلاگین‌گذاری ورود | انعطاف بالا | پیچیدگی غیرضروری برای اهداف مخزن |
| Front Controller + Pipeline (انتخاب‌شده) | همان ورود واحد + لایه‌ی cross-cutting قابل ترکیب | ترتیب middlewareها باید مستند و ثابت باشد |

## Decision (تصمیم)
همه‌ی پروژه‌های وب این مخزن دقیقاً یک نقطه‌ی ورود HTTP دارند: `public/index.php`. این فایل فقط bootstrap می‌کند (autoloader → config → error handler → session) و درخواست را به Router می‌سپارد؛ هیچ منطق دامنه‌ای در آن نیست. سرور توسعه با `bin/php -S 127.0.0.1:8000 -t public public/index.php` و nginx با `try_files $uri /index.php?$query_string` به همین نقطه می‌رسند. همه‌ی فایل‌های executable PHP خارج از `public/` قرار می‌گیرند و دسترسی مستقیم وب به آن‌ها وجود ندارد.

## Rationale (دلیل)
Front Controller کوچک‌ترین تصمیمی است که بیشترین ناهماهنگی‌های آینده را حذف می‌کند: تفاوت rewrite بین دو سرور در یک نقطه جمع می‌شود، bootstrap از تکرار خارج می‌شود و امنیت (منع دسترسی مستقیم به src) با سادگی «ساختار دایرکتوری» اعمال می‌شود نه با قواعد پراکنده‌ی سرور. جدول معماری مخزن (`ARCHITECTURE-MATRIX.md`) برای تیم کوچک، Front Controller را با پیچیدگی ۱ و شروع سریع ۵ ارزیابی می‌کند؛ این دقیقاً پروفایل مخاطب مخزن است. الگوهای بالاتر (MVC خالص یا ADR — ADR-0007) روی همین ورود سوار می‌شوند، بنابراین این تصمیم هیچ معماری بالاسری را از پیش قفل نمی‌کند.

## Consequences (پیامدها)
**مثبت:**
- رفتار یکسان توسعه/production-like؛ بدون خطای «فقط در php -S کار می‌کند».
- bootstrap یک‌بار و متمرکز؛ ردیابی آسان چرخه‌ی درخواست.
- امنیت مسیر با ساختار دایرکتوری (فقط `public/` در معرض وب).
- middlewareهای cross-cutting (auth/CSRF/rate-limit) یک‌بار و به‌ترتیب مشخص اجرا می‌شوند.
**منفی:**
- Router و تطبیق مسیر باید نوشته و نگهداری شود.
- assetهای استاتیک باید به‌صورت آگاهانه از routing عبور کنند.
**خنثی:**
- CLI workers و اسکریپت‌های نگهداشت از این الگو پیروی نمی‌کنند (نقطه‌ی ورودشان جدا است).
- assetهای fingerprint‌شده در production-like می‌توانند کش بلندمدت بگیرند.
- routeهای static assetها در توسعه با router script و در nginx با try_files هندل می‌شوند؛ تفاوت باید در تست E2E پوشش داده شود.

## Compliance (پیوند)
- قالب آماده: `templates/front-controller-template.php` و `templates/project-structure.txt`.
- پیاده‌سازی نمونه: `examples/skeleton-project/public/index.php` و `src/Pure/Http/Router.php`.
- Router مرجع: `scaffolds/router.php`؛ استارت توسعه: `scripts/serve.sh`.
- مستندات: `docs/04-core-components/` (سند C-01) و `docs/01-architecture/styles/front-controller`.
- نمودار چرخه‌ی درخواست در سند سبک: `docs/01-architecture/styles/` (Front Controller).
- تصمیم‌های وابسته: ADR-0007 (انتخاب معماری بالاسری) و ADR-0010 (سرورها).
- قالب ساختار پروژه و جایگذاری فایل‌ها: `templates/project-structure.txt` و `examples/skeleton-project/README.md`.
