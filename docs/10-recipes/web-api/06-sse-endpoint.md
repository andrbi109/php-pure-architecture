# R-06 — SSE Endpoint

## 1. هدف (Purpose)
ساخت یک Endpoint Server-Sent Events در PHP خالص: ارسال جریانی رویدادها، Heartbeat دوره‌ای، پشتیبانی Reconnect با Last-Event-ID و مدیریت تمیز قطع اتصال کلاینت.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+؛ scaffoldها: `autoloader.php`، `request.php`، `response.php`، `logger.php`.
- درک Bufferهای خروجی PHP (`ob_*`) و `flush`؛ کلاینت با `EventSource` برای تست.

## 3. مفهوم (Concept)
SSE اتصال HTTP را باز نگه می‌دارد و پاسخ با `Content-Type: text/event-stream` به‌صورت chunk رشته‌ای می‌فرستد. هر رویداد بلوکی `id/event/data` است و با یک خط خالی تمام می‌شود. کلاینت `EventSource` خودکار reconnect می‌کند و آخرین `id` را در هدر `Last-Event-ID` می‌فرستد؛ سرور با آن رویدادهای ازدست‌رفته را بازمی‌فرستد. Heartbeat (خط comment با `: ping`) اتصال را از Time-out پروکسی‌ها نجات می‌دهد و قطع اتصال با `connection_aborted()` تشخیص داده می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | انتخاب |
| --- | --- | --- | --- |
| SSE با PHP خام | صفر وابستگی؛ پیاده‌سازی کوتاه | یک Thread به‌ازای هر اتصال | ✅ |
| WebSocket | ارتباط دوطرفه کامل | نیازمند سرور جدا؛ خارج از هدف | ❌ |
| Polling دوره‌ای | ساده برای بار کم | تأخیر و درخواست‌های اضافه | — |

## 5. طراحی (Design)
جریان: `GET /sse → هدرهای event-stream → (بازارسالی missed بر اساس Last-Event-ID) → حلقه {event یا Heartbeat هر ۱۵ ثانیه} → goodbye پس از قطع`. ساختار: `app/sse/SseStream.php`، `app/sse/EventLog.php` و `app/routes.php`؛ هر رویداد بلوک `id/event/data` + خط خالی است.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — هدرهای SSE، غیرفعال‌سازی Buffer و ارسال رویداد
```php
<?php declare(strict_types=1); // app/sse/SseStream.php
final class SseStream
{
    private int $lastId = 0;
    public function start(): void
    {
        ignore_user_abort(false); set_time_limit(300);
        while (ob_get_level() > 0) { ob_end_flush(); }   // پاک‌سازی کامل بافرها
        header('Content-Type: text/event-stream; charset=UTF-8');
        header('Cache-Control: no-cache'); header('X-Accel-Buffering: no');
        header('Connection: keep-alive');
        echo ": connected\n\n";
        flush();
    }
    public function event(string $type, array $data, ?int $id = null): bool
    {
        if ($id !== null) { $this->lastId = $id; echo "id: $id\n"; }
        echo "event: $type\n";
        foreach (explode("\n", (string) json_encode($data, JSON_UNESCAPED_UNICODE)) as $line) {
            echo "data: $line\n";                        // data چندخطی پشتیبانی می‌شود
        }
        echo "\n"; flush();                                  // خط خالی = پایان رویداد
        return !connection_aborted();
    }
}
```

### گام ۲ — حلقه اصلی، Heartbeat، قطع و Reconnect
```php
<?php declare(strict_types=1); // داخل SseStream
public function run(int $maxSeconds = 240): void
{
    $start = time();
    $lastBeat = 0;
    $n = max(0, $this->lastId);
    while (!connection_aborted() && (time() - $start) < $maxSeconds) {
        if (time() - $lastBeat >= 15) {
            echo ': ping ' . time() . "\n\n";            // Heartbeat ضد Time-out پروکسی
            flush(); $lastBeat = time();
            continue;
        }
        if ($this->hasUpdate() && !$this->event('tick', ['t' => time(), 'n' => $n + 1], ++$n)) break;
        usleep(500_000);                                 // نیم‌ثانیه
    }
    $this->goodbye();
}
private function hasUpdate(): bool { return (time() % 10) === 0; } // در عمل: چک صف/DB
private function goodbye(): void
{
    echo "event: bye\ndata: {\"ok\":true}\n\n";
    flush();
    // Logger instance method است (سند C-44)؛ در کلاس واقعی به‌صورت وابستگی تزریق شود
    (new Pure\Logging\Logger(__DIR__ . '/../storage/logs/sse.log', 0))->info('sse_closed', ['last_id' => $this->lastId]);
}
```
```php
<?php declare(strict_types=1); // app/sse/EventLog.php
final class EventLog
{
    public function missedSince(int $lastId): array
    {
        $f = __DIR__ . '/../../storage/sse/events.jsonl';
        if (!is_file($f)) return [];
        $out = [];
        foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $e = json_decode($line, true);
            if (is_array($e) && (int) ($e['id'] ?? 0) > $lastId) $out[] = $e;
        }
        return $out;
    }
}
```
```php
<?php declare(strict_types=1); // اتصال در Endpoint
$lastId = (int) ($req->header('Last-Event-ID') ?? $req->queryInt('lastId'));
foreach ((new EventLog())->missedSince($lastId) as $e) {
    $stream->event((string) $e['type'], (array) $e['data'], (int) $e['id']);
}
```

### گام ۳ — Endpoint و کلاینت مرجع
```php
<?php declare(strict_types=1); // app/routes.php
$router->get('/sse', function () use ($req): never {
    $stream = new SseStream();
    $stream->start();
    // بازارسالی missed بر اساس Last-Event-ID با EventLog::missedSince()
    $stream->run();
    exit;
});
```
```html
<script>
const es = new EventSource('/sse');
es.addEventListener('tick', e => console.log('tick', e.data, 'lastId', e.lastEventId));
es.addEventListener('bye', () => es.close());
es.onerror = () => console.log('reconnecting…'); // EventSource خودکار reconnect می‌کند
</script>
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t app/public
curl -N localhost:8080/sse     # در ترمینال دوم
```
خروجی انتظاری:
```
: connected

: ping 1730000000

event: tick
data: {"t":1730000010,"n":1}

event: bye
data: {"ok":true}
```
با `Ctrl+C` در کلاینت، سرور قطع را تشخیص می‌دهد و لاگ `sse_closed` ثبت می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- ⚠️ `php -S` **تک‌نخی** است؛ یک اتصال SSE طولانی همه درخواست‌های دیگر را قفل می‌کند — فقط برای دمو تک‌کلاینت.
- HTTP/1.1 مرورگر فقط ~۶ اتصال موازی per-origin دارد؛ تب‌های زیاد SSE را بلاک می‌کنند.
- پردازش‌ها ephemeral هستند؛ لاگ رویدادها را روی دیسک پایدار نگه دارید نه حافظه.
- تونل موقت ممکن است پاسخ را بافر کند (`X-Accel-Buffering: no` را حذف نکنید)؛ اجرای همه‌چیز فقط با bin/php و `set_time_limit` هم‌اندازه maxSeconds.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (سقف زمان اتصال، نبود داده حساس در commentها، خروجی JSON یونیکد-امن)
- [ ] Heartbeat ≤ ۱۵ ثانیه، پاک‌سازی پس از قطع و Reconnect بدون ازدست‌دادن رویداد

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.flush.php
- https://www.php.net/manual/en/function.connection-aborted.php
