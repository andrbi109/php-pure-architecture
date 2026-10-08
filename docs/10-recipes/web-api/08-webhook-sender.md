# R-08 — Webhook Sender

## 1. هدف (Purpose)
ارسال قابل‌اعتماد Webhook به Endpointهای ثبت‌شده در PHP خالص: ثبت مشترک با Secret اختصاصی، امضای HMAC، ارسال با HttpClient، Retry با Backoff نمایی + Jitter و لاگ کامل Delivery.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با cURL؛ scaffoldها: `autoloader.php`، `http-client.php`، `queue.php`، `logger.php`، `ulid.php`، `mutex.php`.
- جداول `webhook_endpoints(url, secret, topics, active)` و `webhook_deliveries` در MariaDB (پورت 13306) و یک Endpoint گیرنده فعال (مثلاً R-07).

## 3. مفهوم (Concept)
هر Endpoint ثبت‌شده یک Secret اختصاصی (خروجی `random_bytes`) می‌گیرد که فقط هش آن در DB ذخیره می‌شود. Sender بار را JSON می‌کند، امضای `X-Signature: sha256=HMAC(raw, secret)` و شناسه `X-Event-Id` (Ulid) می‌فرستد. ارسال ناموفق (خطای شبکه یا 5xx) با Backoff نمایی + Jitter به صف Retry می‌رود؛ هر تلاش در Delivery Log ثبت می‌شود و پس از ۶ تلاش ناموفق، Endpoint غیرفعال (dead) می‌شود تا صف آلوده نشود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | انتخاب |
| --- | --- | --- | --- |
| صف + Worker Retry | مقاوم؛ Request سریع آزاد می‌شود | تأخیر در پردازش | ✅ |
| ارسال هم‌زمان در Request | ساده | بلاک کاربر؛ بدون Retry | ❌ |
| Cron برای Retry | ساده‌ترین Worker | دقت زمانی کم | مکمل |
| ارسال بدون امضا | — | جعل رویداد توسط مهاجم | ❌ |

## 5. طراحی (Design)
جریان: `رویداد دامنه → Sender.enqueue → FileQueue(outbound) → Worker: pop → POST + X-Signature + X-Event-Id → [2xx: log(delivered)+ack | خطا: later(2^attempt ± jitter) | attempt≥6: disable+log(dead)]`. ساختار: `app/webhook/EndpointRegistry.php`، `WebhookSender.php`، `Delivery.php`، `Backoff.php` و `app/bin/sender-worker.php`.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — ثبت Endpoint و Secret
```php
<?php declare(strict_types=1); // app/webhook/EndpointRegistry.php
final class EndpointRegistry
{
    public function __construct(private \PDO $pdo) {}
    public function register(string $url, array $topics): array
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || str_starts_with($url, 'http://')) {
            throw new InvalidArgumentException('فقط آدرس HTTPS مجاز است');
        }
        $secret = bin2hex(random_bytes(32));          // فقط یک‌بار نمایش داده می‌شود
        $this->pdo->prepare('INSERT INTO webhook_endpoints (url, secret, topics, active)
             VALUES (:u, :s, :t, 1)')->execute(['u' => $url, 's' => hash('sha256', $secret), 't' => implode(',', $topics)]);
        return ['id' => (int) $this->pdo->lastInsertId(), 'secret' => $secret];
    }
    public function findForTopic(string $topic): ?array
    {
        $st = $this->pdo->prepare('SELECT id, url, secret, active FROM webhook_endpoints WHERE topics LIKE :t AND active = 1 LIMIT 1');
        $st->execute(['t' => "%$topic%"]);
        return $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    }
}
```

### گام ۲ — امضا، Payload و ورود به صف
```php
<?php declare(strict_types=1); // app/webhook/WebhookSender.php
final class WebhookSender
{
    public function sign(string $raw, string $storedSecretHash): string
    {
        // امضا روی همان مقدار ذخیره‌شده (sha256)؛ گیرنده همان مقدار را می‌داند
        return 'sha256=' . hash_hmac('sha256', $raw, $storedSecretHash);
    }
    public function enqueue(string $topic, array $data): string
    {
        $eventId = Pure\Utils\Ulid::ulid(); // API واقعی scaffold: ulid() (سند C-43)
        // FileQueue کلاس instance است (سند C-48): new FileQueue(dir) سپس push/reserve/complete/fail
        $queue = new Pure\Infra\FileQueue(__DIR__ . '/../storage/queue/outbound');
        $queue->push(['event_id' => $eventId, 'topic' => $topic,
            'raw' => (string) json_encode(['id' => $eventId, 'topic' => $topic, 'data' => $data, 'ts' => time()], JSON_UNESCAPED_UNICODE)]);
        return $eventId;
    }
}
```

