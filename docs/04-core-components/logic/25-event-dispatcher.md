# C-25 — Event Dispatcher

## 1. هدف (Purpose)
این سند منطق Event Dispatcher سبک را مستند می‌کند: ثبت Listener، Dispatch همگام، اولویت‌بندی، Wildcard روی نام رویداد (مثل `user.*`)، و جلوگیری از حلقه‌ی رویداد (dispatch درون dispatch). پیاده‌سازی مرجع `Pure\Core\EventDispatcher` در `scaffolds/event-dispatcher.php` است. هدف: decoupling ماژول‌ها بدون صف خارجی — یعنی «بعد از ثبت‌نام، ایمیل بفرست» بدون این‌که سرویس ثبت‌نام کلاس Mailer را بشناسد (سند A-12).

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 با `bin/php`؛ autoloader سند PS-02.
- کپی `scaffolds/event-dispatcher.php` در `src/Pure/Core/EventDispatcher.php`.
- برای رویدادهای دامنه: کلاس `DomainEvent` پایه در همان فایل scaffold؛ مفاهیم DDD در سند A-08.

## 3. مفهوم (Concept)
سه نقش دارد: Emitter که فقط `dispatch()` صدا می‌زند، Dispatcher که Listenerهای منطبق را پیدا و اجرا می‌کند، و Listener که callable مستقل است. نام رویداد یا رشته است (`user.created`) یا کلاس رویداد (`$event::class`). در `matching()` ابتدا Listenerهای دقیق، سپس wildcardها فراخوانی می‌شوند؛ در هر دو، اولویت بالاتر (`krsort` عددی) جلوتر اجرا می‌شود. Wildcard با regex ساخته‌شده از `preg_quote` است و `*` فقط یک سطح دامنه را می‌گیرد (`[^.]+`): یعنی `user.*` با `user.created` می‌خواند ولی با `user.created.vip` نه.

جلوگیری از حلقه: یک شمارنده‌ی depth در خود Dispatcher است؛ هر `dispatch()` آن را بالا می‌برد و اگر از `MAX_DEPTH = 8` عبور کند، `RuntimeException('event loop detected ...')` پرتاب می‌شود. این کار از recursion بی‌نهایت (Listenerی که خودش همان رویداد را dispatch می‌کند) جلوگیری می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه‌ی انتشار رویداد | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| EventDispatcher همگام در حافظه | ساده؛ تراکنش DB با رویداد یک‌جا؛ بدون زیرساخت | خطای Listener به Emitter می‌رسد؛ کندی هر Listener روی مسیر اصلی | انتخاب پیش‌فرض sandbox |
| Event Store + Async (سند C-14) | durability، replay | نیاز به صف/فایل و worker | فقط برای audit/workflow |
| Observers مستقیم (Metodها) | صریح بودن کامل | Coupling بالای Emitter→Observer؛ درج Listener جدید = تغییر Emitter | رد برای مسیرهای سیاست‌محور |
| کتابخانه‌ی PSR-14 | استاندارد بودن | وابستگی خارجی (نقض ADR-0001) | رد شده |

مقایسه با جایگزین: تفاوت اصلی با صف پیام (سند C-20) این است که dispatch همگام هیچ ماندگاری ندارد؛ اگر process وسط Listener بمیرد، رویداد گم می‌شود. پس قانون: رویدادهای «جانبی و قابل ازدست‌دادن» اینجا؛ رویدادهای «مالی/حیاتی» در Event Store.

## 5. طراحی (Design)
```
dispatch($event, $payload)
├─ depth++ > MAX_DEPTH(8)?  → RuntimeException (شکست حلقه)
├─ matching(name):
│   ├─ listeners[name دقیق]        → krsort اولویت → yield
│   └─ برای هر pattern دارای *     → preg_match(name) → yield
└─ foreach listener: $listener($event, $payload)   ← نهایتاً depth-- در finally
DomainEvent
└─ occurredAt: DateTimeImmutable + eventId = bin2hex(random_bytes(16))
```
تصمیم‌ها: (۱) Listener از نوع callable است نه کلاس اجباری — کمترین ceremony. (۲) توقف انتشار با exception انجام می‌شود نه متد stopPropagation؛ یعنی Listener خطادار مسیر را می‌شکند و این عمدی است (fail-fast؛ برای تحمل خطا خود Listener را try/catch کنید). (۳) `forget(event)` برای تست‌ها. (۴) `eventId` با `random_bytes` تولید می‌شود — امنیت خط پایه، نه `uniqid()` قابل حدس.

