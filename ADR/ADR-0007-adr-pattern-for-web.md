# ADR-0007 — الگوی ADR برای APIها و MVC خالص برای صفحات

> Date: 2026-10-07 | Status: Accepted | Council: شورای معماری

## Context (زمینه)
روی Front Controller (ADR-0003)، دو معماری بالاسری پرکاربرد این مخزن‌اند: MVC خالص و ADR (Action-Domain-Responder). تفاوت اصلی در «واحد پاسخ» است: Controller در MVC چند Action را با Viewهای مشترک سرویس می‌کند و طبیعی‌ترین شکل برای صفحات HTML با layout مشترک است؛ اما در APIهای JSON، Controllerهای چندمنظوره به کلاس‌هایی با وابستگی‌های قاطی‌شده تمایل دارند و فرم پاسخ (status/header/body) پراکنده می‌شود. جدول معماری (`ARCHITECTURE-MATRIX.md`) هر دو را برای تیم کوچک با پیچیدگی ۲ ارزیابی می‌کند، پس انتخاب باید بر اساس «نوع خروجی» نه مد انجام شود و پیش‌فرض‌های قاطع برای scaffoldها لازم است.

نمونه‌های موجود اسکلت (`examples/skeleton-project/src/App/Controllers/`) MVC محض‌اند؛ اگر قاعده اعلامی نباشد، هر توسعه‌دهنده/ایجنت برای APIها هم Controller چاق می‌سازد و پاسخ JSON با status/header بی‌قاعده تولید می‌شود — قرارداد پاسخ باید در یک جا (Responder) تعیین شود.

## Decision Drivers (عوامل تصمیم)
- دو نوع خروجی متفاوت: HTML صفحه‌ای با layout vs JSON پاسخ‌محور.
- تست‌پذیری: منطق دامنه باید بدون HTTP قابل اجرا باشد.
- تیم کوچک (۱-۳ نفر): پیچیدگی بالاتر از ۲ خریداری‌شدنی نیست.
- یکنواختی scaffoldها: داربست باید از پیش تصمیم گرفته باشد.
- عدم قفل‌شدن: مهاجرت MVC↔ADR نباید بازنویسی دامنه بخواهد.
- سازگاری با Pipeline/Middleware (auth/CSRF/rate-limit) در هر دو.
- قرارداد پاسخ واحد برای APIها (status/header/envelope) در یک جا.
- شفافیت مرز برای ایجنت‌ها: تشخیص الگو از نام کلاس (Action* vs *Controller).
- قاعده‌ی نام‌گذاری: API → پسوند Action؛ صفحات → پسوند Controller.

## Considered Options (گزینه‌ها)
| گزینه | مزیت | عیب |
|---|---|---|
| فقط MVC برای همه‌چیز | یک الگو؛ Viewهای مشترک | Controllerهای API چاق؛ فرم پاسخ JSON پراکنده |
| فقط ADR برای همه‌چیز | مرز صریح Input→Domain→Responder | برای صفحات ساده، boilerplate بیهوده |
| ADR برای APIها + MVC خالص برای صفحات | هر خروجی با الگوی طبیعی خودش | دو الگو باید مستند و تشخیص مرز شفاف باشد |
| Pipeline به‌عنوان «معماری» مستقل | ترکیب‌پذیری بالای middleware | Pipeline معماری نیست؛ لایه‌ی cross-cutting است |

## Decision (تصمیم)
پیش‌فرض این مخزن دوگانه است: **هر Endpoint با خروجی JSON/API با الگوی ADR** پیاده می‌شود — یک کلاس Action برای هر مسیر، Domain (UseCase/Service) مستقل از HTTP، و Responder که انحصاراً فرم پاسخ (status/header/body) را می‌سازد. **هر صفحه‌ی HTML با MVC خالص** پیاده می‌شود — Controller چند Action با Viewهای PHP محلی و layout مشترک. تشخیص مرز در سطح مسیر اعلام می‌شود: مسیرهای `/api/*` به ADR و بقیه به MVC route می‌شوند. منطق دامنه در هیچ‌کدام نوشته نمی‌شود؛ Action/Controller فقط ترجمه‌ی HTTP است.

## Rationale (دلیل)
معیار واقعی انتخاب، «شکل خروجی» است نه سلیقه: خروجی JSON قرارداد دقیق status/header/body دارد و متمرکزکردن آن در Responder، هم‌سازگاری APIها را می‌سازد و هم تست آن را بدون سرور ممکن می‌کند (Domain صدا زده می‌شود، Responder جدا assert می‌شود). در مقابل، صفحات HTML ذاتاً به اشتراک View (layout، partial، escape) نیاز دارند و MVC این اشتراک را طبیعی فراهم می‌کند؛ تحمیل ADR به هر صفحه‌ی ساده فقط فایل بیشتری می‌سازد. چون مرز در سطح route است، مهاجرت یک مسیر از MVC به ADR — یا برعکس — بدون تغییر دامنه ممکن است و scaffold هر دو قالب را از پیش می‌دهد.

## Consequences (پیامدها)
**مثبت:**
- APIها قرارداد پاسخ واحد دارند؛ تست Domain بدون HTTP ممکن است.
- صفحات از اشتراک layout/View بهره می‌برند بدون boilerplate.
- منطق دامنه مشترک میان هر دو الگو باقی می‌ماند.
- تست API بدون سرور: Domain صدا زده می‌شود، Responder جدا assert می‌شود.
- مرز `/api/*` برای تونل/بازبینی ایجنت قابل پیش‌بینی می‌ماند.
**منفی:**
- دو الگو باید در مستندات و بازبینی کد نگه داشته شوند.
- تصمیم‌گیری «کدام الگو برای این مسیر» نیازمند قاعده‌ی اعلامی `/api/*` است.
- الگوهای ترکیبی (صفحه‌ای با partialهای JSON) به‌مرز دوگانه نزدیک می‌شوند؛ باید انتخاب آگاهانه و مستند شود.
**خنثی:**
- Pipeline/Middleware روی هر دو به‌طور یکسان اعمال می‌شود.
- برای پروژه‌های بسیار کوچک، فقط یکی از دو الگو استفاده می‌شود ولی scaffold هر دو را دارد.

## Compliance (پیوند)
- جدول مقایسه: `ARCHITECTURE-MATRIX.md` (ردیف‌های ۳ و ۴) و `docs/01-architecture/styles/` (adr و mvc).
- scaffold: `scaffolds/router.php` و `templates/front-controller-template.php`.
- نمونه MVC: `examples/skeleton-project/src/App/Controllers/` و `src/App/views/`.
- تصمیم‌های وابسته: ADR-0003 (ورود واحد) و ADR-0006 (DTO در مرز Action→Domain).
- اسکلت مرجع الگوی MVC: `examples/skeleton-project/src/routes.php` و `examples/skeleton-project/README.md`.
- سند کامل الگوها: `docs/01-architecture/styles/` (Action-Domain-Responder و MVC خالص).
