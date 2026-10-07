# P-31 — Load Testing

## 1. هدف (Purpose)
سنجش رفتار اپلیکیشن زیر بار هم‌زمانی واقعی با ابزارهای استاندارد **ab / wrk / k6** — صرفاً به‌عنوان «ابزار تست»، نه وابستگی کد (هیچ کتابخانه‌ای به اپ اضافه نمی‌شود). گام‌های عملی با wrk در sandbox، تفسیر متریک‌ها (p95، throughput) و یادآوری سقف معماری: `php -S` تک‌نخی است؛ load واقعی فقط روی nginx+PHP-FPM معنی دارد.

## 2. پیش‌نیازها (Prerequisites)
- پشته‌ی production-like: `bash scripts/setup-php-env.sh <ver> fpm` + nginx (environment-setup گام ۶) و benchmark گام ۷ همان سند
- سرور روی `127.0.0.1:8080` (FPM + nginx)؛ `bin/php -S` فقط برای smoke و نه load test
- wrk باینری آماده: `opt/wrk/wrk` (ساخته‌شده از سورس در گام ۶ — بدون نصب سیستم)

## 3. مفهوم (Concept)
- **تفکیک ابزار از کد**: ab/wrk/k6 هیچ‌کدام در composer، autoloader یا کد اپ ظاهر نمی‌شوند؛ فقط از ترمینال اجرا می‌شوند. اپ باید خودش را زیر این تست‌ها «مثل production» رفتار کند.
- **متریک‌ها**: RPS (throughput)، **p95/p99 latency** (تجربه‌ی کاربر واقعی)، خطاها، و throughput بر ثانیه در سقف thread/connection مشخص. میانگین به‌تنهایی گمراه‌کننده است — دنباله را p95 نشان می‌دهد.
- **تک‌نخی بودن `php -S`** (ADR-0010): درخواست دوم تا پایان اول صف می‌شود؛ هر عدد RPS از php -S صرفاً سقفِ تک‌نخی را اندازه می‌گیرد، نه مقیاس‌پذیری اپ. برای مقایسه‌ی نسبی نسخه‌ها/کش‌ها همین کافی است، اما هرگز به‌عنوان ظرفیت نهایی گزارشش نکنید.
- **sandbox**: پردازش‌ها ephemeral اند؛ قبل از هر نشست، پشته را دوباره استارت کنید و فقط مقایسه‌ی نسبی درون همان نشست معتبر است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| ابزار | نصب در sandbox | concurrency | سناریو | خروجی |
|---|---|---|---|---|
| ab (ApacheBench) | احتمالاً موجود / سبک | ثابت (c) | ساده، بدون script | RPS + percentile ساده |
| wrk | بیلد از سورس در `opt/wrk` | threads × connections | scriptable Lua | RPS + latency distribution |
| k6 | باینری بزرگ‌تر | virtual users | سناریوهای پیچیده JS | RPS + checks + thresholds |

مقایسه با جایگزین: تست دستی با curl هم‌زمان فقط sanity check است؛ ab برای smoke بار کافی است ولی wrk به‌خاطر توزیع latency و scriptability انتخاب مرجع این مخزن است. k6 وقتی سناریوی چندمرحله‌ای (login → action) لازم شود.

## 5. طراحی (Design)
- رویه‌ی چهار مرحله‌ای: (۱) استارت پشته‌ی FPM+nginx، (۲) warmup با ۱۰-۲۰ درخواست discard، (۳) اجرای wrk با پروفایل ثابت (مثلاً `-t2 -c50 -d10s`)، (۴) ثبت جدول نسبی بین «قبل/بعد» تغییر (مثلاً با کش یا بدون کش).
- در همان شرط سخت‌گیری: فقط یک متغیر را بین دو اجرا تغییر دهید و بقیه ثابت بمانند.
- اسکریپت PHP فقط آماده‌سازی و صحت‌سنجی سرور را انجام می‌دهد (بدون هیچ فراخوانی فرایند خارجی).

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
namespace Pure\Infra;

/** آماده‌ساز تست بار: بررسی سلامت سرور هدف و چاپ پروفایل پیشنهادی wrk (بدون فراخوانی فرایند) */
final class LoadTestPlan
{
    public function __construct(private readonly string $host = '127.0.0.1', private readonly int $port = 8080) {}

