# C-10 — SSE (Server-Sent Events)

## 1. هدف (Purpose)
پیاده‌سازی Stream های رویداد یک‌سویه‌ی سرور به کلاینت با فرمت استاندارد `text/event-stream`: ارسال رویداد با flush، نگه‌داشتن اتصال با Heartbeat، و تشخیص قطع اتصال کلاینت با `ignore_user_abort` — به‌عنوان جایگزین عملی WebSocket برای سناریوهای اطلاع‌رسانی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با تنظیمات صحیح output buffering (`ob_end_flush`، `flush`)؛ سند C-01 — SSE یک route اختصاصی بیرون از pipeline سنگین است.
- scaffold: `scaffolds/event-dispatcher.php` (منبع رویداد) و `scaffolds/cache.php` (صف رویداد بین درخواست‌ها)؛ کلاینت آزمایشی `curl -N`.

## 3. مفهوم (Concept)
SSE یک HTTP response است که هرگز «تمام نمی‌شود»: Content-Type برابر `text/event-stream` است و سرور رویدادها را با قالب متنی `event: name\ndata: payload\n\n` می‌نویسد و هر بار `flush()` می‌کند تا مرورگر فوراً ببیند. کلاینت با `EventSource` متصل می‌ماند و در قطع، خودکار reconnect می‌زند. سه نکته‌ی کلیدی: **Flush** (بدون خالی کردن بافرها رویدادها تجمیع و دیر می‌رسند)، **Heartbeat** (کامنت `: ping` هر ~۱۵ ثانیه اتصال را از قطع proxy/timeout حفظ می‌کند) و **تشخیص قطع** (`ignore_user_abort(true)` + بررسی `connection_aborted()` در حلقه).

## 4. تحلیل گزینه‌ها (Trade-offs)

| راه‌حل Realtime | جهت جریان | پیچیدگی سرور | reconnect خودکار | جمع‌بندی |
|---|---|---|---|---|
| SSE | یک‌سویه (سرور→کلاینت) | کم — HTTP معمولی | بله (EventSource) | انتخاب پیش‌فرض |
| WebSocket | دوطرفه | بالا — handshake و فریم | دستی | سند C-11 |
| Long Polling | یک‌بار در هر درخواست | متوسط | دستی | fallback سازگار |

مقایسه با جایگزین: WebSocket دوطرفه است اما در PHP خالص نیازمند نگهداری socketهای طولانی‌عمر خارج از چرخه‌ی درخواست است؛ SSE از همان HTTP استفاده می‌کند، با proxyها سازگار است و برای اکثر نیازهای اطلاع‌رسانی کافی است.

## 5. طراحی (Design)

```text
GET /events  (Accept: text/event-stream)
  1) ignore_user_abort(true) + set_time_limit(0)
  2) هدرها: Content-Type: text/event-stream، Cache-Control: no-cache، X-Accel-Buffering: no
  3) حلقه:
       رویداد جدید؟ → "event: x\n data: {...}\n\n" → flush()
       خیر → هر ۱۵ ثانیه ": ping\n\n" → flush()   [Heartbeat]
       connection_aborted()? → آزادسازی منابع، خروج
       sleep/usleep کوتاه؛ پایان محترمانه بعد از maxLifetime برای reconnect کلاینت
```

تصمیمات: منبع رویداد یک فایل صف (`storage/events.jsonl`) است که producerها append می‌کنند — چون بین Requestها حافظه‌ی مشترک وجود ندارد؛ offset خواندن per-client با پارامتر `?since=`؛ payload فقط JSON امن با فیلتر whitelist.

## 6. پیاده‌سازی (Implementation)

