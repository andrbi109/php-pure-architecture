# راهنمای سریع انتخاب معماری (Architecture Selection — Quick Guide)

این سند نسخه‌ی فشرده‌ی `ARCHITECTURE-MATRIX.md` است برای لحظه‌ی تصمیم: جدول کوتاه ۱۶ سبک معماری، پنج سؤال تصمیم‌گیر و ارجاع به سندهای کامل. کاتالوگ کامل: ۱۶ سبک معماری + ۱ سند کاتالوگ (README) = ۱۷ سند در docs/01-architecture/styles. قاعده‌ی طلایی مخزن: **ساده‌ترین معماری‌ای که الزامات واقعی را پوشش می‌دهد** — پیچیدگی با «دلیل مستند» خریداری می‌شود، نه با مد.

## جدول تصمیم (۱۶ سبک معماری — A-01 … A-16)

| # | معماری | کِی؟ | نکته‌ی کلیدی |
|---|---|---|---|
| A-01 | Layered | منطق پایدار چندلایه، گزارش‌گیری | مرزهای Presentation/Business/Data صریح |
| A-02 | MVC خالص | وب‌سایت محتوایی، پنل کوچک، صفحات HTML | پیش‌فرض صفحات (ADR-0007) |
| A-03 | ADR | REST API و هر خروجی JSON | پیش‌فرض `/api/*` (ADR-0007) |
| A-04 | Clean / Hexagonal | منابع خارجی قابل‌تعویض، CRM | دیسیپلین مرزها؛ Port/Adapter |
| A-05 | Vertical Slice | SaaS کوچک با Featureهای مستقل | هر Slice از HTTP تا DB |
| A-06 | CQRS | خواندن سنگین + نوشتن سبک | فقط با Read Model جدا |
| A-07 | Event Sourcing | Audit کامل، حسابداری، ردیابی | نیاز به Event Store فایل‌محور |
| A-08 | DDD | قواعد دامنه‌ی پیچیده + زبان مشترک | هزینه‌ی مدل‌سازی بالا |
| A-09 | Modular Monolith | فروشگاه/سیستم با مرزهای ماژولی | پیش‌فرض بر Microservices |
| A-10 | Microkernel / Plugin | CMS و سیستم افزونه‌پذیر | هسته کوچک + قرارداد افزونه |
| A-11 | Pipeline / Middleware | Auth/CSRF/RateLimit مشترک روی همه‌ی درخواست‌ها | روی FC سوار می‌شود، جایگزین آن نیست |
| A-12 | Event-Driven سبک | کاهش Coupling بین ماژول‌ها | Bus درون‌پروسه‌ای، صف فایل‌محور |
| A-13 | Microservices سبک | دو سرویس مستقل با تیم جدا | در sandbox فقط با دو پروژه‌ی جدا |
| A-14 | Strangler Fig | مهاجرت تدریجی Legacy | Routing ترکیبی قدیم/جدید |
| A-15 | Branch by Abstraction | تعویض تدریجی یک مؤلفه (مثل Storage) | تعویض یک مؤلفه پشت Interface + Factory دستی؛ سطح کامپوننت، نه کل سیستم |
| A-16 | Front Controller | هر وب‌اپ PHP؛ نقطه‌ی ورود واحد | همیشه فعال — پیش‌فرض مخزن (ADR-0003) |

> ترکیب CQRS + Event Sourcing (A-06 + A-07) یک سبک جدا نیست و ردیف کامل آن در `ARCHITECTURE-MATRIX.md` آمده است. شمارش کامل کاتالوگ: ۱۶ سبک معماری + ۱ سند کاتالوگ (README) = ۱۷ سند در docs/01-architecture/styles.

## جدول سناریو → انتخاب پیش‌فرض

| سناریوی واقعی | انتخاب | پشته‌ی هم‌راه |
|---|---|---|
| API کوچک تا متوسط با تیم ۱-۳ نفر | Front Controller + ADR | Pipeline + DTO readonly + SQLite3 |
| وب‌سایت محتوایی یا پنل کوچک | Front Controller + MVC خالص | Viewهای PHP + layout + Session |
| داشبورد گزارش‌ساز با خواندن سنگین | Layered + CQRS سبک | Read Model جدا روی MariaDB |
| فروشگاه در حال رشد | Modular Monolith | مرزهای ماژولی + Event Dispatcher |
| سیستم افزونه‌پذیر (فرم‌ساز و…) | Microkernel | قرارداد افزونه + Attribute‌ها |
| کارهای پس‌زمینه (ایمیل/گزارش) | هر معماری + FileQueue | Worker CLI + retry/backoff |
| مهاجرت از Legacy | Strangler Fig | Routing ترکیبی + Branch by Abstraction |
| سرویس با تاریخچه‌ی الزامی | Event Sourcing | Event Store فایل‌محور + Projection |

## پنج سؤال تصمیم‌گیر (به‌ترتیب بپرسید)

1. **خروجی اصلی چیست؟** صفحات HTML → MVC خالص؛ JSON → ADR؛ هر دو → تقسیم با مرز `/api/*`.
2. **منطق دامنه چقدر پیچیده و پایدار است؟** قواعد در حال تغییر و حیاتی → Layered/Clean؛ scriptهای ساده → FC + Actionهای مستقیم.
3. **چند نویسنده‌ی کد و چه مرزهایی؟** تیم ۱-۳ نفر → Monolith/Vertical Slice؛ چند تیم مستقل → Modular با قرارداد ماژول.
4. **تاریخچه و Audit چقدر حیاتی است؟** «هیچ‌وقت گم نشود» → Event Sourcing؛ غیر از آن → state فعلی + لاگ.
5. **هم‌نویسی و مقیاس واقعاً لازم است؟** چند worker سنگین → صف دیتابیسی (ADR-0005)؛ بقیه → FileQueue (ADR-0012).

## ارجاع‌ها

- جدول کامل چندمعیاره با امتیازها: `ARCHITECTURE-MATRIX.md` (پیچیدگی، تست‌پذیری، شروع سریع).
- سندهای کامل هر سبک: `docs/01-architecture/styles/` (هر سبک یک سند با نمودار و نمونه‌ی کد).
- پیش‌فرض‌های الزام‌آور: `ADR/ADR-0003` (ورود)، `ADR/ADR-0007` (MVC/ADR)، `ADR/ADR-0012` (صف).
- کامپوننت‌های آماده برای هر سبک: `references/core-components-index.md` و `docs/04-core-components/`.
- داربست شروع سریع: `scripts/bootstrap-project.php --arch=<mvc|adr|layered>` و `examples/skeleton-project/`.

## یادآوری

انتخاب معماری با یک ADR ثبت می‌شود (`ADR/` — قالب MADR). اگر بعداً مهاجرت لازم شد، مسیر ارتقا در جدول بالا عمودی است: FC → MVC/ADR → Layered → Modular؛ پرش افقی به Microservices در sandbox هدف مشروع ندارد.

## نشانه‌های هشدار (وقتی دارید پیچیدگی بی‌دلیل می‌خرید)

- دو لایه‌ی abstraction برای یک منبع داده‌ی واحد و پایدار.
- Event Sourcing بدون نیاز واقعی به Audit کامل — فقط برای «فوتور-پروف» بودن.
- Microservice برای دور زدن سادگی refactor در یک پروسه‌ی واحد.
- CQRS بدون تفاوت واقعی بین بار خواندن و نوشتن.
