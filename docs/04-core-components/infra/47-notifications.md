# C-47 — Notification

## 1. هدف (Purpose)
سامانه‌ی اطلاع‌رسانی سبک با رابط واحد `Channel`: ارسال از طریق Mail، SMS (stub) و Database (رکورد درون‌برنامه‌ای) با صف‌بندی روی `FileQueue` (سند C-48) تا ارسال هرگز درون Request هم‌زمان انجام نشود. کد کامل `Notifier` + کانال‌ها ارائه می‌شود؛ ارجاع صف: `scaffolds/queue.php` و ارسال ایمیل: `scaffolds/mailer.php` (سند C-46).

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/queue.php` و `scaffolds/mailer.php` در `src/Pure/Infra/` و `src/Pure/Mail/`.
- جدول `notifications` با migration (سند C-16) برای کانال Database.
- آشنایی با صف فایل: `push/reserve/complete/fail` و Prepared Statement (سند S-48).
- sandbox: Worker با `bin/php` در هر نشست استارت می‌شود (پردازش‌ها ephemeral).

## 3. مفهوم (Concept)
- **Channel**: هر مقصد اطلاع‌رسانی یک کلاس با متد `send(array $envelope): bool` است؛ Notifier از جزئیات کانال بی‌خبر است (Dependency Inversion).
- **Envelope**: آرایه‌ی استاندارد `['event','title','body','user_id','to','data']` — هم روی صف می‌رود و هم در DB ثبت می‌شود.
- **صف‌بندی سبک**: `Notifier->dispatch()` فقط Job را در `FileQueue::push` می‌گذارد؛ Worker جداگانه کانال را صدا می‌زند و با `complete/fail` وضعیت را می‌بندد (Retry خودکار — سند C-48).
- **SMS stub و Database**: کانال SMS فعلاً فقط پیام را با ضد Log Injection ثبت می‌کند تا جایگاه درگاه مشخص بماند؛ کانال Database اعلان درون‌برنامه‌ای را با Prepared Statement ذخیره می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| ارسال هم‌زمان در Request | ساده | کندی پاسخ؛ شکست = خطای کاربر | رد |
| صف فایل + Worker | بدون وابستگی؛ قابل بازپخش | تاخیر تا اجرای Worker | انتخاب |
| صف DB | تراکنش با داده | قفل‌گذاری سنگین‌تر | جایگزین معتبر |
| سرویس خارجی (SMS/Email API) | مدیریت تحویل | وابستگی + کلید API | بعداً از همین Channel |

مقایسه با جایگزین: کتابخانه‌هایی مثل Notification مبتنی بر Symfony نه فقط وابستگی‌اند بلکه مدل رویداد سنگینی دارند؛ برای اپلیکیشن PHP خالص سه کانال با یک Interface کافی و شفاف‌تر است.

## 5. طراحی (Design)
```
App Code → Notifier.dispatch('order.shipped', env, 'sms')   ← فقط push به صف (سریع)
                 └→ FileQueue.push(['channel'=>'sms','envelope'=>...])
Worker (bin/php bin/worker.php)
   FileQueue.reserve → match(job['channel'])
        ├─ MailChannel      → Mailer->send (سند C-46)
        ├─ SmsChannel(stub) → log در storage/logs/sms.log
        └─ DatabaseChannel  → INSERT با PDO + Prepared Statement
   موفق → complete | شکست → fail (Retry تا ۳ بار → failed/)
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Notify;

use PDO;
use RuntimeException;

/** رابط مشترک همه‌ی کانال‌ها — envelope استاندارد: event/title/body/user_id/to */
interface Channel
{
    public function send(array $envelope): bool;
}

/** کانال ایمیل — ارسال با Mailer سند C-46 */
final class MailChannel implements Channel
{
    public function __construct(private readonly \Pure\Mail\Mailer $mailer) {}

    public function send(array $envelope): bool
    {
        $to = (string) ($envelope['to'] ?? '');
        if ($to === '') { throw new RuntimeException('mail channel needs "to"'); }
        return $this->mailer->send($to, (string) $envelope['title'],
            '<p>' . htmlspecialchars((string) $envelope['body'], ENT_QUOTES, 'UTF-8') . '</p>');
    }
}

