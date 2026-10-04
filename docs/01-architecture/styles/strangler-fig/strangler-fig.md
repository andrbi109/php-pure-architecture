# A-14 — Strangler Fig (مهاجرت تدریجی از Legacy)

## 1. هدف (Purpose)

جای‌گزینی تدریجی سیستم قدیمی (Legacy) **بدون توقف سرویس**: نخست کد قدیمی پشت یک Interface تایپ‌دار پنهان می‌شود، بعد پیاده‌سازی جدید پشت همان قرارداد می‌نشیند و درخواست‌ها با Routing ترکیبی (درصد ترافیک یا Feature Flag) کم‌کم به نسخه‌ی جدید هدایت می‌شوند؛ سرانجام کد قدیمی مثل درخت پوشیده‌شده توسط انجیر خفه می‌شود و حذف می‌گردد. مثال این سند: مهاجرت ماژول User از تابع قدیمی جهانی به سرویس مدرن.

## 2. پیش‌نیازها (Prerequisites)

- PHP 8.x با `declare(strict_types=1)`؛ اجرای همه‌چیز با `bin/php`.
- `scaffolds/feature-flags.php` — کلاس `Pure\Infra\FeatureFlags` (فعال‌سازی کلی، درصدی و کاربران صریح).
- `scaffolds/router.php` و `scaffolds/logger.php` — برای روت ترکیبی سطح HTTP و ثبت تصمیم‌های روت.
- آشنایی با A-15 (Branch by Abstraction) به‌عنوان جایگزین نزدیک؛ مقایسه در بخش Trade-offs.

## 3. مفهوم (Concept)

- **قرارداد نخست، مهاجرت بعد**: تا وقتی Legacy پشت یک Interface تایپ‌دار نیست، هیچ مسیر امنی برای تعویض وجود ندارد.
- **Adapter به Legacy واگذار می‌کند**: مصرف‌کنندگان قرارداد را صدا می‌زنند؛ Adapter داخلش همان تابع/جدول قدیمی را اجرا می‌کند و خروجی را به قرارداد تبدیل می‌کند.
- **Routing ترکیبی**: تصمیم «قدیم یا جدید» برای هر درخواست گرفته می‌شود، بر اساس مسیر (مسیرهای مستثنی)، درصد ترافیک یا Feature Flag با context کاربر — بدون هیچ change باقی‌مانده در مصرف‌کنندگان.
- ویژگی کلیدی: سیستم قدیمی **زنده و در حال سرویس** می‌ماند تا وقتی که ثابت شود نسخه‌ی جدید رفتار یکسانی دارد؛ بازگشت به عقب فقط خاموش‌کردن پرچم است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| Big Bang Rewrite | بدون دوره‌ی گذار | ریسک بالا، توقف سرویس، تازه‌سازی «همه‌چیز» باهم | سیستم کوچک و تست‌ها کامل |
| Strangler Fig (این سند) | بدون توقف؛ بازگشت آسان؛ یادگیری تدریجی | دو سیستم موقتاً هم‌زیست هستند | ماژول‌های کلیدی در حال کار |
| Parallel Run (سایه‌زنی) | مقایسه‌ی خروجی قدیم/جدید در تولید | هزینه‌ی دوبرابر اجرا و مقایسه | بخش‌های بسیار حساس مالی |
| Branch by Abstraction (A-15) | سبک‌تر و کوتاه‌تر | فقط سطح «یک مؤلفه»؛ بدون کنترل ترافیک واقعی | تعویض یک وابستگی درون کدبیس |

**مقایسه‌ی صریح با نزدیک‌ترین جایگزین — Branch by Abstraction:**

| محور | Strangler Fig (این سند) | Branch by Abstraction (A-15) |
|---|---|---|
| سطح مهاجرت | کل سیستم/ماژول با ترافیک واقعی | یک مؤلفه/وابستگی درون کدبیس |
| نقش شبکه و درصد ترافیک | دارد (Routing ترکیبی + Feature Flag) | ندارد؛ انتخاب در کد با Factory |
| ابزار اصلی | Adapter + RoutingRule + FeatureFlags | Interface + Factory دستی |
| بازگشت به عقب | خاموش‌کردن پرچم، بدون deploy | تغییر یک کلید config |
| پایان کار | خاموشی کامل سیستم Legacy | حذف پیاده‌سازی قدیم از کدبیس |

