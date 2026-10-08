# R-32 — Branch by Abstraction
## 1. هدف (Purpose)
جدا کردن تغییرات بزرگ در کد Legacy بدون branch طولانی در VCS؛ با معرفی یک Interface روی پیاده‌سازی قدیم، افزودن پیاده‌سازی جدید، سوییچ تدریجی با config و در نهایت حذف کامل کد قدیم.
## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای تمام اسکریپت‌ها با `bin/php`
- scaffolds: `mailer.php`، `event-dispatcher.php`، `config.php`
- فهرست نقاط فراخوانی کد قدیم در پروژه
## 3. مفهوم (Concept)
به‌جای branch طولانی در Git که merge آن کابوس است، «branch درون کد» می‌سازیم: ابتدا قراردادی مثل `Notifier` تعریف می‌کنیم، پیاده‌سازی قدیم را زیر آن Adapter می‌کنیم، بعد پیاده‌سازی جدید را کنارش می‌نویسیم. سوییچ از طریق config انجام می‌شود و فراخوان‌ها هیچ تغییری نمی‌کنند؛ پس از پایداری کامل، Adapter قدیم حذف می‌شود.
## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| Branch طولانی VCS | ایزوله کامل | Merge دردناک، انتشار دیرهنگام |
| Feature Flag | سوییچ لحظه‌ای | کد شلوغ با شرط‌های پراکنده |
| Branch by Abstraction | انتشار مستمر، ریسک کم | هزینه اولیه ساخت Interface |
## 5. طراحی (Design)
- `Notifier` (Interface): قرارداد `send(string $to, string $message): bool`
- `LegacyMailerAdapter`: پیاده‌سازی قدیم زیر قرارداد جدید پنهان می‌شود
- `QueueNotifier`: پیاده‌سازی جدید با نوشتن job در صف فایل؛ سوییچ با Factory و `match`
## 6. پیاده‌سازی (Implementation)

### گام ۱: تعریف Abstraction
```php
<?php
declare(strict_types=1);
// src/Notify/Notifier.php
namespace App\Notify;
interface Notifier
{
    /** @return bool موفقیت ارسال */
    public function send(string $to, string $message): bool;
}
```
### گام ۲: Adapter روی پیاده‌سازی قدیم
```php
<?php
declare(strict_types=1);
// src/Notify/LegacyMailerAdapter.php
namespace App\Notify;
/** پیاده‌سازی قدیم (تابع سراسری legacy_mail_send) زیر قرارداد جدید پنهان می‌شود */
final class LegacyMailerAdapter implements Notifier
{
    public function send(string $to, string $message): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        return legacy_mail_send($to, $message); // کد قدیم دست‌نخورده
    }
}
```
### گام ۳: پیاده‌سازی جدید
```php
<?php
declare(strict_types=1);
// src/Notify/QueueNotifier.php
namespace App\Notify;
final class QueueNotifier implements Notifier
{
    public function __construct(private string $dir)
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
    }
    public function send(string $to, string $message): bool
    {
        if ($to === '' || $message === '') {
            return false;
        }
        $id = bin2hex(random_bytes(8));
        $job = ['id' => $id, 'to' => $to, 'message' => $message, 'at' => time()];
        $json = json_encode($job, JSON_THROW_ON_ERROR);
        return file_put_contents("{$this->dir}/job-{$id}.json", $json, LOCK_EX) !== false;
    }
}
```
### گام ۴: Factory و سوییچ تدریجی
```php
<?php
declare(strict_types=1);
// src/Notify/NotifierFactory.php
namespace App\Notify;
final class NotifierFactory
{
    public static function make(string $driver): Notifier
    {
        return match ($driver) {
            'legacy' => new LegacyMailerAdapter(),
            'queue' => new QueueNotifier(sys_get_temp_dir() . '/notify-jobs'),
            default => throw new InvalidArgumentException('درایور نامعتبر'),
        };
    }
}
```
### گام ۵: تست و حذف قدیم
```php
<?php
declare(strict_types=1);
// tests/branch_abstraction_test.php — اجرا با bin/php
require __DIR__ . '/../src/Notify/Notifier.php';
require __DIR__ . '/../src/Notify/QueueNotifier.php';
require __DIR__ . '/../src/Notify/NotifierFactory.php';
use App\Notify\NotifierFactory;

/** شبیه‌سازی تابع قدیم؛ در پروژه واقعی در Legacy وجود دارد */
function legacy_mail_send(string $to, string $msg): bool
{
    return true;
}

$n = NotifierFactory::make('queue');
assert($n->send('user@example.com', 'سلام') === true);
assert($n->send('', 'خالی') === false);
echo "OK\n";
```
## 7. مثال استفاده (Usage)
```bash
bin/php tests/branch_abstraction_test.php
```
خروجی انتظاری:
```
OK
```
مسیر سوییچ: `legacy` → تست سایه (هر دو فعال، مقایسه نتیجه) → `queue` → حذف `LegacyMailerAdapter`.
## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` در sandbox غایب است؛ لاگ سوییچ درایور را در SQLite3 یا MariaDB (پورت 13306) بنویسید.
- `php -S` تک‌نخی است؛ QueueNotifier فقط فایل می‌نویسد و ارسال واقعی به Consumer جدا نیاز دارد.
- پردازش‌ها ephemeral اند؛ jobهای صف پس از مصرف باید حذف یا آرشیو شوند.
- تا حذف کامل Adapter قدیم، دو مسیر کد باید تست شوند وگرنه پوشش ناقص می‌ماند.
- محتوای پیام قبل از نمایش HTML با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` پاک شود.
- حذف قدیم را در یک commit مستقل انجام دهید تا بازگشت آسان باشد.
## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (اعتبارسنجی ورودی با filter_var، random_bytes برای شناسه job)
- [ ] Interface تنها نقطه وابستگی فراخوان‌هاست
- [ ] حذف پیاده‌سازی قدیم بدون تغییر فراخوان‌ها ممکن است
## 10. منابع و ارجاعات (References)
- php.net — Interfaces: https://www.php.net/manual/en/language.oop5.interfaces.php
- php.net — `match`: https://www.php.net/manual/en/control-structures.match.php
- php.net — `random_bytes`: https://www.php.net/manual/en/function.random-bytes.php
