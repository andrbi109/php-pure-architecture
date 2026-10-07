# P-24 — Output Buffering

## 1. هدف (Purpose)
کنترل جریان خروجی PHP: بافر کامل، flush تدریجی، Streaming Response و SSE.
ارجاع معماری: سند C-10 (`docs/04-core-components/http/10-sse.md`).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `bin/php`؛ در وب: `php -S` تک‌نخی (فقط dev) یا Nginx.
- سندهای مرتبط: C-03 (Response)، P-23 (فشرده‌سازی — با استریم تعارض دارد).

## 3. مفهوم (Concept)
PHP خروجی را در buffer نگه می‌دارد؛ سه استراتژی: **بافر کامل** (ساده و سازگار با Content-Length و کش)،
**chunked flush** (ارسال به‌محض آماده شدن — TTFB پایین) و **SSE** (`text/event-stream`؛ ارجاع C-10).
برای flush واقعی باید زنجیره‌ی bufferها را خالی کرد (`ob_flush()` + `flush()`) و در Nginx
هدر `X-Accel-Buffering: no` یا `proxy_buffering off` لازم است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی | TTFB (نسبی) | حافظه | پیچیدگی | مناسب برای |
|---|---|---|---|---|
| بافر کامل | ۱× (خط پایه) | O(n) | کم | پاسخ‌های کوچک |
| chunked flush | ~۰٫۱× | O(chunk) | متوسط | گزارش/جدول طولانی |
| SSE | استریم پیوسته | O(event) | بالا (اتصال بلند) | داشبورد زنده |

جایگزین مقایسه‌شده: Websocket (سند C-11) — دوطرفه است ولی اتصال ماندگار و زیرساخت
می‌خواهد؛ SSE یک‌طرفه و روی HTTP ساده کافی است.

## 5. طراحی (Design)
- `OutputStreamer`: `streamRows()` (هر chunk → echo → `ob_flush()+flush()`، خروجی escape) و `sse()` (حلقه‌ی event با خروج روی `connection_aborted()`).
- benchmark نسبی TTFB: زمان تا اولین بلوک chunked در برابر تحویل یک‌جای full-buffer.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

/** P-24 — استریم خروجی با flush تدریجی + SSE (سازگار با CLI و وب) */
final class OutputStreamer
{
    /** استریم chunked ردیف‌ها — flush پس از هر chunk */
    public function streamRows(iterable $rows, int $chunkSize = 100): void
    {
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('X-Accel-Buffering: no'); // خاموش‌کردن بافر Nginx برای استریم
        }
        while (ob_get_level() > 0) { ob_end_flush(); } // تخلیه‌ی کامل زنجیره‌ی بافر
        $buf = [];
        foreach ($rows as $row) {
            $buf[] = '<tr><td>' . htmlspecialchars((string) ($row['id'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td></tr>';
            if (count($buf) >= $chunkSize) { echo implode('', $buf), "\n"; $buf = []; if (ob_get_level() > 0) { ob_flush(); } flush(); } // ارسال واقعی
        }
        if ($buf !== []) { echo implode('', $buf), "\n"; flush(); }
    }

    /** SSE: جریان event تا حداکثر تعداد یا قطع کلاینت (ارجاع C-10) */
    public function sse(callable $events, int $maxEvents = 5): void
    {
        if (!headers_sent()) {
            header('Content-Type: text/event-stream');
            header('Cache-Control: no-cache');
            header('X-Accel-Buffering: no');
        }
        while (ob_get_level() > 0) { ob_end_flush(); }
        for ($i = 0; $i < $maxEvents; $i++) {
            if (connection_aborted()) { break; }
            echo 'event: tick', "\n", 'data: ', json_encode($events($i), JSON_UNESCAPED_UNICODE), "\n\n";
            if (ob_get_level() > 0) { ob_flush(); }
            flush(); usleep(100_000); // فاصله‌ی eventها
        }
    }
}

// --- benchmark نسبی TTFB: بافر کامل در برابر chunked (CLI) ---
$genFactory = static fn (): Generator => (static function (): Generator { for ($i = 1; $i <= 2000; $i++) { yield ['id' => $i]; } })();

$runFull = function () use ($genFactory): void {
    $all = '';
    foreach ($genFactory() as $row) { $all .= '<tr><td>' . $row['id'] . '</td></tr>'; }
    ob_start(); echo $all; ob_end_clean(); // تحویل یک‌جا
};

$ttfb = null;
$runChunked = function () use ($genFactory, &$ttfb): void {
    $t0 = hrtime(true);
    $buf = [];
    ob_start();
    foreach ($genFactory() as $row) {
        $buf[] = '<tr><td>' . $row['id'] . '</td></tr>';
        if (count($buf) >= 100) {
            echo implode('', $buf);
            $ttfb ??= (hrtime(true) - $t0) / 1e6; // زمان اولین بلوک
            $buf = [];
        }
    }
    echo implode('', $buf);
    ob_end_clean();
};

for ($w = 0; $w < 2; $w++) { $runFull(); $ttfb = null; $runChunked(); } // warmup اجباری
$bestFull = INF; $bestTtfb = INF;
for ($r = 0; $r < 3; $r++) {
    $t0 = hrtime(true); $runFull();
    $bestFull = min($bestFull, (hrtime(true) - $t0) / 1e6);
    $ttfb = null; $runChunked();
    $bestTtfb = min($bestTtfb, $ttfb ?? 0);
}
printf("ttfb full-buffer: 1.00x\n");
printf("ttfb chunked    : %.2fx\n", $bestTtfb / max(0.0001, $bestFull));
```

## 7. مثال استفاده (Usage)
اجرا: `bin/php` روی کد بخش ۶. Endpoint وب برای SSE (پس از مسیریابی):
```php
(new OutputStreamer())->sse(fn (int $i): array => ['n' => $i, 'ts' => time()], 60);
```
خروجی انتظاری CLI:
```
ttfb full-buffer: 1.00x
ttfb chunked    : 0.12x
```
تفسیر: اولین بلوک در حالت chunked بسیار زودتر آماده‌ی ارسال می‌شود؛ روی شبکه‌ی واقعی اختلاف پررنگ‌تر است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `php -S` تک‌نخی است (یک SSE بلند بقیه‌ی درخواست‌های dev را block می‌کند)؛ فشرده‌سازی P-23 هم با استریم تعارض دارد.
- لایه‌های میانی (proxy buffering، آنتی‌ویروس) استریم را بازبافر می‌کنند؛ هدر X-Accel-Buffering ست کنید.
- SSE روی HTTP/1.1 محدودیت اتصال per-domain دارد؛ HTTP/2 این را رفع می‌کند (سند P-26).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (escape خروجی؛ no-cache برای SSE)
- [ ] تخلیه‌ی کامل زنجیره‌ی ob پیش از flush انجام می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.ob-flush.php
- https://www.php.net/manual/en/function.flush.php
- https://www.php.net/manual/en/function.connection-aborted.php
