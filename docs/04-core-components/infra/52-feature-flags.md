# C-52 — Feature Flags

## 1. هدف (Purpose)
کنترل روشن/خاموش بودن قابلیت‌ها بدون انتشار جدید: تعریف پرچم‌ها در Config، ارزیابی سبک بر اساس کاربر و درصد پایدار، override در Development و تست. کد کامل `Pure\Infra\FeatureFlags` با ارجاع به `scaffolds/feature-flags.php`.

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/feature-flags.php` در `src/Pure/Infra/` و بارگذاری با autoloader (سند A-04).
- Config محیطی (سند C-28 / scaffolds/config.php) به‌عنوان منبع تعریف پرچم‌ها.
- آشنایی با `crc32` به‌عنوان هش پایدار برای bucketing درصدی.
- sandbox: همه‌ی ارزیابی‌ها با `bin/php` و بدون هیچ سرویس خارجی تست می‌شوند.

## 3. مفهوم (Concept)
- **تعریف**: هر پرچم یک آرایه است: `['enabled'=>bool, 'percentage'=>int, 'users'=>[ids]]`؛ پرچم ناشناخته یا `enabled=false` همیشه `false` برمی‌گرداند (fail-safe).
- **اولویت ارزیابی**: ۱) override حافظه (تست) ۲) کاربران صریح (`users`) ۳) درصد پایدار (`percentage`) — کاربر صریح حتی با percentage=۰ فعال می‌ماند (قابلیت دمو برای QA).
- **درصد پایدار**: `crc32(user_id) % 100 < percentage` — همان کاربر همیشه همان bucket را می‌گیرد؛ برخلاف `random_int`، نتیجه بین requestها «فلیکر» نمی‌کند و rollout برای یک کاربر ثابت است.
- **بدون user_id**: bucket از نام پرچم ساخته می‌شود (`crc32(name)`) تا ارزیابی سطح سیستمی هم قطعی باشد.
- **Override در Development**: از Config با `APP_ENV=dev` یا متد `overrideForTests` — قابلیت نیمه‌تمام فقط برای توسعه‌دهنده روشن می‌شود بدون تغییر تعریف تولید.

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی rollout | دانه‌بندی | پایداری برای کاربر | پیچیدگی | کاربرد |
|---|---|---|---|---|
| Kill Switch (enabled) | کل سیستم | — | صفر | خاموشی اضطراری |
| Allow-list کاربران | کاربر | قطعی | حداقل | QA/کاربران آزمایشی |
| Percentage (crc32 bucket) | کاربر | قطعی (sticky) | کم | انتشار تدریجی |
| random_int per-request | درخواست | فلیکر | کم | توصیه نمی‌شود |
| سرویس خارجی (LaunchDarkly/Unleash) | هر چه | قطعی | وابستگی + شبکه | رد (ADR-0001) |

مقایسه با جایگزین: سرویس‌های مدیریت پرچم داشبورد و تاریخچه می‌دهند اما شبکه‌ای‌اند و در sandbox موجود نیستند؛ تعریف در Config + push کد، ساده‌ترین مدل ممیزی‌پذیر است (تاریخچه در Git).

## 5. طراحی (Design)
```
Config (config/features.php)          FeatureFlags
  'new-ui'   => [enabled, %25, users] ─► __construct(flags)
  'beta-api' => [enabled, users:[42]]      │
                                           ├─ enabled(name, ctx)
App Code                                   │   ۱) overrides[name] (تست/Dev)
  if ($flags->enabled('new-ui',            │   ۲) flags[name]['enabled'] !== true → false
      ['user_id' => $userId])) { ... }     │   ۳) users شامل user_id → true
                                           │   ۴) crc32(user_id) % 100 < percentage → true
                                           └─ overrideForTests(name, bool)
قاعده: پرچم فقط «تصمیم» را تغییر می‌دهد؛ مسیر کد هر دو حالت را باید پوشش دهد.
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Infra;

final class FeatureFlags
{
    /** @var array<string, bool> overrideهای موقت برای تست/Dev */
    private array $overrides = [];

    /** @param array<string, array{enabled?:bool, percentage?:int, users?:list<int|string>}> $flags */
    public function __construct(
        private readonly array $flags,
    ) {}

