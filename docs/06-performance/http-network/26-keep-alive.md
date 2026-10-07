# P-26 — Connection Keep-Alive

## 1. هدف (Purpose)
کاهش هزینه‌ی راه‌اندازی اتصال TCP/TLS با Keep-Alive (HTTP/1.1)، مالتی‌پلکس HTTP/2 و
نمای مفهومی HTTP/3؛ تنظیمات سمت Nginx و بازاستفاده‌ی اتصال سمت PHP HttpClient.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`؛ Nginx در پروژه‌ی واقعی (`php -S` فقط dev و تک‌نخی).
- scaffold: `scaffolds/http-client.php` (`Pure\Http\HttpClient`)؛ سندهای مرتبط: C-06 (HTTP Client) و P-24 (SSE).

## 3. مفهوم (Concept)
هر اتصال تازه هزینه دارد: TCP handshake (۱ RTT) + TLS (۱–۲ RTT) + دوره‌ی کندشروع TCP.
- **HTTP/1.1 Keep-Alive**: چند request پشت‌سرهم روی یک TCP؛ ولی requestها ترتیبی‌اند.
- **HTTP/2**: یک اتصال TCP با جریان‌های موازی باینری؛ فشرده‌سازی هدر با HPACK.
- **HTTP/3 (مفهومی)**: مبتنی بر QUIC/UDP؛ handshake سریع‌تر (۰-RTT در resume) و حذف HOL در ترنسپورت.
سمت PHP: بازاستفاده از handle در curl یا `pfsockopen` برای سوکت persistent.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | هزینه‌ی handshake (نسبی) | مالتی‌پلکس | HOL blocking | پشتیبانی |
|---|---|---|---|---|
| HTTP/1.0 (بدون keep-alive) | هر request | ندارد | — | خط پایه |
| HTTP/1.1 + keep-alive | یک‌بار به‌ازای اتصال | صفی (ترتیبی) | درخواستی | همه‌جا |
| HTTP/2 | یک‌بار (TLS+) | موازی واقعی | سطح TCP | عموم مرورگرها |
| HTTP/3 | ۰/۱-RTT در resume | موازی | حذف در QUIC | در حال گسترش |

جایگزین مقایسه‌شده: اتصال‌های مضاعف HTTP/1.1 (۶ اتصال به‌ازای هر host) — راه‌حل قدیمی؛
HTTP/2 همان نتیجه را با یک اتصال و فشار کمتر بر سرور می‌دهد.

## 5. طراحی (Design)
- Nginx: `keepalive_timeout`/`keepalive_requests` و `keepalive` در upstream برای FPM.
- سمت PHP: benchmark محلی «اتصال تازه در هر request» در برابر «اتصال پایدار» (`pfsockopen`).
- اندازه‌گیری با `hrtime(true)` + warmup؛ خروجی فقط نسبی (اعداد مطلق در sandbox بی‌معناست).

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-26 — benchmark نسبی reuse اتصال TCP در سمت PHP (هزینه‌ی handshake) */
const N_REQ = 50;

/** request HTTP خام + مصرف کامل پاسخ تا سوکت برای request بعدی تمیز بماند */
function rawGet($fp, string $host): void
{
    fwrite($fp, "GET / HTTP/1.1\r\nHost: {$host}\r\nConnection: keep-alive\r\n\r\n");
    $head = '';
    while (!str_contains($head, "\r\n\r\n")) {
        $chunk = fread($fp, 1024);
        if ($chunk === false || $chunk === '') { return; }
        $head .= $chunk;
    }
    [, $rest] = explode("\r\n\r\n", $head, 2) + [1 => ''];
    $len = preg_match('/Content-Length:\s*(\d+)/i', $head, $m) === 1 ? (int) $m[1] : 0;
    for ($got = strlen($rest); $got < $len; ) {
        $chunk = fread($fp, min(8192, $len - $got));
        if ($chunk === false || $chunk === '') { break; }
        $got += strlen($chunk);
    }
}

/** اندازه‌گیری با warmup اجباری — خروجی فقط نسبی گزارش می‌شود */
function measure(callable $fn, int $warmup = 2, int $rounds = 3): float
{
    for ($w = 0; $w < $warmup; $w++) { $fn(); }
    $best = INF;
    for ($r = 0; $r < $rounds; $r++) {
        $t0 = hrtime(true);
        $fn();
        $best = min($best, (hrtime(true) - $t0) / 1e6);
    }
    return $best;
}

$host = '127.0.0.1';
$port = (int) (getenv('P26_PORT') ?: 8080); // سرور php -S یا Nginx محلی

/** سناریوی ۱: اتصال تازه در هر درخواست */
$newConn = function () use ($host, $port): void {
    for ($i = 0; $i < N_REQ; $i++) {
        $fp = @fsockopen($host, $port, $errno, $errstr, 2);
        if ($fp === false) { fwrite(STDERR, "server not running on {$host}:{$port}\n"); return; }
        rawGet($fp, $host);
        fclose($fp); // بستن = handshake دوباره در درخواست بعدی
    }
};

/** سناریوی ۲: اتصال پایدار (keep-alive) و بازاستفاده */
$keepAlive = function () use ($host, $port): void {
    $fp = @pfsockopen($host, $port, $errno, $errstr, 2); // persistent
    if ($fp === false) { fwrite(STDERR, "server not running on {$host}:{$port}\n"); return; }
    for ($i = 0; $i < N_REQ; $i++) { rawGet($fp, $host); }
};

$newMs = measure($newConn); $kaMs = measure($keepAlive);
printf("new-conn-per-request : 1.00x\n");
printf("keep-alive reuse     : %.2fx\n", $kaMs / max(0.0001, $newMs));
```