/** کانال SMS — فعلاً stub: ثبت در فایل تا اتصال به درگاه */
final class SmsChannel implements Channel
{
    public function __construct(private readonly string $logFile) {}

    public function send(array $envelope): bool
    {   // TODO: اتصال به درگاه؛ فعلاً ضد Log Injection + ثبت JSON Lines
        $rec = ['ts' => date('c'), 'event' => $envelope['event'], 'user_id' => $envelope['user_id'],
            'title' => preg_replace('/[\x00-\x1F]/u', '', (string) $envelope['title'])];
        return file_put_contents($this->logFile, json_encode($rec, JSON_UNESCAPED_UNICODE) . PHP_EOL,
            FILE_APPEND | LOCK_EX) !== false;
    }
}

/** کانال دیتابیس — ذخیره‌ی اعلان درون‌برنامه‌ای با Prepared Statement */
final class DatabaseChannel implements Channel
{
    public function __construct(private readonly PDO $pdo) {}

    public function send(array $envelope): bool
    {
        $st = $this->pdo->prepare(
            'INSERT INTO notifications (user_id, event, title, body, created_at) VALUES (?, ?, ?, ?, ?)');
        return $st->execute([$envelope['user_id'], $envelope['event'],
            $envelope['title'], $envelope['body'], date('Y-m-d H:i:s')]);
    }
}

/** نماینده‌ی اصلی — dispatch فقط صف می‌کند؛ deliver در Worker اجرا می‌شود */
final class Notifier
{
    /** @param array<string, Channel> $channels نام کانال => پیاده‌سازی */
    public function __construct(private readonly \Pure\Infra\FileQueue $queue, private readonly array $channels) {}

    /** enqueue سبک: بدون I/O شبکه، پاسخ فوری به کاربر */
    public function dispatch(string $event, array $envelope, string $channel = 'database'): string
    {
        $envelope['event'] = $event;
        if (!isset($this->channels[$channel])) { throw new RuntimeException('unknown channel: ' . $channel); }
        return $this->queue->push(['channel' => $channel, 'envelope' => $envelope]);
    }

    /** پردازش یک Job در Worker — true یعنی موفق */
    public function deliver(array $job): bool
    {
        return $this->channels[(string) $job['channel']]->send((array) $job['envelope']);
    }
}
```

## 7. مثال استفاده (Usage)
```bash
$ bin/php -r '
require "scaffolds/queue.php"; require "scaffolds/mailer.php";
require "src/Pure/Notify/Notifier.php";
$n = new Pure\Notify\Notifier(new Pure\Infra\FileQueue("storage/queue"), [
    "mail" => new Pure\Notify\MailChannel(new Pure\Mail\Mailer()),
    "sms"  => new Pure\Notify\SmsChannel("storage/logs/sms.log"),
]);
echo $n->dispatch("order.shipped", ["user_id"=>7,"to"=>"u@example.com","title"=>"سفارش ارسال شد","body"=>"مرسوله ۴۵۶"], "sms"), "\n";
'
20240501103000123456-9ab01c2d
$ bin/php bin/worker.php    # در Worker: reserve → deliver → complete
# storage/logs/sms.log:
{"ts":"2024-05-01T10:30:05+00:00","event":"order.shipped","user_id":7,"title":"سفارش ارسال شد"}
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- در sandbox پردازش‌ها ephemeral هستند: Worker باید در همان نشستِ اجرای `bin/php` استارت شود و در پایان نشست می‌میرد؛ تضمین «یک‌بار ارسال» وجود ندارد (حداقل یک‌بار).
- کانال SMS واقعی ندارد؛ هرگز اعتبار درگاه را در کد یا Context لاگ نگذارید.
- توالی کانال‌ها (fan-out به چند مقصد) پشتیبانی نمی‌شود؛ برای آن چند push با کانال‌های مختلف صادر کنید.
- کانال Database به PDO نیاز دارد؛ اتصال حتماً با Prepared Statement (سند S-48) و اکشن‌های فقط-INSERT.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] همه‌ی کانال‌های ورودی‌محور از تزریق هدر/لاگ/SQL با اعتبارسنجی و Prepared Statement محافظت شده‌اند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.file-put-contents.php
- https://www.php.net/manual/en/function.json-encode.php
- https://www.php.net/manual/en/pdo.prepare.php
- https://www.php.net/manual/en/function.htmlspecialchars.php