### گام ۳ — ارسال با HttpClient و Backoff نمایی + Jitter
```php
<?php declare(strict_types=1); // app/webhook/Delivery.php
final class Delivery
{
    /** @return array{ok:bool,status:int} */
    public function __invoke(array $job, array $endpoint): array
    {
        // امضای واقعی سازنده: timeoutSeconds:int (سند C-06) — post(url, opts) با opts['body']/['headers']
        $client = new Pure\Http\HttpClient(timeoutSeconds: 5);
        $res = $client->post($endpoint['url'], [
            'body' => $job['raw'],
            'headers' => ['Content-Type: application/json', 'X-Event-Id: ' . $job['event_id'],
                'X-Signature: ' . (new WebhookSender())->sign($job['raw'], $endpoint['secret'])],
        ]);
        $status = $res->status();
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status];
    }
}
```
```php
<?php declare(strict_types=1); // app/webhook/Backoff.php
final class Backoff
{
    public static function delaySeconds(int $attempt, int $base = 2, int $cap = 300): int
    {
        $exp = min($cap, $base ** max(1, $attempt));               // 2,4,8,16,32…
        return random_int((int) ($exp * 0.8), (int) ($exp * 1.2)); // Jitter ضد Thundering Herd
    }
}
```

### گام ۴ — Worker تحویل، Retry و Delivery Log
```php
<?php declare(strict_types=1); // app/bin/sender-worker.php
foreach (['autoloader', 'queue', 'logger'] as $s) require __DIR__ . "/../../scaffolds/$s.php";
$queue = new Pure\Infra\FileQueue(__DIR__ . '/../storage/queue/outbound');
$log = new Pure\Logging\Logger(__DIR__ . '/../storage/logs/sender.log', 0);
$registry = new EndpointRegistry($pdo);
while (true) {
    $job = $queue->reserve();                    // برداشت اتمیک (rename) — null اگر صف خالی است
    if ($job === null) { usleep(500_000); continue; }
    $endpoint = $registry->findForTopic((string) $job['topic']);
    if ($endpoint === null || (int) $endpoint['active'] !== 1) { $queue->complete($job); continue; }
    $out = (new Delivery())($job, $endpoint);
    $log->info('delivery', ['event' => $job['event_id'], 'status' => $out['status']]);
    if ($out['ok']) {
        $registry->logDelivery((string) $job['event_id'], $out['status'], 'delivered');
        $queue->complete($job);
        continue;
    }
    // FileQueue زمان‌بندی‌شده (later) ندارد؛ backoff نمایی + Jitter به‌صورت صبر فعال worker
    // اعمال می‌شود و fail() خودش تا ۶ تلاش کار را به pending برمی‌گرداند (شمارش با _attempts).
    usleep(Backoff::delaySeconds((int) ($job['_attempts'] ?? 1)) * 1_000_000);
    if (!$queue->fail($job, 6)) {               // تلاش‌ها تمام شد → کار در failed/ می‌ماند
        $registry->disable((int) $endpoint['id']); // Endpoint خراب → قطع
        $registry->logDelivery((string) $job['event_id'], $out['status'], 'dead');
        continue;
    }
    $registry->logDelivery((string) $job['event_id'], $out['status'], 'retry');
}
```
```php
<?php declare(strict_types=1); // داخل EndpointRegistry
public function logDelivery(string $eventId, int $status, string $state): void
{
    $this->pdo->prepare('INSERT INTO webhook_deliveries (event_id, status, state, created_at)
         VALUES (:e, :s, :t, NOW())')->execute(['e' => $eventId, 's' => $status, 't' => $state]);
}
public function disable(int $id): void
{
    $this->pdo->prepare('UPDATE webhook_endpoints SET active = 0 WHERE id = :i')->execute(['i' => $id]);
}```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t app/public
bin/php app/bin/sender-worker.php
bin/php -r 'require "app/bootstrap.php"; (new WebhookSender())->enqueue("order.created", ["id" => 42]);'
```
خروجی انتظاری لاگ Worker: `info: delivery {"event":"01J…","status":200}` → delivered؛ `status:500` → retry پس از 2±jitter ثانیه؛ پس از ۶ تلاش ناموفق state برابر `dead` و Endpoint با `active=0` غیرفعال می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- فقط HTTPS مقصد مجاز است (VERIFY_PEER روشن)؛ صف فایل قفل توزیع‌شده ندارد — برای چند Worker هم‌زمان ابتدا FileMutex را قفل کنید.
- `pdo_sqlite` غایب است؛ از کلاس SQLite3 یا MariaDB کاربر-فضا روی پورت 13306 استفاده کنید.
- پردازش‌ها ephemeral هستند؛ اگر Worker بین pop و ack بمیرد پیام دوباره تحویل می‌شود — گیرنده‌ها باید idempotent باشند.
- `php -S` تک‌نخی و تست Endpoint محلی فقط با تونل موقت؛ اجرای همه‌چیز فقط با bin/php.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes برای Secret، امضای HMAC، فقط HTTPS، Secret هش‌شده در DB)
- [ ] Backoff نمایی + Jitter با سقف ۳۰۰ ثانیه و Delivery Log برای هر تلاش (delivered/retry/dead)

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-hmac.php
- https://www.php.net/manual/en/function.random-int.php