## 5. طراحی (Design)

```
  درخواست ──► ┌──────────────────────────────────────────────────┐
              │            LegacyRoutingRule                     │
              │  مسیر مستثنی (/admin*)  → همیشه MODERN           │
              │  در غیر این صورت  → FeatureFlags('user-modern')  │
              │     (درصد ترافیک یا کاربران صریح)                │
              └───────────────┬──────────────────┬───────────────┘
                              ▼ legacy           ▼ modern
                  ┌────────────────────┐   ┌────────────────────┐
                  │ LegacyUserAdapter  │   │ ModernUserService  │
                  │ → تابع قدیمی جهانی │   │ → منطق جدید        │
                  └─────────┬──────────┘   └─────────┬──────────┘
                            └─────────┬──────────────┘
                                      ▼
                          قرارداد تایپ‌دار UserModule
                          (تنها مرزی که مصرف‌کنندگان می‌بینند)
```

جدول مراحل مهاجرت:

| مرحله | اقدام | معیار گذر به مرحله‌ی بعد |
|---|---|---|
| ۰ | پوشاندن Legacy پشت قرارداد `UserModule` + Adapter | هیچ رفتاری تغییر نکرده؛ همه‌ی تست‌ها سبز |
| ۱ | نوشتن `ModernUserService` پشت همان قرارداد | پوشش تست مشترک روی هر دو پیاده‌سازی |
| ۲ | Routing ترکیبی با پرچم `user-modern` و درصد ۰ | پیش‌فرض همچنان Legacy؛ فقط زیرساخت آماده |
| ۳ | افزایش تدریجی درصد / افزودن کاربران به پرچم | لاگ خطاها و متریک‌ها سالم |
| ۴ | حذف Adapter، تابع قدیمی و مسیرهای مستثنی | هیچ وابستگی به Legacy در کدبیس نیست |

## 6. پیاده‌سازی (Implementation)

```php
<?php

declare(strict_types=1);

// بارگذاری FeatureFlags از scaffold مشترک پروژه (scaffolds/feature-flags.php)
require_once __DIR__ . '/../scaffolds/feature-flags.php';

use Pure\Infra\FeatureFlags;

/** ۱) قرارداد تایپ‌دار ماژول User — تنها مرزی که مصرف‌کنندگان می‌بینند */
interface UserModule
{
    /** نام کاربر؛ null یعنی یافت نشد */
    public function findName(int $id): ?string;
}

/** ۲) «کد قدیمی» — تابع جهانی Legacy که عملاً نباید تغییر کند */
function legacy_find_user_name(int $id): ?string
{
    static $db = [1 => 'سارا قدیمی', 2 => 'علی قدیمی']; // شبیه‌سازی جدول قدیمی
    return $db[$id] ?? null;
}

/** ۳) Adapter: کل رفتار به Legacy واگذار می‌شود؛ فقط خروجی تایپ‌دار می‌شود */
final class LegacyUserAdapter implements UserModule
{
    public function findName(int $id): ?string
    {
        return legacy_find_user_name($id); // واگذاری کامل به کد قدیمی
    }
}

/** ۴) پیاده‌سازی مدرن — همان قرارداد، منطق جدید */
final class ModernUserService implements UserModule
{
    /** @var array<int, string> */ private array $db = [1 => 'سارا جدید', 2 => 'علی جدید'];

    public function findName(int $id): ?string
    {
        return $this->db[$id] ?? null;
    }
}

/** ۵) قاعده‌ی مسیریابی ترکیبی: مسیر مستثنی + Feature Flag (درصد یا کاربران صریح) */
final class LegacyRoutingRule
{
    public function __construct(private readonly FeatureFlags $flags) {}

    /** true یعنی این درخواست به پیاده‌سازی Legacy برود */
    public function shouldUseLegacy(string $route, array $context): bool
    {
        if (str_starts_with($route, '/admin')) {
            return false; // مسیرهای مستثنی همیشه مدرن هستند
        }
        // پرچم user-modern: درصدی یا فهرست کاربران صریح (scaffolds/feature-flags.php)
        return !$this->flags->enabled('user-modern', $context);
    }
}

/** ۶) نقطه‌ی تصمیم: با هر درخواست پیاده‌سازی مناسب انتخاب می‌شود */
final class UserModuleSwitch
{
    public function __construct(
        private readonly LegacyRoutingRule $rule,
        private readonly UserModule $legacy,
        private readonly UserModule $modern,
    ) {}

    public function resolve(string $route, array $context): UserModule
    {
        return $this->rule->shouldUseLegacy($route, $context) ? $this->legacy : $this->modern;
    }
}

// ── سیم‌کشی: پرچم «user-modern» فقط برای کاربر ۱ فعال است ─────────────
$switch = new UserModuleSwitch(
    new LegacyRoutingRule(new FeatureFlags([
        'user-modern' => ['enabled' => true, 'percentage' => 0, 'users' => [1]], // کاربر ۱ مدرن؛ بقیه Legacy (پیش‌فرض درصد=100 است و باید صفر شود)
    ])),
    new LegacyUserAdapter(),
    new ModernUserService(),
);

foreach ([
    ['/users/profile', ['user_id' => '1']],
    ['/users/profile', ['user_id' => '2']],
    ['/admin/panel',   ['user_id' => '2']],
] as [$route, $ctx]) {
    $module = $switch->resolve($route, $ctx);
    $id = (int) $ctx['user_id'];
    $impl = $module::class === ModernUserService::class ? 'MODERN' : 'LEGACY';
    echo "[{$route} کاربر {$id}] → {$impl}: " . ($module->findName($id) ?? 'ناشناس') . "\n";
}
```