پیکربندی Nginx پیشنهادی:
```nginx
http {
    sendfile on;
    tcp_nopush on;
    keepalive_timeout 65;        # اتصال باز ۶۵ ثانیه
    keepalive_requests 1000;     # سقف درخواست روی هر اتصال
    server {
        listen 443 ssl;
        http2 on;                # HTTP/2 — مالتی‌پلکس (nginx >= 1.25.1)
        # HTTP/3 (مفهومی — نیازمند ماژول QUIC): listen 443 quic;
    }
    upstream php_pool {
        server 127.0.0.1:9000;
        keepalive 16;            # اتصالات باز به upstream (FPM)
    }
}
```

## 7. مثال استفاده (Usage)
اجرا: نخست سرور dev را بالا بیاورید (`scripts/web-start.sh` یا `php -S 127.0.0.1:8080`)
سپس `P26_PORT=8080 bin/php` روی کد بخش ۶.
خروجی انتظاری:
```
new-conn-per-request : 1.00x
keep-alive reuse     : 0.65x
```
تفسیر: روی localhost صرفه‌جویی فقط از handshake TCP است؛ روی اینترنت با TLS، ۱–۳ RTT به‌ازای هر اتصال تازه حذف می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `php -S` تک‌نخی است؛ این benchmark هم‌زمانی واقعی را نمی‌سنجد، فقط هزینه‌ی اتصال را.
- `pfsockopen` ماندگار است ولی در قطع سرور باید reconnect و خطا هندل شود.
- `keepalive_timeout` بلند، فایل‌دیسکریپتورها را اشغال می‌کند؛ با ترافیک بالا تعادل بدهید.
- HTTP/3 در PHP client به libcurl با پشتیبانی QUIC نیاز دارد؛ در این سند فقط مفهومی است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (timeout روی سوکت؛ بدون ورودی کاربر در درخواست)
- [ ] رفتار در نبود سرور (خروج graceful در STDERR) پوشش داده شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.pfsockopen.php
- https://www.php.net/manual/en/function.fsockopen.php
- https://www.php.net/manual/en/book.curl.php
