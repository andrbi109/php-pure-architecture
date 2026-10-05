# C-11 — WebSocket سبک / جایگزین Polling

## 1. هدف (Purpose)
نمایش مرزهای واقعی PHP خالص در realtime: پیاده‌سازی حداقلی و آموزشی WebSocket handshake با `stream_socket_server`، و پس از آن صراحت درباره‌ی محدودیت‌های جدی این مسیر و توصیه‌ی عملی به SSE (سند C-10) یا Long Polling به‌عنوان جایگزین مناسب پروژه.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با extensions استاندارد stream/sockets (`stream_socket_server`).
- سند C-10 (SSE) — جایگزین پیشنهادی؛ سند C-05 (Pipeline) — الگوی mental مشترک.
- scaffold: `scaffolds/cli-runner.php` (اجرای سرور socket به‌صورت فرآیند CLI)، `scaffolds/logger.php`.
- شناخت RFC 6455 فقط در سطح مفهومی؛ کد این سند کامل نیست و «کد حداقلی» است.

## 3. مفهوم (Concept)
WebSocket پس از یک handshake HTTP با هدر `Upgrade: websocket` به یک اتصال TCP بلندمدت دوطرفه تبدیل می‌شود و فریم‌ها را با پروتکل ماسک‌دار خودش جابه‌جا می‌کند. handshake ساده است (کلید تصادفی کلاینت + محاسبه‌ی `Sec-WebSocket-Accept` با SHA-1 و رشته‌ی جادویی)، اما **ادامه‌ی ماجرا در PHP خالص دشوار است**: فریم‌گذاری، پینگ/پنگ، ماسک‌زدن، و نگهداری هزاران اتصال هم‌زمان باید به‌صورت دستی و با حلقه‌ی `stream_select` مدیریت شود؛ چیزی که سرویس‌های حرفه‌ای مثل nginx، Swoole یا سرویس‌های realtime برای آن ساخته شده‌اند. بنابراین قرارداد این مخزن: handshake برای فهم و دمو، و **انتخاب عملی برای production: SSE یا Long Polling**.

## 4. تحلیل گزینه‌ها (Trade-offs)

| معیار | WebSocket | SSE | Long Polling |
|---|---|---|---|
| جهت جریان | دوطرفه | یک‌سویه (سرور→کلاینت) | پاسخ به‌هنگام، سپس درخواست مجدد |
| زیرساخت PHP خالص | حلقه‌ی select + فریم‌گذاری دستی | HTTP معمولی | HTTP معمولی |
| پیچیدگی پیاده‌سازی | بالا | کم | متوسط |
| سازگاری با proxy/load balancer | نیاز به تنظیم Upgrade | عالی | عالی |
| reconnect خودکار کلاینت | دستی | بuiltin EventSource | دستی |
| مناسب این مخزن | ❌ (فقط آموزشی) | ✅ پیش‌فرض | ✅ fallback |

مقایسه با جایگزین: برای «نوتیفیکیشن»ها SSE همه‌چیز را با یک HTTP ساده می‌دهد؛ Long Polling وقتی SSE پشتیبانی نشود (شبکه‌های قدیمی) بهترین fallback است؛ WebSocket فقط وقتی منطقی است که دوطرفگی واقعی (چت پرترافیک، بازی) و یک runtime مناسب (nginx+proxy به سرویس WS یا کار با sockets از CLI) داشته باشید.

## 5. طراحی (Design)

```text
[CLI Process] bin/php websocket-server.php
  stream_socket_server('tcp://127.0.0.1:8080')
     │ حلقه‌ی accept + stream_select (زمان‌بندی ۱ ثانیه)
     │ هر کلاینت state: handshake_done?
     ├─ داده‌ی خام HTTP شامل "Upgrade: websocket"؟
     │    → Sec-WebSocket-Accept = base64(sha1(key + GUID))
     │    → "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\n..."
     └─ پس از handshake: فریم متنopcode 0x1) → بدون ماسک سرور، ارسال echo
محدودیت‌های ساختاری:
  - هر فرآیند PHP یک حلقه‌ی تک‌نخی دارد؛ هزاران اتصال = exhaustion منابع
  - timeout پیش‌فرض/محدودیت‌های request-محور PHP برای اتصال بلندمدت طراحی نشده‌اند
  - پاسخ HTTP معمولی (SSE/Polling) با همه‌ی زیرساخت فعلی سازگار است
```

تصمیمات:
- سرور WS فقط از CLI اجرا می‌شود (`bin/php websocket-server.php`) و هرگز داخل Front Controller — چرخه‌ی درخواست HTTP برای اتصال بلندمدت طراحی نشده است.
- echo ساده با فریم متن بدون fragmentation؛ پیام‌های بزرگ و binary پشتیبانی نمی‌شوند (مرز صریح کد حداقلی).
- کلاینت واقعی برای دمو: `EventSource` (C-10) یا polling؛ کد WS صرفاً برای فهم handshake است.

## 6. پیاده‌سازی (Implementation)