    /** آیا پرچم برای این زمینه فعال است؟ (پیش‌فرض امن: false) */
    public function enabled(string $name, array $context = []): bool
    {
        // ۱) override حافظه — بالاترین اولویت (تست/Development)
        if (array_key_exists($name, $this->overrides)) {
            return $this->overrides[$name];
        }
        $flag = $this->flags[$name] ?? null;
        // ۲) پرچم ناشناخته یا خاموش → قطعاً false (fail-safe)
        if (!is_array($flag) || ($flag['enabled'] ?? false) !== true) {
            return false;
        }
        $userId = $context['user_id'] ?? null;
        // ۳) کاربران صریح: حتی با percentage=0 فعال می‌مانند
        $allowed = array_map('strval', (array) ($flag['users'] ?? []));
        if ($userId !== null && in_array((string) $userId, $allowed, true)) {
            return true;
        }
        // ۴) انتشار درصدی پایدار بر اساس crc32 (sticky bucketing)
        $percentage = (int) ($flag['percentage'] ?? 100);
        if ($percentage >= 100) { return true; }
        if ($percentage <= 0) { return false; }
        $bucket = crc32((string) ($userId ?? $name)) % 100; // بدون user_id → bucket از نام پرچم
        return $bucket < $percentage;
    }

    /** override برای تست‌ها/Dev — مستقل از تعریف Config */
    public function overrideForTests(string $name, bool $enabled): void
    {
        $this->overrides[$name] = $enabled;
    }

    /** تعریف کامل پرچم‌ها (برای دیباگ/مدیریت) */
    public function all(): array
    {
        return $this->flags;
    }
}
```
اتصال به Config (config/features.php):
```php
<?php
// config/features.php — منبع حقیقت پرچم‌ها؛ تغییر با commit ثبت می‌شود
return [
    'new-ui'    => ['enabled' => true, 'percentage' => 25],       // ۲۵٪ کاربران
    'beta-api'  => ['enabled' => true, 'users' => [42, 99]],      // فقط QA
    'dark-mode' => ['enabled' => false],                          // خاموش (kill switch بسته)
];
// در Development: $flags->overrideForTests('dark-mode', true);
```

## 7. مثال استفاده (Usage)
```bash
$ bin/php -r '
require "scaffolds/feature-flags.php";
$flags = new Pure\Infra\FeatureFlags([
    "new-ui"   => ["enabled" => true, "percentage" => 25],
    "beta-api" => ["enabled" => true, "users" => [42]],
    "dark"     => ["enabled" => false],
]);
foreach (["42", "43", "77"] as $u) {
    echo $u, ": new-ui=", var_export($flags->enabled("new-ui", ["user_id" => $u]), true);
    echo " beta-api=", var_export($flags->enabled("beta-api", ["user_id" => $u]), true), PHP_EOL;
}
$flags->overrideForTests("dark", true);
echo "dark(dev)=" , var_export($flags->enabled("dark"), true), PHP_EOL;'
42: new-ui=true beta-api=true
43: new-ui=false beta-api=false
77: new-ui=false beta-api=false
dark(dev)=true
```
خروجی خطوط new-ui بین اجراها ثابت می‌ماند (crc32 پایدار است)؛ توزیع واقعی درصد با شمارش bucketها روی ۱۰۰ شناسه تست شود: ~۲۵ مورد true.

## 8. محدودیت‌ها و هشدارها (Limitations)
- در sandbox هیچ تغییر runtime از بیرون (API/داشبورد) وجود ندارد؛ تغییر پرچم = تغییر Config + اجرای جدید `bin/php`.
- درصدها روی bucket شخصی‌سازی‌شده‌اند نه تصادفی واقعی؛ با ۱۰ کاربر، ۲۵٪ ممکن است ۰ یا ۴۰٪ واقعی شود.
- هیچ حافظه‌ی مشترک بین Requestها نیست؛ overrides فقط در همان اجرای پروسه معتبرند و در FPM هر Request دوباره ارزیابی می‌شود.
- نام پرچم هرگز از ورودی کاربر گرفته نشود؛ پرچم ناشناخته false است (fail-safe) اما لاگ نکنید که کدام پرچم پرسیده شد — خودش اطلاعات داخلی است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] ارزیابی درصدی sticky است (crc32) و پرچم ناشناخته همیشه false برمی‌گرداند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.crc32.php
- https://www.php.net/manual/en/function.in-array.php
- https://www.php.net/manual/en/function.array-key-exists.php
- https://www.php.net/manual/en/function.array-map.php
- https://www.php.net/manual/en/function.var-export.php
