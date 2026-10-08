# R-07 — Webhook Receiver

## 1. هدف (Purpose)
دریافت امن Webhook از سرویس‌های بیرونی در PHP خالص: تأیید امضای HMAC روی بدنه خام، تضمین Idempotency، قراردادن رویداد در صف برای پردازش نامتقارن و پاسخ‌دهی فوق‌سریع به فرستنده.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+؛ scaffoldها: `autoloader.php`، `request.php`، `response.php`، `router.php`، `queue.php`، `logger.php`.
- Secret مشترک با فرستنده؛ تولید با `random_bytes` و نگهداری در متغیر محیطی `WEBHOOK_SECRET`.
- پوشه پایدار `app/storage/idem` برای کلیدهای Idempotency.

## 3. مفهوم (Concept)
فرستنده هر payload را با `HMAC-SHA256(raw_body, secret)` امضا می‌کند و در `X-Signature: sha256=…` می‌فرستد. گیرنده بدنه **خام** را می‌خواند (امضا روی بایت‌های خام است، نه JSON پارس‌شده)، امضا را با `hash_equals` مقایسه می‌کند و در صورت صحت، رویداد را با کلید `X-Event-Id` در FileQueue می‌گذارد و در چند میلی‌ثانیه `202 Accepted` می‌دهد. Worker جداگانه از صف می‌خواند؛ تکرار همان event id با فایل exclusive-create نادیده گرفته می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | انتخاب |
| --- | --- | --- | --- |
| صف + پاسخ 202 | مقاوم، سریع، قابل Retry | نیاز به Worker جدا | ✅ |
| پردازش هم‌زمان در Request | ساده | Timeout فرستنده و تکرار پردازش | ❌ |
| IP Allowlist به‌تنهایی | سریع | شکننده (IPها عوض می‌شوند) | فقط مکمل |
| JWT در Header به‌جای HMAC | استاندارد | فرستنده‌ها معمولاً امضای ساده می‌خواهند | ❌ |

## 5. طراحی (Design)
جریان: `POST /webhooks/incoming → verify HMAC(raw) → [✗: 401] → [تکراری: 200 duplicate] → FileQueue.push → 202 (< 50ms)` و Worker: `pop → پردازش idempotent → ack/nack`. ساختار: `app/webhook/RawBody.php`، `Signature.php`، `Idempotency.php`، `Process.php`، `app/bin/worker.php` و `app/routes.php`.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — بدنه خام با سقف حجم و تأیید امضا
```php
<?php declare(strict_types=1); // app/webhook/RawBody.php
final class RawBody
{
    private const MAX = 262144; // 256KB
    public static function read(): ?string
    {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > self::MAX) return null;
        return (($body = file_get_contents('php://input')) === false || strlen($body) > self::MAX) ? null : $body;
    }
}
```
```php
<?php declare(strict_types=1); // app/webhook/Signature.php
final class Signature
{
    public static function verify(string $raw, ?string $header, string $secret): bool
    {
        if ($header === null || !str_starts_with($header, 'sha256=')) return false;
        return hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $header); // زمان-امن
    }
}
```

### گام ۲ — Idempotency با exclusive create
```php
<?php declare(strict_types=1); // app/webhook/Idempotency.php
final class Idempotency
{
    public function __construct(private string $dir) {}
    public function seen(string $eventId): bool
    {
        $f = $this->dir . '/' . hash('sha256', $eventId) . '.seen';
        if (is_file($f)) return true;
        $h = @fopen($f, 'x');            // فقط نخستین فراخوان برنده می‌شود
        if ($h === false) return true;   // ساخته شد بین check و create → تکرار
        fwrite($h, (string) time());
        fclose($h);
        return false;
    }
}
```