```php
<?php
// websocket-server.php — دست‌افزار حداقلی handshake (آموزشی، سند C-11)
declare(strict_types=1);
/** محاسبه‌ی مقدار Accept طبق RFC 6455 §4.2.2 */
function wsAccept(string $key): string
{
    // GUID ثابت پروتکل + SHA1 + base64 — بدون هیچ وابستگی
    return base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
}
/** ساخت یک فریم متن ساده (بدون fragmentation) */
function wsFrame(string $payload): string
{
    $len = strlen($payload);
    $head = $len < 126 ? chr(0x81) . chr($len)                    // opcode متن + len7
        : ($len < 65536 ? chr(0x81) . chr(126) . pack('n', $len)  // len16
                        : chr(0x81) . chr(127) . pack('J', $len)); // len64
    return $head . $payload; // سرور هرگز ماسک نمی‌زند (فقط کلاینت ماسک می‌کند)
}
$server = stream_socket_server('tcp://127.0.0.1:8080', $errno, $errstr);
if ($server === false) { fwrite(STDERR, "bind failed: {$errstr}\n"); exit(1); }
fwrite(STDOUT, "ws demo listening on 127.0.0.1:8080 (demo only)\n");
/** @var array<int, resource> $clients */
$clients = [];
while (true) {
    $read = array_merge([$server], array_values($clients));
    $write = null; $except = null;
    // حداکثر انتظار ۱ ثانیه تا pingهای مدیریتی هم اجرا شوند
    if (stream_select($read, $write, $except, 1) === false) { break; }
    // پذیرش اتصال جدید و در صورت درخواست Upgrade، انجام handshake
    $new = @stream_socket_accept($server, 0);
    if ($new !== false) {
        $data = (string) fread($new, 4096);
        if (preg_match('/Sec-WebSocket-Key:\s*(\S+)/i', $data, $m)
            && str_contains(strtolower($data), 'upgrade: websocket')) {
            // پاسخ 101 با هدرهای استاندارد upgrade
            fwrite($new, "HTTP/1.1 101 Switching Protocols\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . "Sec-WebSocket-Accept: " . wsAccept($m[1]) . "\r\n\r\n");
            $clients[(int) $new] = $new;
            fwrite(STDOUT, "client connected\n");
        } else {
            fclose($new); // غیر WS: فقط ببند؛ HTTP واقعی را وب‌سرور پاسخ می‌دهد
        }
    }
    // خواندن فریم‌های اتصال‌های handshake-شده و echo متن
    foreach ($clients as $id => $c) {
        $frame = (string) @fread($c, 8192);
        if ($frame === '' || $frame === false) { unset($clients[$id]); fclose($c); continue; }
        $opcode = ord($frame[0]) & 0x0F;
        if ($opcode === 0x8) { unset($clients[$id]); fclose($c); continue; } // close
        if ($opcode === 0x9) { fwrite($c, chr(0x8A) . $frame[1]); continue; } // ping→pong
        if ($opcode === 0x1) {
            // فریم متن: ماسک کلاینت را حذف کن (ساده‌شده — فریم‌های طولانی پشتیبانی نمی‌شوند)
            $mask = substr($frame, 2, 4);
            $body = $frame[1] ? substr($frame, 6, ord($frame[1])) : '';
            $text = $mask !== '' ? $body ^ str_repeat($mask, intdiv(strlen($body), 4) + 1) : $body;
            fwrite($c, wsFrame('echo: ' . substr($text, 0, 200))); // محدودیت طول برای ایمنی
        }
    }
}
```

## 7. مثال استفاده (Usage)

```bash
# سرور دمو در یک ترمینال (فرآیند CLI جدا از وب‌سرور)
bin/php websocket-server.php
```

خروجی انتظاری:
```text
ws demo listening on 127.0.0.1:8080 (demo only)
client connected
```

سپس در کنسول مرورگر (فقط برای مشاهده‌ی handshake):
```js
const ws = new WebSocket('ws://127.0.0.1:8080');
ws.onmessage = (e) => console.log(e.data); // echo: hello
ws.onopen = () => ws.send('hello');
```

و معادل عملی با SSE در همان پروژه: `const es = new EventSource('/events');` با endpoint سند C-10.

## 8. محدودیت‌ها و هشدارها (Limitations)
- **کد بالا آموزشی است، نه production**: فریم‌های >۱۲۵ بایت، fragmentation، binary و close frameهای کامل پیاده‌سازی نشده‌اند.
- `php -S` تک‌نخی است و همین سرور socket هم تک‌نخی است؛ هزاران اتصال هم‌زمان در PHP خالص عملی نیست — concurrency واقعی → nginx+FPM برای HTTP و یک سرویس WS مجزا برای دوطرفه.
- بین Requestها حافظه‌ی مشترک وجود ندارد؛ state اتصال‌ها فقط داخل فرآیند CLI معتبر است و با ری‌استارت از بین می‌رود.
- اجرای این فرآیند داخل Front Controller ممنوع است؛ فقط از CLI (`scaffolds/cli-runner.php`).
- توصیه‌ی صریح مخزن: برای اطلاع‌رسانی از SSE (سند C-10) و برای fallback از Long Polling استفاده کنید؛ WS فقط وقتی دوطرفگی واقعی الزامی است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] محدودیت طول پیام (truncate به ۲۰۰ بایت) و بستن اتصال‌های مرده اعمال شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.stream-socket-server.php
- https://www.php.net/manual/en/function.stream-select.php
- https://www.php.net/manual/en/function.sha1.php