## 7. مثال استفاده (Usage)

```bash
# کد بخش ۶ را در examples/strangler-user.php ذخیره کنید و اجرا کنید:
bin/php examples/strangler-user.php
# خروجی انتظاری:
# [/users/profile کاربر 1] → MODERN: سارا جدید
# [/users/profile کاربر 2] → LEGACY: علی قدیمی
# [/admin/panel کاربر 2] → MODERN: علی جدید
```

## 8. محدودیت‌ها و هشدارها (Limitations)

- در دوره‌ی گذار **دو پیاده‌سازی هم‌زیست** هستند؛ هر تغییر قرارداد باید روی هر دو اعمال و تست شود.
- درصد پرچم فقط وقتی معنا دارد که بین درخواست‌ها ثابت باشد؛ در PHP-FPM هر Request پروسه‌ی جدا دارد و context باید از کوکی/سشن کاربر بیاید، نه از حافظه‌ی پروسه.
- رویدادهای جانبی (مثلاً ثبت در جدول قدیمی و جدید) می‌توانند داده‌ی ناسازگار بسازند؛ دوران گذار نوشتن‌ها را فقط به یک منبع حقیقت انجام دهید.
- `php -S` تک‌نخی است؛ آزمایش درصد ترافیک واقعی فقط شبیه‌سازی‌شده است (پرچم درصدی در کد، نه در لود‌بالانسر).
- در sandbox پایگاه‌داده با SQLite3 یا MariaDB کاربر-فضا (پورت 13306) در دسترس است؛ `pdo_sqlite` غایب است؛ پردازش‌ها ephemeral هستند.

## 9. چک‌لیست کیفیت (Checklist)

- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (تصمیم روت فقط از context معتبر کاربر؛ خروجی قبل از HTML با htmlspecialchars escape می‌شود)
- [ ] بازگشت به عقب بدون deploy ممکن است (خاموش‌کردن پرچم در FeatureFlags)

## 10. منابع و ارجاعات (References)

- php.net — Interfaces و Object Interfaces: https://www.php.net/manual/en/language.oop5.interfaces.php
- php.net — str_starts_with: https://www.php.net/manual/en/function.str-starts-with.php
- php.net — First-class callable syntax: https://www.php.net/manual/en/functions.first-class-callable-syntax.php
- php.net — Anonymous classes و Adapter دستی: https://www.php.net/manual/en/language.oop5.anonymous.php