### گام ۳ — Endpoint دریافت و پاسخ سریع
```php
<?php declare(strict_types=1); // app/routes.php
$req = Pure\Http\Request::fromGlobals(); // ساخت از سوپرگلوبال‌ها
$log = new Pure\Logging\Logger(__DIR__ . '/storage/logs/app.log'); // Logger instance method است (سند C-44)
$queue = new Pure\Infra\FileQueue(__DIR__ . '/storage/queue/webhooks'); // صف فایل‌محور (سند C-48)
$router->post('/webhooks/incoming', function () use ($req, $log, $queue): Pure\Http\Response {
    $raw = RawBody::read();
    if ($raw === null) return Pure\Http\Response::json(['error' => 'payload_too_large'], 413);
    $secret = (string) getenv('WEBHOOK_SECRET');
    if ($secret === '' || !Signature::verify($raw, $req->header('X-Signature'), $secret)) {
        $log->warning('webhook_bad_signature'); // بدون محتوای payload
        return Pure\Http\Response::json(['error' => 'bad_signature'], 401);
    }
    $event = json_decode($raw, true);
    if (!is_array($event) || !isset($event['id'])) {
        return Pure\Http\Response::json(['error' => 'bad_payload'], 400);
    }
    if ((new Idempotency(__DIR__ . '/storage/idem'))->seen((string) $event['id'])) {
        return Pure\Http\Response::json(['ok' => true, 'duplicate' => true]); // 200
    }
    $queue->push(['received_at' => time(), 'event' => $event]);
    return Pure\Http\Response::json(['ok' => true, 'queued' => true], 202);
});
```

### گام ۴ — Worker پردازش نامتقارن
```php
<?php declare(strict_types=1); // app/bin/worker.php
require __DIR__ . '/../../scaffolds/autoloader.php';
require __DIR__ . '/../../scaffolds/queue.php';
require __DIR__ . '/../../scaffolds/logger.php';
$queue = new Pure\Infra\FileQueue(__DIR__ . '/../storage/queue/webhooks');
$log = new Pure\Logging\Logger(__DIR__ . '/../storage/logs/worker.log', 0);
while (true) {
    $job = $queue->reserve(); // برداشت اتمیک (rename) — null اگر صف خالی است؛ timeout ندارد
    if ($job === null) { usleep(500_000); continue; }
    try {
        Process::handle((array) $job['event']);   // باید idempotent باشد!
        $queue->complete($job);
    } catch (Throwable $e) {
        $log->error('webhook_process_fail', ['msg' => $e->getMessage()]);
        $queue->fail($job, 3); // تا ۳ تلاش خودکار به pending برمی‌گردد؛ بعد در failed/ می‌ماند
    }
}
```

### گام ۵ — پردازش Idempotent دامنه
```php
<?php declare(strict_types=1); // app/webhook/Process.php
final class Process
{
    public static function handle(array $event): void
    {
        // هر عملیات باید با event.id قابل تکرار باشد؛ UPSERT به‌جای INSERT، مثلاً
        // $st = $pdo->prepare('INSERT INTO orders (ext_id, amount) VALUES (:i, :a)
        //                      ON DUPLICATE KEY UPDATE amount = :a');
        (new Pure\Logging\Logger(__DIR__ . '/../storage/logs/app.log', 0))->info('webhook_processed', [
            'type' => (string) ($event['type'] ?? 'unknown'),
            'id'   => (string) ($event['id'] ?? ''),
        ]);
    }
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t app/public
bin/php app/bin/worker.php
BODY='{"id":"evt_1","type":"order.created"}'
SIG="sha256=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "$WEBHOOK_SECRET" -hex | cut -d' ' -f2)"
curl -s localhost:8080/webhooks/incoming -H "X-Signature: $SIG" -d "$BODY"
curl -s localhost:8080/webhooks/incoming -H "X-Signature: $SIG" -d "$BODY"   # تکرار
```
خروجی انتظاری: اولین ارسال `{"ok":true,"queued":true}` با 202؛ تکرار `{"ok":true,"duplicate":true}` با 200؛ امضای غلط → 401.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Idempotency فایل‌محور است؛ در پردازش‌های ephemeral باید پوشه storage پایدار باشد وگرنه کلیدها گم می‌شوند.
- `php -S` تک‌نخی است؛ اگر پاسخ کند باشد فرستنده Retry می‌کند — به همین دلیل پاسخ سریع + صف الزامی است.
- ترتیب رویدادها تضمین نمی‌شود و صف فایل قفل توزیع‌شده ندارد؛ Secret در env نگه دارید و هرگز commit نکنید؛ لاگ‌ها payload خام را شامل نمی‌شوند.
- تست فرستنده واقعی فقط با تونل موقت؛ اجرای همه‌چیز فقط با bin/php.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (hash_equals، سقف 256KB، Secret از env با random_bytes، لاگ بدون payload حساس)
- [ ] پاسخ به فرستنده فقط verify + enqueue است و پردازش Worker با event.id قابل تکرار است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/wrappers.php.php — جریان php://input
- https://www.php.net/manual/en/function.hash-hmac.php
