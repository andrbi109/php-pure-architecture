# P-09 — Fibers برای Concurrency

## 1. هدف (Purpose)
استفاده از Fiber (PHP 8.1+) برای I/O هم‌زمان سبک: اجرای چند درخواست HTTP در یک پروسه با یک حلقه‌ی زمان‌بند غیربلوک‌کننده، بدون thread و بدون وابستگی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ (کلاس `Fiber`) و اجرا با `bin/php`.
- سرور محلی برای تست: `php -S 127.0.0.1:8080` (در sandbox تک‌نخی است).
- ارجاع: `scaffolds/http-client.php` برای درخواست‌های ساده‌ی ترتیبی.

## 3. مفهوم (Concept)
Fiber یک «کاشی اجرای قابل‌وقفه» است: کد داخل فیبر می‌تواند با `Fiber::suspend()` کنترل را به زمان‌بند برگرداند و بعداً با `resume` از همان‌جا ادامه یابد. فیبر به‌خودی‌خود I/O را غیربلوک‌کننده نمی‌کند؛ نکته این است که روی سوکت‌های non-blocking، هر بار که داده آماده نبود، فیبر خودش را suspend می‌کند و زمان‌بند با `stream_select` منتظر می‌ماند تا هر سوکتی آماده شد همان فیبر را resume کند — به این ترتیب چند اتصال در یک نخ با هم پیش می‌روند. این «هم‌زمانی سبک» است نه «موازی‌سازی واقعی»: CPU یک‌نخ است و سود فقط در انتظار I/O ظاهر می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| راهکار | سربار | مقیاس اتصال | پیچیدگی | توصیه |
|---|---|---|---|---|
| ترتیبی (file_get_contents) | صفر | ۱ در آن واحد | حداقلی | یک یا دو درخواست |
| Fiber + stream_select | حداقل حافظه | صدها اتصال سبک | متوسط (زمان‌بند) | توصیه‌شده برای fan-out |
| curl_multi | کم | زیاد | متوسط | نیازمند ext-curl |
| Fork/Pool (P-10) | حافظه‌ی هر پروسه | محدود | زیاد | CPU-محور، فقط CLI |
| Async framework خارجی | وابستگی | زیاد | بالا | با سیاست Zero-Dependency سازگار نیست |

جایگزین `curl_multi` همین کاری را می‌کند ولی به اکستنشن curl تکیه دارد؛ نسخه‌ی Fiber با توابع استاندارد سوکت پیاده می‌شود.

## 5. طراحی (Design)
- API استاتیک: `ParallelHttp::get(array $urls, float $timeout): array` — نتایج به ترتیب ورودی؛ null یعنی شکست.
- اتصال TCP کوتاه و ساده؛ بدنه‌ی پاسخ با خواندن غیربلوک‌کننده و suspend تا EOF.
- زمان‌بند با `stream_select` + deadline کل؛ هر سوکت آماده ⇒ resume فیبرِ صاحبش.
- خطاها داخل فیبر گرفتار و به null تبدیل می‌شوند تا یک شکست، کل batch را نکشد.

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
// ParallelHttp: چند درخواست HTTP هم‌زمان سبک با Fiber + stream_select — اجرا: bin/php parallel-http.php
final class ParallelHttp
{
    /** @return array<int, string|null> پاسخ هر URL به ترتیب ورودی؛ null یعنی شکست */
    public static function get(array $urls, float $timeout = 3.0): array
    {
        if (!class_exists(\Fiber::class)) { return self::sequential($urls); } // PHP < 8.1
        $results = array_fill(0, count($urls), null); $fibers = [];
        foreach ($urls as $i => $url) {
            $fibers[$i] = new \Fiber(static function () use ($url): string {
                $p = parse_url($url); // تجزیه‌ی URL: host، port و path
                $host = $p['host'] ?? '127.0.0.1'; $port = $p['port'] ?? (($p['scheme'] ?? 'http') === 'https' ? 443 : 80);
                $path = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
                $sock = @stream_socket_client("tcp://$host:$port", $errNo, $errStr, 3.0); // اتصال ساده‌ی TCP
                if ($sock === false) { throw new \RuntimeException($errStr !== '' ? $errStr : 'connect failed'); }
                stream_set_blocking($sock, false); // از این‌جا به بعد خواندن‌ها غیربلوک‌کننده است
                fwrite($sock, "GET $path HTTP/1.1\r\nHost: $host:$port\r\nConnection: close\r\n\r\n"); $body = '';
                while (!feof($sock)) {
                    $chunk = fread($sock, 65536);
                    if ($chunk === false || $chunk === '') { \Fiber::suspend($sock); continue; } // داده آماده نیست؛ تحویل زمان‌بند
                    $body .= $chunk;
                }
                fclose($sock); return $body;
            });
        }
        $pending = []; // (int)sock => [Fiber, index, sock]
        foreach ($fibers as $i => $f) { self::advance($f, $i, $pending, $results); }
        $deadline = microtime(true) + $timeout;
        while ($pending !== [] && microtime(true) < $deadline) {
            $read = array_map(static fn(array $p) => $p[2], $pending);
            $w = null; $e = null; if (@stream_select($read, $w, $e, 0, 200_000) === false) { break; } // خطای select؛ خروج منظم
            foreach ($read as $sock) {
                [$f, $i] = $pending[(int) $sock]; unset($pending[(int) $sock]);
                self::advance($f, $i, $pending, $results); // resume؛ در صورت suspend دوباره ثبت می‌شود
            }
        }
        return $results;
    }

