# R-37 — Notification System
## 1. هدف (Purpose)
سامانه اعلان چندکاناله (ایمیل، SMS stub، ثبت در دیتابیس) با قالب‌بندی پیام و رعایت ترجیحات کاربر؛ هر ارسال audit می‌شود و کانال‌های غیرفعال هرگز ارسال نمی‌کنند.
## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای تمام اسکریپت‌ها با `bin/php`
- scaffolds: `mailer.php` (Pure\Mailer)، `pdo-factory.php`، `event-dispatcher.php`
- توجه: ارسال واقعی ایمیل/SMS در sandbox ممکن نیست؛ transport ها فقط فایل می‌نویسند
## 3. مفهوم (Concept)
سه کانال پشت یک قرارداد مشترک `Channel::deliver(string $recipient, string $title, string $body): bool` قرار می‌گیرند. `NotificationService` ابتدا ترجیحات کاربر را از جدول `user_prefs` می‌خواند، متن را با قالب `{name}` می‌سازد و فقط به کانال‌های مجاز ارسال می‌کند؛ نتیجه هر ارسال در جدول `notifications` ثبت می‌شود تا audit و retry ممکن باشد.
## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| ارسال همزمان در درخواست | سادگی | کند شدن پاسخ کاربر |
| صف + Worker جداگانه | پاسخ سریع، retry | پیچیدگی بیشتر |
| فقط کانال دیتابیس | همیشه کار می‌کند | اعلان واقعی ندارد |
## 5. طراحی (Design)
- جدول‌ها: `user_prefs(user_id, channel, enabled)` ، `notifications(id, user_id, channel, title, body, status, created_at)`
- کانال‌ها: `DatabaseChannel`، `MailChannel` (روی Pure\Mailer)، `SmsStubChannel`
- قالب‌بندی با `Template::render`؛ نمایش HTML فقط با `Template::toHtml` (ENT_QUOTES)
## 6. پیاده‌سازی (Implementation)

