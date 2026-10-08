# R-23 — Modular Monolith با دو ماژول

## 1. هدف (Purpose)
ساخت یک Monolith ماژولار با دو ماژول Blog و Billing: مرزهای فیزیکی با پوشه‌ها، API عمومی هر ماژول، ارتباط بین ماژول‌ها فقط با Event، و تست مرزها. هدف، معماری‌ای است که بعدها بدون تغییر مصرف‌کننده‌ها قابل شکستن به سرویس مستقل باشد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `declare(strict_types=1)` در همه‌ی فایل‌ها؛ scaffoldهای `event-dispatcher.php`، `autoloader.php` و `test-runner.php`؛ قواعد پوشه‌بندی از `docs/03-project-structure/standard-layout.md`.
- ذخیره‌گاه هر ماژول: افزونه‌ی بومی SQLite3 یا MariaDB روی پورت 13306 (`pdo_sqlite` غایب است).

## 3. مفهوم (Concept)
هر ماژول سه بخش دارد: `Modules/<M>/Public_/` (API مجاز برای ماژول‌های دیگر)، `Modules/<M>/Internal/` (ممنوع از بیرون) و `module.php` (مانیفست و اتصال شنونده‌ها). قاعده‌ی مرز: «ماژول B فقط از Public_ ماژول A استفاده می‌کند؛ رویداد و DTO تنها پل‌های ارتباطی‌اند». اشتراک‌گذاری State یا Repository بین ماژول‌ها ممنوع است. تست مرز با اسکن `use` ها اطمینان می‌دهد هیچ فایلی از Internal ماژول دیگری import نکرده است.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | هزینه | کاربرد |
| --- | --- | --- | --- |
| Event بین ماژول‌ها (انتخاب) | جداسازی کامل، آماده‌ی صف‌شدن | ردگیری جریان سخت‌تر | واکنش‌های جانبی |
| فراخوانی مستقیم Public API | هم‌گام و ساده | جفت‌شدگی زمانی | وابستگی ضروری |
| DTO مشترک در Shared | قرارداد صریح | خطر زیرخت‌شدن Shared | رویدادها |
| Repository مشترک | کد کمتر | شکست مرز — ممنوع | هرگز |

## 5. طراحی (Design)
ساختار:
```
src/
  Shared/Event/PostPublished.php      ← قرارداد مشترک
  Modules/Blog/Public_/BlogApi.php
  Modules/Blog/Internal/PostRepository.php
  Modules/Billing/Public_/BillingApi.php
  Modules/Billing/Internal/SubscriptionListener.php
```
Blog پس از انتشار پست رویداد `PostPublished` می‌فرستد؛ Billing شنونده‌ای دارد که ردیف صورتحساب ثبت می‌کند. هیچ import مستقیم از Internal ماژول دیگر وجود ندارد؛ اتصال شنونده‌ها فقط در bootstrap مرکزی انجام می‌شود.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — قرارداد رویداد مشترک
```php
<?php declare(strict_types=1);
namespace Shared\Event;
final readonly class PostPublished
{
    public function __construct(
        public string $postId,
        public string $tenantId,
        public int $authorId,
    ) {}
}
```

### گام ۲ — API عمومی ماژول Blog
```php
<?php declare(strict_types=1);
namespace Modules\Blog\Public_;
use Pure\Core\EventDispatcher;
use Shared\Event\PostPublished;
final class BlogApi
{
    public function __construct(
        private readonly EventDispatcher $events,
        private readonly object $db, // SQLite3 یا PDO این ماژول
    ) {}
    public function publish(string $postId, string $tenantId, int $authorId): void
    {
        // منطق داخلی ماژول (Internal) اینجا پنهان است؛ فقط رویداد منتشر می‌شود
        // نام پوشه Public_ برای اجتناب از کلمه‌ی رزروشده‌ی public انتخاب شده است
        $this->events->dispatch(new PostPublished($postId, $tenantId, $authorId));
    }
}
```

