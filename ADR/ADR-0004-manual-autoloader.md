# ADR-0004 — Autoloader دستی با spl_autoload_register به‌جای Composer Autoload

> Date: 2026-12-17 | Status: Accepted | Council: شورای معماری

## Context (زمینه)
Composer ممنوع است (ADR-0001)، بنابراین Composer Autoload — که در اکوسیستم PHP «پیش‌فرض بلامنازع» است — در دسترس نیست. در نبود آن سه راه باقی می‌ماند: include/require دستی در هر فایل، autoloader نوشته‌شده توسط خود تیم، یا خیر (بارگذاری همه در یک فایل boot). بدون autoload، هر کلاس جدید یعنی ویرایش چند فایل دیگر و ریسک فراموشی؛ این با هدف «داربست قابل رشد» مخزن در تضاد است. باید یک autoloader خودکفا و قابل فهم با PSR-4 مشابه + classmap نوشته شود که در هر دو سناریو `php -S` و PHP-FPM با OPcache کارایی قابل قبول داشته باشد.

چالش دومی هم در پس‌زمینه است: پروژه‌های اسکلت باید در آزمایش‌های ایجنت از «کلاس پیدا نشد» رنج نبرند — خطای autoload باید پیام روشن بدهد (فایل انتظار‌رفته کدام بود) تا دیباگ بدون Composer можлив باشد.

## Decision Drivers (عوامل تصمیم)
- ممنوعیت Composer و vendor/ (ADR-0001) — Composer Autoload اصلاً موجود نیست.
- نیاز به نگاشت namespace → مسیر به‌صورت قراردادی (PSR-4 مانند).
- نیاز به classmap برای کلاس‌های خارج از قرارداد (helperها، legacy).
- کارایی: resolve سریع مسیر؛ سازگاری با OPcache و preload.
- سادگی و خوانایی: autoloader باید در ≤ ۱۰۰ خط قابل مطالعه باشد.
- بدون دایرکتوری vendor: ریشه‌ی نگاشت باید قابل پیکربندی باشد.
- پیام خطای روشن برای «کلاس پیدا نشد» به‌جای fatal silent.
- سازگاری با تابع‌های helper غیرکلاسی که باید یک‌بار include شوند.
- یکسان بودن رفتار در CLI (worker/test) و HTTP (Front Controller).
- سازگاری با bootstrap تست‌ها: runner باید همان autoloader را بارگذاری کند.

## Considered Options (گزینه‌ها)
| گزینه | مزیت | عیب |
|---|---|---|
| include/require دستی در هر فایل | صفر کد زیرساخت | شکننده؛ خطای «کلاس پیدا نشد» در رفع اشکال؛ غیرقابل رشد |
| autoloader دستی با spl_autoload_register + classmap | قراردادی و کم‌کد؛ fallback دقیق با classmap | نگهداشت نگاشت‌ها به عهده‌ی تیم است |
| require همه‌ی فایل‌ها در boot | سادگی مطلق | بارگذاری همه‌چیز در همه‌ی درخواست‌ها؛ مقیاس‌پذیری ضعیف |
| autoloader + classmap کامل (بدون نگاشت قراردادی) | resolve با یک lookup | classmap باید با هر کلاس جدید دستی به‌روز شود |

## Decision (تصمیم)
پروژه‌های این مخزن از autoloader دستی خودکفا استفاده می‌کنند (`scaffolds/autoloader.php`) که با یک بار `require` در bootstrap ثبت می‌شود: (۱) نگاشت قراردادی PSR-4 مانند از پیکربندی (`'App\' => 'src/App/'` و `'Pure\' => 'src/Pure/'`)، (۲) classmap صریح برای موارد خارج از قرارداد، (۳) تبدیل namespace به مسیر با str_replace/strtr و require فایل. ثبت با `spl_autoload_register(..., true, true)` انجام می‌شود تا autoloader پروژه پیش از هر ثبت دیگری صدا زده شود. هیچ `vendor/autoload.php` در هیچ پروژه‌ای وجود نخواهد داشت.

## Rationale (دلیل)
autoloader دستی، همان قرارداد شناخته‌شده‌ی PSR-4 را بدون وابستگی بازتولید می‌کند: تیم‌هایی که با Composer کار کرده‌اند بلافاصله ساختار را می‌فهمند، اما کد آن — حدود ۶۰-۱۰۰ خط — کاملاً در مخزن و قابل audit است. classmap نقش «دریچه‌ی اضطراری» را دارد: helperهای غیرکلاس و فایل‌های legacy بدون شکستن قرارداد بارگذاری می‌شوند. انتخاب spl به‌جای require جامع، هزینه‌ی درخواست‌های کم‌کلاس را کاهش می‌دهد و با OPcache به‌خوبی کار می‌کند؛ هزینه‌ی stat فایل در scale این مخزن (پروژه‌های کوچک تا متوسط) ناچیز است. ثبت با prepend تضمین می‌کند رفتار پروژه از deterministic بودن خارج نشود.

## Consequences (پیامدها)
**مثبت:**
- افزودن کلاس = افزودن فایل در مسیر قراردادی؛ بدون ویرایش فایل‌های دیگر.
- کل منطق بارگذاری در مخزن و قابل audit/تست است.
- پیام خطای آشکار مسیر انتظار‌رفته؛ دیباگ بدون ابزار بیرونی.
- بدون scan دایرکتوری در هر درخواست؛ resolve با نگاشت O(1).
- سازگاری ذهنی با PSR-4 بدون هیچ وابستگی.
**منفی:**
- نگاشت‌ها در هر پروژه باید در bootstrap پیکربندی شوند.
- خطای مسیر/نام فایل به‌جای پیام Composer، با خطای PHP خود نشان داده می‌شود.
- helperهای تابعی باید صریحاً در classmap/require قرار بگیرند؛ «خودکار بودن» فقط برای کلاس‌هاست.
**خنثی:**
- preload/OPcache اختیاری و مخصوص استقرار nginx+PHP-FPM است (ADR-0010).
- اسکلت نمونه، نگاشت‌های پیش‌فرض را از پیش دارد.

## Compliance (پیوند)
- پیاده‌سازی مرجع: `scaffolds/autoloader.php` و `templates/autoloader-template.php`.
- استفاده در اسکلت: `examples/skeleton-project/src/autoloader.php` و `src/Pure/Autoload/Autoloader.php`.
- قواعد: `RULES.json` (composer: banned) و `tests/dependency-scan.php`.
- تصمیم‌های وابسته: ADR-0001 (صفر وابستگی) و ADR-0003 (جای ثبت در bootstrap).
- سند کامل: `docs/04-core-components/` (سند زیرساخت autoloader) و `references/core-components-index.md`.
- الگوی classmap در اسکلت: `examples/skeleton-project/src/autoload.php`.
