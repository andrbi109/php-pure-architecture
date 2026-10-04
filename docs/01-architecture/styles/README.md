# کاتالوگ معماری‌ها (Architecture Styles Catalog)

این پوشه، کاتالوگ ۱۶ سبک معماری سری «PHP خالص» است. هر سند الگوی ثابت ۱۰ بخشی دارد (هدف، پیش‌نیازها، مفهوم، تحلیل گزینه‌ها، طراحی، پیاده‌سازی کامل PHP 8.x با `declare(strict_types=1)`، مثال اجرا با `bin/php`، محدودیت‌های sandbox، چک‌لیست کیفیت، منابع php.net). سناریوی پایه‌ی همه‌ی سندها «فروشگاه کوچک سفارش/موجودی» است تا مقایسه‌ی سبک‌ها منصفانه باشد.

## جدول خلاصه‌ی ۱۶ معماری (A-01 تا A-16)

| # | معماری | سند | در یک خط |
|---|---|---|---|
| A-01 | Layered | [layered/layered.md](layered/layered.md) | تفکیک فنی Presentation / Domain / Infra با وابستگی یک‌طرفه |
| A-02 | MVC | [mvc/mvc.md](mvc/mvc.md) | مدل–نما–کنترلر؛ پیش‌فرض وب‌اپ‌های کوچک و متوسط |
| A-03 | ADR | [adr/adr.md](adr/adr.md) | Action–Domain–Responder؛ MVC بدون View-engine سنگین |
| A-04 | Clean / Hexagonal | [clean-hexagonal/clean-hexagonal.md](clean-hexagonal/clean-hexagonal.md) | Ports & Adapters؛ دامنه در مرکز، زیرساخت بیرون |
| A-05 | Vertical Slice | [vertical-slice/vertical-slice.md](vertical-slice/vertical-slice.md) | هر قابلیت یک اسلایده‌ی کامل؛ کوپلینگ افقی حداقلی |
| A-06 | CQRS | [cqrs-event-sourcing/cqrs.md](cqrs-event-sourcing/cqrs.md) | جداسازی مسیر نوشتن و خواندن با دو Bus دستی |
| A-07 | Event Sourcing | [cqrs-event-sourcing/event-sourcing.md](cqrs-event-sourcing/event-sourcing.md) | رویدادها منبع حقیقت؛ State با بازپخش ساخته می‌شود |
| A-08 | DDD | [ddd/ddd.md](ddd/ddd.md) | زبان مشترک دامنه؛ Aggregate، Value Object و Domain Event |
| A-09 | Modular Monolith | [modular-monolith/modular-monolith.md](modular-monolith/modular-monolith.md) | ماژول‌های مستقل با مرز روشن در یک deploy |
| A-10 | Microkernel / Plugin | [microkernel-plugin/microkernel-plugin.md](microkernel-plugin/microkernel-plugin.md) | هسته‌ی کوچک + افزونه‌های ثبت‌شونده |
| A-11 | Pipeline / Middleware | [pipeline-middleware/pipeline-middleware.md](pipeline-middleware/pipeline-middleware.md) | زنجیره‌ی Middleware با هدف نهایی handler |
| A-12 | Event-Driven (سبک) | [event-driven/event-driven.md](event-driven/event-driven.md) | Dispatcher دستی با callable؛ دلیوری مؤخر با صف فایل |
| A-13 | Microservices سبک | [microservices-light/microservices-light.md](microservices-light/microservices-light.md) | سرویس‌های مستقل روی پورت‌های جدا؛ HttpClient + Circuit Breaker |
| A-14 | Strangler Fig | [strangler-fig/strangler-fig.md](strangler-fig/strangler-fig.md) | مهاجرت تدریجی از Legacy با Adapter و Routing ترکیبی |
| A-15 | Branch by Abstraction | [branch-by-abstraction/branch-by-abstraction.md](branch-by-abstraction/branch-by-abstraction.md) | تعویض یک مؤلفه پشت Interface + Factory دستی |
| A-16 | Front Controller | [front-controller/front-controller.md](front-controller/front-controller.md) | تنها نقطه‌ی ورود؛ Bootstrap، خطاگیری، Routing، Dispatch |

## راهنمای انتخاب سریع

| وضعیت شما | بروید سراغ |
|---|---|
| پروژه‌ی وب جدید و کوچک، تیم کم‌تجربه | A-16 → A-01 یا A-02 |
| دامنه‌ی پیچیده با قواعد بیزینسی زیاد | A-08 روی A-16 (و A-12 برای اثرات جانبی) |
| چرخه‌های «ثبت‌کردن» از «جست‌وجو» سنگین‌تر جدا شده‌اند | A-06 (بدون Event Sourcing مگر نیاز مستند) |
| نیاز به تاریخ‌چه‌ی دقیق و بازپخش رویدادها | A-07 (پس از تسلط بر A-06 و A-12) |
| کد بزرگ که مرزها فرسوده شده ولی یک deploy می‌خواهید | A-09 |
| افزودن قابلیت‌های قابل خاموش/روشن به محصول | A-10 با A-11 |
| تعویض تدریجی وابسته‌ی یک مؤلفه (مثل Storage) | A-15 |
| مهاجرت کل ماژول از سیستم Legacy در حال کار | A-14 |
| چند تیم، چند deploy، مرز شبکه‌ای واقعی | A-13 (فقط اگر A-09 کفایت نکرد) |
| حلقه‌ی تصمیم‌های معماری با ADR می‌خواهید | A-03 |

## نقشه‌ی هم‌نشینی سبک‌ها

- **A-16 پایه است**: هر ۱۵ سبک دیگر فرض می‌کنند همه‌ی درخواست‌ها از یک Front Controller می‌گذرند.
- **ترکیب‌های بادرودی**: A-16 + A-11 + A-01 → اسکلت استاندارد؛ A-16 + A-08 + A-12 → سبک دامنه‌محور کامل.
- **مهاجرت‌ها**: A-15 برای مؤلفه‌ی واحد و A-14 برای ماژول/سیستم؛ هر دو از A-16 و پیکربندی مرکزی تغذیه می‌کنند.
- **مقیاس‌پذیری**: از A-09 شروع کنید؛ فقط با شواهد سنگین‌شدن مرزها به A-13 مهاجرت کنید.

## محدودیت‌های sandbox که در همه‌ی سندها لحاظ شده

- `pdo_sqlite` غایب است؛ پایگاه‌داده با SQLite3 یا MariaDB فضای کاربر (پورت 13306) در دسترس است.
- `php -S` تک‌نخی است و پردازش‌ها ephemeral هستند؛ همه‌ی اجراها با `bin/php` و وضعیت دوام‌دار در فایل.
- پورت‌های dev: سرور توسعه روی 8000 و nginx روی 8080؛ پورت‌های اختصاصی سندها (مثل 8011/8012) آزمایشی‌اند؛ تونل `cloudflared` برای پیش‌نمایش موقتی است.

## مرجع ماتریس کامل

مقایسه‌ی کمی و ماتریس تصمیم کامل‌تر در ریشه‌ی مخزن: [ARCHITECTURE-MATRIX.md](../../../ARCHITECTURE-MATRIX.md) (نگاه کلان به ۱۶ سبک + معیارهای انتخاب) و سند انتخاب محیط اجرا: [references/architecture-selection.md](../../../references/architecture-selection.md).