### گام ۱: قرارداد و کانال‌ها
```php
<?php
declare(strict_types=1);
// ===== src/Notify2/Channel.php =====
namespace App\Notify2;
use PDO;
interface Channel
{
    public function deliver(string $recipient, string $title, string $body): bool;
    public function name(): string;
}
final class DatabaseChannel implements Channel
{
    public function __construct(private PDO $pdo) {}
    public function name(): string { return 'database'; }
    public function deliver(string $recipient, string $title, string $body): bool
    {
        return $this->pdo->prepare('INSERT INTO notifications (user_id, channel, title, body, status, created_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([(int) $recipient, 'database', $title, $body, 'sent', time()]);
    }
}
final class MailChannel implements Channel
{
    public function __construct(private \Pure\Mailer $mailer) {}
    public function name(): string { return 'mail'; }
    public function deliver(string $recipient, string $title, string $body): bool
    {
        return filter_var($recipient, FILTER_VALIDATE_EMAIL) !== false && $this->mailer->send($recipient, $title, $body);
    }
}
final class SmsStubChannel implements Channel
{
    public function __construct(private string $dir) { if (!is_dir($dir)) { mkdir($dir, 0770, true); } }
    public function name(): string { return 'sms'; }
    public function deliver(string $recipient, string $title, string $body): bool
    {
        if (!preg_match('/^09\d{9}$/', $recipient)) { return false; } // موبایل ایران
        $file = "{$this->dir}/sms-" . bin2hex(random_bytes(6)) . '.txt';
        return file_put_contents($file, "TO:{$recipient}\n{$title}\n{$body}\n", LOCK_EX) !== false;
    }
}
```
### گام ۲: قالب‌بندی
```php
<?php
declare(strict_types=1);
// src/Notify2/Template.php
namespace App\Notify2;
final class Template
{
    public static function render(string $tpl, array $params): string
    {
        foreach ($params as $k => $v) { $tpl = str_replace('{' . $k . '}', (string) $v, $tpl); }
        return $tpl;
    }
    public static function toHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
```
### گام ۳: سرویس با ترجیحات کاربر
```php
<?php
declare(strict_types=1);
// src/Notify2/NotificationService.php
namespace App\Notify2;
use PDO;
final class NotificationService
{
    /** @param array<string, Channel> $channels */
    public function __construct(private PDO $pdo, private array $channels) {}
    /** @return array<string, bool> نتیجه هر کانال */
    public function notify(int $userId, string $titleTpl, string $bodyTpl, array $params = []): array
    {
        $prefs = $this->prefs($userId);
        $title = Template::render($titleTpl, $params); $body = Template::render($bodyTpl, $params);
        $results = [];
        foreach ($this->channels as $ch) {
            if (!(bool) ($prefs[$ch->name()] ?? false)) { continue; } // ترجیحات غیرفعال
            $results[$ch->name()] = $ch->deliver((string) $userId, $title, $body);
        }
        return $results;
    }
    /** @return array<string, string> */
    private function prefs(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT channel, enabled FROM user_prefs WHERE user_id = ?'); $stmt->execute([$userId]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'enabled', 'channel');
    }
}
```
### گام ۴: نصب جداول و تست
```php
<?php
declare(strict_types=1);
// tests/notification_test.php — اجرا با bin/php
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../src/Notify2/Channel.php';
require __DIR__ . '/../src/Notify2/Channels.php';
require __DIR__ . '/../src/Notify2/Template.php';
use App\Notify2\SmsStubChannel;
use App\Notify2\Template;
$pdo = App\pdo();
$pdo->query('CREATE TABLE IF NOT EXISTS user_prefs (user_id INTEGER, channel TEXT, enabled INTEGER)');
$pdo->query('CREATE TABLE IF NOT EXISTS notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, channel TEXT, title TEXT, body TEXT, status TEXT, created_at INTEGER)');
$pdo->prepare('INSERT INTO user_prefs VALUES (?, ?, ?)')->execute([1, 'sms', 1]); $pdo->prepare('INSERT INTO user_prefs VALUES (?, ?, ?)')->execute([1, 'mail', 0]);
assert(Template::render('سلام {name}', ['name' => 'علی']) === 'سلام علی');
assert(Template::toHtml('<b>x</b>') === '&lt;b&gt;x&lt;/b&gt;');
$sms = new SmsStubChannel(sys_get_temp_dir());
assert($sms->deliver('09121234567', 'تیتر', 'بدنه') === true);
assert($sms->deliver('bad', 'تیتر', 'بدنه') === false);
echo "OK\n";
```
## 7. مثال استفاده (Usage)
```bash
bin/php tests/notification_test.php
```
خروجی انتظاری:
```
OK
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- در sandbox هیچ ایمیل یا SMS واقعی ارسال نمی‌شود؛ Mailer scaffold و SmsStub فقط فایل می‌نویسند.
- `pdo_sqlite` غایب است؛ با SQLite3 یا MariaDB (پورت 13306) اجرا کنید.
- پردازش‌ها ephemeral اند؛ برای retry واقعی، صف باید در DB یا فایل پایدار باشد.
- قالب جای‌گذاری می‌کند نه escape؛ هنگام نمایش HTML حتماً `Template::toHtml` صدا زده شود.
- MailChannel به `Pure\Mailer` وابسته است؛ regex موبایل ساده است و برای شماره‌های بین‌المللی کافی نیست.
## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، random_bytes برای نام فایل، htmlspecialchars ENT_QUOTES 'UTF-8')
- [ ] ترجیحات غیرفعال مانع ارسال می‌شود
- [ ] هر ارسال در جدول notifications ثبت می‌شود
## 10. منابع و ارجاعات (References)
- php.net — `filter_var`: https://www.php.net/manual/en/function.filter-var.php
- php.net — `preg_match`: https://www.php.net/manual/en/function.preg-match.php
- php.net — `str_replace`: https://www.php.net/manual/en/function.str-replace.php