    /** بررسی reachability با socket بومی — ابزار خارجی جداگانه از ترمینال اجرا می‌شود */
    public function serverUp(): bool
    {
        $conn = @stream_socket_client(
            "tcp://{$this->host}:{$this->port}",
            $errno, $errstr, 2.0
        );
        if ($conn === false) { return false; }
        fwrite($conn, "GET / HTTP/1.1\r\nHost: {$this->host}\r\nConnection: close\r\n\r\n");
        $head = (string) fread($conn, 256);
        fclose($conn);
        return str_starts_with($head, 'HTTP/1.1 200') || str_starts_with($head, 'HTTP/1.0 200');
    }

    /** پروفایل پیشنهادی — صرفاً متن فرمان برای ترمینال */
    public function wrkCommand(int $threads = 2, int $connections = 50, string $duration = '10s'): string
    {
        $url = "http://{$this->host}:{$this->port}/";
        return "opt/wrk/wrk -t{$threads} -c{$connections} -d{$duration} --latency {$url}";
    }
}
```

## 7. مثال استفاده (Usage)
```bash
# ۰) کد بخش ۶ را در scripts/load-plan.php ذخیره کنید (بدون <?php تکراری)
# ۱) پشته‌ی واقعی (هر نشست دوباره — پردازش‌ها ephemeral)
bash scripts/web-start.sh 8080
# ۲) آماده‌سازی + چاپ فرمان از PHP (bin/php)
bin/php -r 'require "scripts/load-plan.php"; $p = new Pure\Infra\LoadTestPlan();
echo $p->serverUp() ? "server: OK\n" : "server: DOWN\n", $p->wrkCommand(), "\n";'
# ۳) warmup (discard) و سپس اجرای واقعی wrk از ترمینال
opt/wrk/wrk -t2 -c50 -d10s --latency http://127.0.0.1:8080/
```
خروجی انتظاری wrk (فقط نسبی معتبر — اعداد مطلق sandbox بی‌معناست):
```
Running 10s test @ http://127.0.0.1:8080/
  2 threads and 50 connections
  Latency Distribution:  50% x.xxms  75% x.xxms  90% x.xxms  99% x.xxms
  Requests/sec:  <نسبت‌ها بین دو اجرا مقایسه شود>
```
جدول متریک‌ها — ثبت و مقایسه‌ی نسبی:
| متریک | معنا | خوب | بد |
|---|---|---|---|
| Requests/sec (نسبی) | throughput | بالاتر از پایه | افت با کش روشن = مشکل |
| p95 latency (نسبی) | تجربه‌ی اکثر کاربران | پایین‌تر از پایه | رشد با p50 ثابت = دنباله‌ی سنگین |
| Non-2xx/3xx | خطا | 0 | هر مقدار غیر صفر |
| Socket errors | سقف backlog | 0 | رشد = saturation |

## 8. محدودیت‌ها و هشدارها (Limitations)
- `php -S` تک‌نخی: هر نتیجه‌ی load از آن، فقط سقف تک‌نخی را نشان می‌دهد — load واقعی تنها روی nginx+FPM (environment-setup گام ۶، benchmark گام ۷).
- wrk با c بالا خودش bottleneck می‌شود؛ `-t2` در sandbox کافی است و بیشتر، نتیجه را آلوده می‌کند.
- k6/ab نسخه‌های نصب‌شده متغیرند؛ نسخه را در گزارش یادداشت کنید تا نسبتی بین نسخه‌های متفاوت زده نشود.
- تست بارِ واقعی بر داده‌ی واقعی، سیاست‌های Rate Limit (C-50) را فعال می‌کند — 429 ها را در تفسیر لحاظ کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] ابزارهای تست خارجی فقط از ترمینال؛ هیچ exec/فراخوانی فرایندی در کد اپ

## 10. منابع و ارجاعات (References)
- php.net — stream_socket_client: https://www.php.net/manual/en/function.stream-socket-client.php
- php.net — built-in server محدودیت‌ها: https://www.php.net/manual/en/features.commandline.webserver.php
- environment-setup (گام ۶ FPM+nginx، گام ۷ benchmark) در همین مخزن