### گام ۳ — شنونده در Billing
```php
<?php declare(strict_types=1);
namespace Modules\Billing\Internal;
use Shared\Event\PostPublished;
final class SubscriptionListener
{
    public function __construct(private readonly SQLite3 $billingDb) {}
    public function __invoke(PostPublished $e): void
    {
        $stmt = $this->billingDb->prepare(
            'INSERT INTO invoices (tenant_id, item, amount) VALUES (:t, :i, :a)');
        $stmt->bindValue(':t', $e->tenantId, SQLITE3_TEXT);
        $stmt->bindValue(':i', 'post:' . $e->postId, SQLITE3_TEXT);
        $stmt->bindValue(':a', 100, SQLITE3_INTEGER);
        $stmt->execute();
    }
}
```

### گام ۴ — اتصال شنونده‌ها در bootstrap مرکزی
```php
<?php declare(strict_types=1);
// bootstrap/modules.php
use Modules\Billing\Internal\SubscriptionListener;
$dispatcher = new Pure\Core\EventDispatcher();
$billingDb = new SQLite3(__DIR__ . '/../storage/billing.db');
$billingDb->exec('CREATE TABLE IF NOT EXISTS invoices (id INTEGER PRIMARY KEY, tenant_id TEXT, item TEXT, amount INTEGER)');
$dispatcher->listen(Shared\Event\PostPublished::class, new SubscriptionListener($billingDb));
// قاعده: ماژول‌ها همدیگر را wire نمی‌کنند؛ فقط این فایل مرکزی می‌کند.
```

### گام ۵ — تست مرزها (اسکن import)
```php
<?php declare(strict_types=1);
// tests/boundary-scan.php
$violations = [];
foreach (glob('src/Modules/*/*.php') ?: [] as $file) {
    $code = (string) file_get_contents($file);
    $self = preg_replace('#src/Modules/([A-Za-z]+)/.*#', '$1', $file) ?? '';
    foreach (['Blog', 'Billing'] as $mod) { // Internal ماژول دیگر ممنوع است
        if ($mod !== $self && str_contains($code, "Modules\\{$mod}\\Internal")) {
            $violations[] = "$file → $mod\\Internal";
        }
    }
}
if ($violations !== []) { fwrite(STDERR, 'نقض مرز: ' . implode('؛ ', $violations) . PHP_EOL); exit(1); }
fwrite(STDOUT, "مرزها سالم\n");
```

### گام ۶ — تست جریان رویداد
```php
<?php declare(strict_types=1);
// tests/Modules/BillingFlowTest.php — با scaffold test-runner.php
use Shared\Event\PostPublished;
$test->case('انتشار پست صورتحساب می‌سازد', function () use ($test, $dispatcher, $billingDb) {
    $dispatcher->dispatch(new PostPublished('p1', 't1', 7));
    $row = $billingDb->query('SELECT item FROM invoices ORDER BY id DESC LIMIT 1')->fetchArray(SQLITE3_ASSOC);
    $test->assertSame('post:p1', (string) $row['item']);
});
```

## 7. مثال استفاده (Usage)
```
bin/php bootstrap/modules.php
bin/php tests/boundary-scan.php
bin/php scripts/test-runner.php tests/
```
خروجی انتظاری: `مرزها سالم` و سپس `PASS  انتشار پست صورتحساب می‌سازد`

## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` در sandbox غایب است؛ تست‌های DB با افزونه‌ی بومی SQLite3 یا MariaDB پورت 13306 اجرا شوند.
- پردازش‌ها ephemeral هستند؛ رویدادها درون‌حافظه‌ای‌اند و worker خارجی در هر نشست با `bin/php` استارت می‌خورد.
- اسکن مرز با `str_contains` است؛ جایگزین کامل تحلیل ایستا نیست ولی خطای رایج را می‌گیرد.
- رویداد درون‌حافظه‌ای و بدون دوام (durability) است؛ اگر دوام لازم شد با scaffold `queue.php` ترکیب کنید.
- با بیش از حدود ۸ ماژول، هزینه‌ی هم‌اهنگی بالا می‌رود؛ تعداد را کم نگه دارید.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون load داینامیک فایل، بدون eval، مرزها تست‌شده)
- [ ] اسکن مرزها گیت اجباری پیش از merge است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/language.namespaces.php
- https://www.php.net/manual/en/function.glob.php
- https://www.php.net/manual/en/book.sqlite3.php
