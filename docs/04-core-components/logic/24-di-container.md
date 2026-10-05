# C-24 — Container / Service Locator دستی

## 1. هدف (Purpose)
این سند منطق کامپوننت DI Container سبک را مستند می‌کند: ثبت سرویس با Factory، Singleton با lazy loading، Autowiring سبک با Reflection، اتصال interface به پیاده‌سازی، و خطای صریح در حلقه‌ی وابستگی. پیاده‌سازی مرجع `Pure\Core\Container` در `scaffolds/container.php` است. هدف نهایی: سیم‌کشی وابستگی‌ها در یک نقطه (Composition Root) بدون هیچ وابستگی خارجی، با هزینه‌ی حافظه‌ی کنترل‌شده در اجرای long-running (سند L-01).

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 با `bin/php`؛ autoloader دستی سند PS-02.
- کپی `scaffolds/container.php` در `src/Pure/Core/Container.php` (نگاشت `Pure\` مطابق PS-02).
- آشنایی با readonly class و promoted properties (سند L-02) و الگوی Port/Adapter (سند A-04).

## 3. مفهوم (Concept)
Container سه لایه‌ی حل دارد: (۱) `instance()` برای نمونه‌ی ازقبل‌ساخته (مثل PDO آماده)، (۲) `bind()`/`singleton()` برای Factoryها که خودشان از Container می‌گیرند، و (۳) Autowiring برای کلاس‌هایی که constructor تایپ‌دار دارند و هر پارامتر کلاس‌محور از خود Container حل می‌شود. Singletonها lazy هستند: تا اولین `get()` ساخته نمی‌شوند؛ یعنی اگر سرویسی در این request مصرف نشود، هزینه‌ی ساختش پرداخت نمی‌شود.

توجه: این Container در عمل «Service Locator» هم می‌تواند باشد (هر کجا `$c->get(...)` صدا بزنید)، اما تصمیم معماری این است که فقط در Composition Root استفاده شود و سرویس‌های دامنه وابستگی‌شان را از طریق constructor بگیرند (سند A-01).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه‌ی حل وابستگی | مزیت | ریسک | تصمیم |
|---|---|---|---|
| Constructor Injection صریح | وابستگی‌ها در امضا دیده می‌شوند؛ تست آسان؛ پیام خطای واضح | تعداد پارامترها در کلاس‌های بزرگ | انتخاب پیش‌فرض |
| Service Locator (`$c->get()` همه‌جا) | کد کوتاه‌تر؛ وابستگی صریح ندارد | وابستگی پنهان؛ خطا در runtime نه compile؛ تست سخت | فقط در Composition Root |
| Autowiring کامل + Attributes | کمترین کد ثبت | جادوی پنهان؛ نیاز به scan فایل | Autowiring فقط برای constructor تایپ‌دار |
| کتابخانه‌ی DI خارجی (PSR-11) | امکانات کامل | نقض سیاست zero-dependency (ADR-0001) | رد شده |

مقایسه‌ی کلیدی Service Locator با Constructor Injection: در Locator، امضای کلاس چیزی از وابستگی‌ها نمی‌گوید و «چه چیزی لازم دارم» به بدنه‌ی متدها منتقل می‌شود؛ نتیجه‌اش کلاس‌هایی است که تستشان نیاز به یک Container واقعی دارد. در Constructor Injection، امضا مستندِ زنده است و mock کردن در تست فقط با یک آبجکت ساده انجام می‌شود.

## 5. طراحی (Design)
```
get($id)
├─ instances[$id] موجود؟  ← نمونه‌ی آماده/singleton ساخته‌شده → برگردان
├─ factories[$id] موجود؟  ← اجرای factory($this) → اگر shared بود در instances ذخیره
├─ class_exists($id)?     ← autowire(): Reflection از constructor
│    ├─ پارامتر کلاس‌محور → بازگشتی get()  ← تشخیص حلقه با $resolving[]
│    └─ پارامتر scalar → مقدار پیش‌فرض یا RuntimeException
└─ هیچ‌کدام؟ RuntimeException('no entry')
```
تصمیم‌ها: (۱) کش Reflection با `WeakMap<ReflectionClass, ...>` — کلیدها garbage-collect می‌شوند و رفرش صفحه/worker جدید حافظه نمی‌شکند (P-05). (۲) نمونه‌های singleton در آرایه‌ی عادی نگه داشته می‌شوند چون Container مالکِ آن‌هاست؛ ولی نمونه‌های موقتی نگه داشته نمی‌شوند. (۳) حلقه‌ی وابستگی (A نیاز به B، B نیاز به A) با stack `$resolving` گرفته و با پیام صریح fail می‌شود، نه segmentation/memory exhaustion.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace App\Boot;

use Pure\Core\Container;

final class Services
{
    /** Composition Root — تنها جایی که get() مستقیم مجاز است */
    public static function register(Container $c, string $env): void
    {
        // ۱) نمونه‌ی آماده: Config فقط یک‌بار ساخته می‌شود
        $c->instance('config', new \Pure\Core\Config());
        $c->get('config')->load(...);
        // ۲) singleton lazy: اتصال DB تا اولین مصرف ساخته نمی‌شود
        $c->singleton('db', static fn (Container $c): \PDO =>
            \Pure\Db\PDOFactory::fromConfig(['driver' => 'mysql', 'unix_socket' => '/data/mysql.sock', 'database' => 'app'])); // سند C-12: در sandbox با socket
        // ۳) اتصال Port به Adapter (سند A-04)
        $c->alias(\App\Port\UserRepository::class, \App\Adapter\SqliteUserRepository::class);
        // ۴) bind تازه: هر get یک نمونه‌ی جدید (stateful per-request)
        $c->bind(\App\Support\Formatters::class, fn (): \App\Support\Formatters =>
            new \App\Support\Formatters());
    }
}
// سیم‌کشی دستی کلاس‌های دامنه — الگوی توصیه‌شده:
// new \App\Service\RegisterUser($c->get('db'), $c->get(\App\Port\UserRepository::class));
```
هسته‌ی حل خطا (گزارش‌شده از scaffold): اگر A به B و B به A نیاز داشته باشد، `autowire('A')` پارامتر B را با `get()` حل می‌کند، `autowire('B')` دوباره به A می‌رسد و چون `isset($this->resolving['A'])` برقرار است، `RuntimeException('circular dependency while resolving A')` پرتاب می‌شود.

## 7. مثال استفاده (Usage)
```bash
# فایل: examples/c24-container-demo.php
bin/php examples/c24-container-demo.php
```
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';
use Pure\Core\Container;
final class Clock { public function now(): string { return date('c'); } }
final class Greeter { public function __construct(public readonly Clock $clock) {}
    public function hi(): string { return 'hello at ' . $this->clock->now(); } }
$c = new Container();
// Autowiring: بدون هیچ ثبت، وابستگی Clock خودکار حل می‌شود
echo $c->get(Greeter::class)->hi(), PHP_EOL;
// دو get متوالی = دو نمونه‌ی مستقل (Autowiring پیش‌فرض تازه می‌سازد)
var_dump($c->get(Greeter::class) === $c->get(Greeter::class));
// برای اشتراک نمونه، singleton ثبت کنید:
$c->singleton(Clock::class, fn (): Clock => new Clock());
var_dump($c->get(Clock::class) === $c->get(Clock::class));
```
خروجی انتظاری: خط اول یک تاریخ ISO؛ سپس `bool(false)` (هر `get` روی کلاسِ Autowire یک نمونه‌ی تازه می‌سازد) و `bool(true)` (singleton ثبت‌شده مشترک است). اگر کلاسِ حلقه‌دار بسازید، پیام `circular dependency while resolving ...` می‌بینید.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Autowiring پارامترهای scalar را حل نمی‌کند؛ آن‌ها باید با `bind`/`singleton` ثبت شوند — این عمدی است تا جادوی پنهان حداقل بماند.
- Contextual binding و Decorator های پیچیده پشتیبانی نمی‌شود؛ برای زنجیره از Pipeline (سند C-06) استفاده کنید.
- Container نباید به‌عنوان پارامتر متدهای دامنه پاس شود (Locator پنهان)؛ فقط Boot آن را می‌داند.
- در PHP-FPM هر request یک Container تازه است؛ «long-lived» فقط در سند L-01 و با دقت به نشتی حافظه بررسی شود.
- `instance()` فقط object می‌پذیرد؛ برای مقادیر scalar از `Config` (سند C-28) استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x (readonly، enum-friendly، WeakMap)
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون eval/exec؛ Reflection فقط روی کلاس‌های ثبت‌شده/موجود)
- [ ] اختصاصی: حلقه‌ی وابستگی با پیام فارسی‌روشن fail-fast می‌شود و کش Reflection با WeakMap نشتی ندارد
- [ ] اختصاصی: get() مستقیم فقط در Composition Root ظاهر می‌شود

## 10. منابع و ارجاعات (References)
- پیاده‌سازی مرجع: `scaffolds/container.php` — `Pure\Core\Container`
- php.net: https://www.php.net/manual/en/class.reflectionclass.php
- php.net: https://www.php.net/manual/en/class.weakmap.php
- اسناد مرتبط: PS-02 (autoloader)، A-04 (Port/Adapter)، C-28 (Config)، L-01 (مدیریت حافظه)، P-05 (کش)