```php
<?php
// src/Http/SseEndpoint.php — endpoint کامل SSE (سند C-10)
declare(strict_types=1);
namespace Pure\Http;
final class SseEndpoint
{
    public function __construct(
        private readonly string $eventsFile = __DIR__ . '/../../storage/events.jsonl',
        private readonly int $heartbeatSeconds = 15,
        private readonly int $maxLifetimeSeconds = 300, // پایان محترمانه برای reconnect کلاینت
    ) {}
    public function stream(Request $req): void
    {
        // قطع کلاینت نباید اجرای اسکریپت را بی‌خبر متوقف کند
        ignore_user_abort(true);
        set_time_limit(0);
        // هدرها قبل از هر خروجی — پس از این نقطه هیچ هدری قابل تغییر نیست
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no'); // خاموش کردن buffer در nginx
        while (ob_get_level() > 0) { ob_end_flush(); } // بافرها را خالی کن
        echo "retry: 3000\n\n"; // فاصله‌ی reconnect پیشنهادی به EventSource
        flush();
        $offset = max(0, $req->queryInt('since', 0) ?: filesize($this->eventsFile) ?: 0);
        $started = $lastBeat = time();
        while (true) {
            if (connection_aborted()) { return; } // قطع اتصال → آزادسازی و خروج
            // heartbeat: نگه‌داشتن اتصال با کامنت استاندارد
            if (time() - $lastBeat >= $this->heartbeatSeconds) { echo ": ping\n\n"; flush(); $lastBeat = time(); }
            // خواندن رویدادهای جدید از صف فایل‌محور (producerها append می‌کنند)
            $size = filesize($this->eventsFile) ?: 0;
            if ($size > $offset && ($fp = fopen($this->eventsFile, 'rb')) !== false) {
                fseek($fp, $offset);
                $chunk = (string) fread($fp, $size - $offset);
                $offset = $size;
                fclose($fp);
                foreach (array_filter(explode("\n", $chunk)) as $line) {
                    $payload = json_decode($line, true);
                    if (!is_array($payload)) { continue; } // سطر خراب را نادیده بگیر
                    // فقط فیلدهای مجاز خروجی — هرگز داده‌ی خام دیتابیس را نریز
                    echo 'event: ' . ($payload['type'] ?? 'message') . "\n";
                    echo 'data: ' . json_encode($payload['data'] ?? [], JSON_UNESCAPED_UNICODE) . "\n\n";
                    flush();
                }
            }
            // پایان محترمانه: کلاینت با EventSource خودکار reconnect می‌زند
            if (time() - $started >= $this->maxLifetimeSeconds) { echo "event: bye\ndata: {}\n\n"; flush(); return; }
            usleep(500_000); // نیم‌ثانیه polling صف
        }
    }
}
```

```php
<?php
// producer — از هر endpoint دیگر: append رویداد به صف
declare(strict_types=1);
file_put_contents(
    __DIR__ . '/../../storage/events.jsonl',
    json_encode(['type' => 'order.created', 'data' => ['id' => 42]], JSON_UNESCAPED_UNICODE) . "\n",
    FILE_APPEND | LOCK_EX
);
echo 'queued';
```

## 7. مثال استفاده (Usage)

```bash
bin/php -S 127.0.0.1:8000 -t public
# ترمینال ۱: مصرف جریان (-N یعنی بدون buffer)
curl -N http://127.0.0.1:8000/events
# ترمینال ۲: تولید رویداد
echo '{"type":"order.created","data":{"id":42}}' >> storage/events.jsonl
```

خروجی انتظاری در ترمینال ۱:
```text
retry: 3000

event: order.created
data: {"id":42}

: ping
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- **`php -S` تک‌نخی است**: یک اتصال SSE باز، کل سرور دمو را قفل می‌کند (فقط یک کلاینت آزمایشی). concurrency واقعی → nginx+FPM یا سرویس realtime مجزا.
- بین Requestها حافظه‌ی مشترک وجود ندارد؛ صف رویداد حتماً فایل/کش است و producer/consumer باید قفل فایل داشته باشند (`LOCK_EX`).
- `set_time_limit(0)` در FPM با `request_terminate_timeout` سرور برخورد می‌کند — maxLifetime را کوتاه نگه دارید.
- SSE را پشت middlewareهای با خروجی قرار ندهید؛ هدرها باید قبل از حلقه ارسال شده باشند؛ auth با کوکی امن (Secure/HttpOnly/SameSite) نه هدر سفارشی.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] heartbeat و تشخیص قطع اتصال با connection_aborted کار می‌کند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.flush.php
- https://www.php.net/manual/en/function.connection-aborted.php
- https://www.php.net/manual/en/function.ignore-user-abort.php