## 6. پیاده‌سازی (Implementation)
دو Listener با اولویت متفاوت روی یک رویداد — کد کامل و اجراشدنی:
```php
<?php
declare(strict_types=1);

namespace App\Listener;

use Pure\Core\EventDispatcher;
use Pure\Core\DomainEvent;

/** رویداد دامنه: immutable، با شناسه‌ی غیرقابل‌حدس (امنیت خط پایه) */
final class UserRegistered extends DomainEvent
{
    public function __construct(public readonly string $email) { parent::__construct(); }
}

final class MailQueueListener
{
    /** اولویت 100: قبل از همه — فقط در صف می‌نویسد؛ هیچ کار سنگینی نمی‌کند */
    public function register(EventDispatcher $d): void
    {
        $d->listen('user.created', function (UserRegistered $e): void {
            // لاگ سبک — Logger سند C-08؛ خروجی فقط برای دیباگ
            echo '[mail-queue] queued for ', htmlspecialchars($e->email, ENT_QUOTES, 'UTF-8'), PHP_EOL;
        }, 100);
    }
}

final class AnalyticsListener
{
    /** اولویت 10: بعد از mail-queue — حساس به تأخیر */
    public function register(EventDispatcher $d): void
    {
        $d->listen('user.*', function (UserRegistered $e): void { // wildcard
            echo '[analytics] ', $e->eventId, ' counted', PHP_EOL;
        }, 10);
    }
}
// سیم‌کشی: $d->listen('user.created', fn ($e) => ..., 100); سپس $d->dispatch(new UserRegistered(...));
```

## 7. مثال استفاده (Usage)
```bash
# فایل: examples/c25-events-demo.php
bin/php examples/c25-events-demo.php
```
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';
use Pure\Core\EventDispatcher;
use App\Listener\UserRegistered;
use App\Listener\MailQueueListener;
use App\Listener\AnalyticsListener;

$d = new EventDispatcher();
(new MailQueueListener())->register($d);
(new AnalyticsListener())->register($d);
$d->dispatch(new UserRegistered('ali@example.com'));
var_dump($d->listenerCount('user.created')); // int(2): دقیق + wildcard
```
خروجی انتظاری:
```
[mail-queue] queued for ali@example.com
[analytics] <eventId-32hex> counted
int(2)
```
Listener با اولویت 100 همیشه قبل از 10 اجرا می‌شود، حتی اگر بعداً ثبت شده باشد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- همگام بودن: خطای Listener به جریان اصلی می‌رسد؛ Listenerهای غیرحیاتی باید خودشان `try/catch` و لاگ داشته باشند.
- `MAX_DEPTH = 8` حدی تجربی است؛ زنجیره‌ی رویدادهای عمیق‌تر یعنی طراحی اشتباه — به‌جای بالا بردن سقف، رویدادها را ادغام کنید.
- wildcard فقط یک سطح (`user.*`)؛ `**` پشتیبانی نمی‌شود.
- ترتیب Listenerهای هم‌اولویت = ترتیب ثبت؛ برای anything از first، اولویت صریح بدهید.
- payload عمومی (`mixed`) است؛ برای type-safety از کلاس رویداد تایپ‌دار مثل `UserRegistered` استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x (union types، first-class callable)
- [ ] اجراشدنی با bin/php
- [ ] امن (eventId با random_bytes؛ خروجی کاربر با htmlspecialchars(ENT_QUOTES,'UTF-8'))
- [ ] اختصاصی: حلقه‌ی رویداد با MAX_DEPTH fail-fast می‌شود و در finally همیشه depth بازنشانی می‌شود
- [ ] اختصاصی: هر Listener اولویت صریح دارد؛ اتکا به ترتیب ثبت ممنوع

## 10. منابع و ارجاعات (References)
- پیاده‌سازی مرجع: `scaffolds/event-dispatcher.php` — `Pure\Core\EventDispatcher` و `DomainEvent`
- php.net: https://www.php.net/manual/en/function.preg-quote.php
- php.net: https://www.php.net/manual/en/function.random-bytes.php
- اسناد مرتبط: A-12 (event-driven)، A-08 (DDD)، C-14 (Event Store)، C-08 (Logger)