    /** راه‌اندازی/ادامه‌ی فیبر و ثبت سوکت آن در صف انتظار */
    private static function advance(\Fiber $f, int $i, array &$pending, array &$results): void
    {
        try {
            $ret = $f->isStarted() ? $f->resume(null) : $f->start();
            if (is_resource($ret)) { $pending[(int) $ret] = [$f, $i, $ret]; } elseif ($f->isTerminated()) { $results[$i] = $f->getReturn(); } else { $results[$i] = null; }
        } catch (\Throwable) { $results[$i] = null; }
    }

    private static function sequential(array $urls): array { // fallback ترتیبی
        $out = [];
        foreach ($urls as $i => $u) { $out[$i] = @file_get_contents($u) ?: null; }
        return $out;
    }
}

// ---------- benchmark نسبی: ترتیبی در برابر موازی ----------
$base = 'http://127.0.0.1:8080';
$paths = ['/r1.php', '/r2.php', '/r3.php', '/r4.php', '/r5.php', '/r6.php'];
@file_get_contents($base . $paths[0]); // warmup الزامی
$t = hrtime(true);
foreach ($paths as $p) { @file_get_contents($base . $p); } // حالت ترتیبی
$dSeq = hrtime(true) - $t;
$t = hrtime(true);
$out = ParallelHttp::get(array_map(static fn($p) => $base . $p, $paths)); // حالت موازی سبک
$dPar = hrtime(true) - $t;
printf("sequential base: 1.00x | parallel relative: %.2fx\n", $dPar / $dSeq);
// یادآوری: اعداد مطلق در sandbox معنا ندارند؛ فقط مقایسه‌ی نسبی معتبر است.
// هشدار: php -S تک‌نخی است؛ همه‌ی URLها به یک سرور یعنی صف در مقصد — سود فقط با مقصدهای مستقل واقعی می‌شود.
```

## 7. مثال استفاده (Usage)

```bash
php -S 127.0.0.1:8080 &     # سرور تست
bin/php parallel-http.php
```

خروجی انتظاری (نسبت‌ها تیپیکال است):

```text
# مقصدهای مستقل و هم‌زمان‌پذیر:
sequential base: 1.00x | parallel relative: 0.35x
# همه به یک php -S تک‌نخی:
sequential base: 1.00x | parallel relative: 0.95x  (سود واقعی نمی‌بینید)
```

| سناریو | نسبت زمان |
|---|---|
| ترتیبی (پایه، ۶ درخواست) | 1.00x |
| موازی سبک با مقصدهای مستقل | ~0.3x تا 0.5x |
| موازی روی سرور تک‌نخی مشترک | ~0.9x تا 1.0x |

## 8. محدودیت‌ها و هشدارها (Limitations)
- فیبر توابع بلوک‌کننده را غیربلوک‌کننده نمی‌کند؛ فقط سوکت‌هایی که با suspend/select ترکیب شده‌اند هم‌زمان می‌شوند.
- این هم‌زمانی پروسه‌ای است؛ حافظه‌ی مشترک بین Requestها وجود ندارد و preload ورودی/خروجی نداریم.
- در sandbox سرور `php -S` تک‌نخی است؛ benchmark واقعی فقط با چند مقصد مستقل معنادار می‌شود.
- TLS، redirect و پروکسی در این نسخه‌ی حداقلی پشتیبانی نمی‌شود؛ برای production، `scaffolds/http-client.php` را گسترش دهید. deadline کل هست و پاسخ ناقص null می‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] fallback ترتیبی برای PHP بدون Fiber وجود دارد

## 10. منابع و ارجاعات (References)
- Fibers: https://www.php.net/manual/en/language.fibers.php
- Fiber::suspend: https://www.php.net/manual/en/fiber.suspend.php
- stream_select: https://www.php.net/manual/en/function.stream-select.php
