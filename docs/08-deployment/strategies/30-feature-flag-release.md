# D-30 — Feature Flag در Deploy

## 1. هدف (Purpose)
جداسازی Deploy از Release: کدِ نسخه جدید می‌تواند زودتر منتشر (Deploy) شود، اما قابلیت آن فقط با پرچم قابلیت (Feature Flag) برای درصدی از کاربران آزاد (Release) می‌شود. خاموش‌کردن یک قابلیت معیوب بدون Rollback کد، با یک Kill-Switch انجام می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- اسکلت `scaffolds/feature-flags.php` — کلاس `Pure\Infra\FeatureFlags` با API زیر:
  - سازنده: `new FeatureFlags(array $flags)` با تعریف `['enabled' => bool, 'percentage' => int, 'users' => list]`.
  - `enabled(string $name, array $context = []): bool` — زمینه‌ی `['user_id' => ...]`.
  - `overrideForTests(string $name, bool $enabled)` و `all(): array`.
- شناسه کاربر در دسترس (سشن) برای انتشار درصدی پایدار (`crc32(user_id) % 100`).
- اجرای اسکریپت‌ها با `bin/php`؛ بدون Composer و بدون وابستگی خارجی.

## 3. مفهوم (Concept)
Deploy یعنی رساندن کد به سرور؛ Release یعنی در معرض دید کاربر گذاشتن قابلیت. با پرچم، این دو مستقل می‌شوند:
- کد جدید پشت `if ($flags->enabled(...))` قرار می‌گیرد و با پرچم خاموش، بی‌اثر است.
- انتشار پله‌ای: ۰٪ → ۵٪ → ۲۵٪ → ۵۰٪ → ۱۰۰٪؛ در هر پله متریک‌ها رصد می‌شوند.
- Kill-Switch: ست‌کردن درصد صفر در فایل پرچم‌ها، بدون هیچ Deploy جدید.

پایداری تخصیص مهم است: یک کاربر همیشه در همان سهمیه می‌ماند (تخصیص بر پایه crc32، نه تصادفِ هر درخواست).

## 4. تحلیل گزینه‌ها (Trade-offs)
| روش فعال‌سازی | سرعت اثر | Rollback | ریسک | مناسب |
|---|---|---|---|---|
| Feature Flag فایل‌محور (این سند) | بعد از sync/نون‌کش | Kill-Switch فوری | کد شاخه‌ای | پیش‌فرض |
| Rollback کد کامل (D-27/D-28) | دقیقه‌ها | — | جابه‌جایی کل نسخه | باگ سیستمی |
| پیکربندی در دیتابیس | فوری | فوری | وابستگی DB در اوتاژ | پرچم‌های عملیاتی |
| Deploy جداگانه دو نسخه | کند | کند | نگهداری دو شاخه | نامناسب |

مقایسه با جایگزین: Rollback کد برای «قابلیت نامطلوب» سنگین و ریسکی است؛ پرچم همان نتیجه را با یک مقدار درصد می‌دهد. در عوض پرچم‌های فراموش‌شده انباشته می‌شوند — چرخه حذف الزامی است (بخش ۸).

## 5. طراحی (Design)
- `config/flags.json`: تنها منبع حقیقت پرچم‌ها (قابل‌ویرایش بدون Deploy کد).
- `flags.php` در روتِ اپ: خواندن JSON و ساخت یک نمونه‌ی `Pure\Infra\FeatureFlags` (Singleton سبک).
- `scripts/flag-set.php`: تغییر درصد/وضعیت یک پرچم با اعتبارسنجی و کد خروج مناسب.
- یکپارچگی با `scaffolds/cache.php`: کشِ تعریف پرچم‌ها با TTL کوتاه و کلید `flags:1`.

## 6. پیاده‌سازی (Implementation)
### 6.1 config/flags.json
```json
{
  "new_checkout": { "enabled": true,  "percentage": 5,  "users": [1, 7, 42] },
  "beta_search":  { "enabled": false, "percentage": 0,  "users": [] }
}
```

### 6.2 استفاده در کد (flags.php)
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/feature-flags.php';
use Pure\Infra\FeatureFlags;

$defs = json_decode(
    (string) file_get_contents(__DIR__ . '/flags.json'),
    true, 512, JSON_THROW_ON_ERROR
);
$flags = new FeatureFlags($defs);

$userId = (string) ($_SESSION['user_id'] ?? '');
if ($flags->enabled('new_checkout', ['user_id' => $userId])) {
    // مسیر Release جدید — فقط برای سهمیه فعال
} else {
    // مسیر پایدار فعلی
}
```

### 6.3 scripts/flag-set.php — پله‌بندی و Kill-Switch
```php
<?php
declare(strict_types=1);
/** استفاده: bin/php scripts/flag-set.php <flag> <0..100> */
$path = __DIR__ . '/../config/flags.json';
$name = (string) ($argv[1] ?? '');
$pct  = (int) ($argv[2] ?? -1);
if ($name === '' || $pct < 0 || $pct > 100) {
    fwrite(STDERR, "استفاده: flag-set.php <flag> <0..100>\n");
    exit(2);
}
$flags = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
if (!isset($flags[$name])) {
    fwrite(STDERR, "پرچم ناشناخته: {$name}\n");
    exit(1);
}
$flags[$name]['percentage'] = $pct;
$flags[$name]['enabled']    = $pct > 0;
file_put_contents(
    $path,
    json_encode($flags, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
    LOCK_EX
);
echo "OK {$name} => {$pct}%\n";
```

## 7. مثال استفاده (Usage)
```bash
bin/php scripts/flag-set.php new_checkout 5     # OK new_checkout => 5%
bin/php scripts/flag-set.php new_checkout 25    # پله بعدی پس از رصد متریک
bin/php scripts/flag-set.php new_checkout 0     # Kill-Switch فوری
bin/php scripts/test-runner.php                 # تست‌ها با overrideForTests
```
خروجی انتظاری: هر فرمان `OK <name> => <p>%` با کد خروج ۰؛ درخواست‌های کاربرانِ خارج از سهمیه مسیر پایدار را می‌بینند و تخصیص برای هر کاربر پایدار می‌ماند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- پرچم‌های فراموش‌شده بدهی فنی می‌سازند؛ سقف عملی: هر پرچم حداکثر یک چرخه انتشار عمر کند.
- اگر پرچم‌ها کش شده‌اند (scaffolds/cache.php)، پس از تغییر، `flushPrefix('flags')` یا TTL کوتاه.
- opcache فقط فایل‌های PHP را کش می‌کند نه JSON؛ ویرایش `flags.json` اثر فوری دارد — مگر اینکه تعریف پرچم‌ها داخل فایل PHP درج شده باشد.
- تعداد شاخه‌های پرچمی را محدود کنید (ترجیحاً boolean)، وگرنه ترکیب‌های تست انفجاری می‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (پرچم فقط مسیر کد را عوض می‌کند و دسترسی را دور نمی‌زند)
- [ ] تخصیص درصدی برای هر کاربر پایدار است (crc32)
- [ ] Kill-Switch یک‌فرمانی و بدون Deploy آزموده شده

## 10. منابع و ارجاعات (References)
- php.net — crc32 و توابع رشته‌ای: https://www.php.net/manual/en/function.crc32.php
- php.net — JSON_THROW_ON_ERROR و json_decode: https://www.php.net/manual/en/function.json-decode.php
- nginx.org — برای خودِ Deploy ربطی ندارد؛ مرجع وب‌سرور: https://nginx.org/en/docs/
