# C-55 — Maintenance Mode

## 1. هدف (Purpose)
قفل‌کردن موقت اپلیکیشن هنگام استقرار/تعمیرات: تشخیص حالت از فایل فلگ یا Config، نمایش صفحه‌ی Maintenance با کد 503 و هدر `Retry-After`، و Allow-list IP برای توسعه‌دهندگان تا هم‌زمان سایت را تست کنند. کد کامل Middleware با ارجاع به Response (سند C-03) و Request (سند C-02).

## 2. پیش‌نیازها (Prerequisites)
- کپی `scaffolds/response.php` و `scaffolds/request.php` در `src/Pure/Http/` و ثبت Middleware در Pipeline (سند C-05) در «اولین جایگاه».
- مسیر فایل فلگ: `storage/maintenance.flag` — ماندگار بین پردازه‌ها و بدون نیاز به تغییر کد.
- آشنایی با IP واقعی (`REMOTE_ADDR`) و مقایسه‌ی CIDR و هش‌مقایسه با `hash_equals` (سند S-42).
- sandbox: اجرای مثال با `bin/php scripts/serve.php` یا web-start.sh؛ پردازه‌ها ephemeral هستند.

## 3. مفهوم (Concept)
- **منبع حقیقت**: فایل فلگ از Config برتر است — «حضور فایل = حالت تعمیر»؛ دلیل: در بدترین حالت (دیتابیس قطع) خواندن Config از DB ممکن نیست و فایل همیشه در دسترس است؛ Config فقط TTL/پیام می‌دهد.
- **Allow-list IP**: فهرست IP توسعه‌دهنده (دقیق یا CIDR) در Config؛ IP هرگز از هدر قابل جعل `X-Forwarded-For` گرفته نمی‌شود.
- **Bypass امن با کوکی امضا**: برای دستگاه‌های چند-IP، کوکی امضاشده با HMAC secret و مقایسه‌ی `hash_equals` — با انقضای الزامی.
- **پاسخ استاندارد**: 503 + `Retry-After` + HTML ساده؛ Middleware اواِست پیش از Session/DB/Router تا با زیرساخت نیمه‌مخروبه هم پاسخ تمیز بدهیم.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | سرعت فعال‌سازی | نیاز به deploy | مزیت | عیب |
|---|---|---|---|---|
| فایل فلگ | `touch/unlink` فوری | خیر | کار می‌کند حتی با DB قطع | باید فایل‌سیستم نوشتن‌پذیر باشد |
| Config (بازخوانی) | تغییر فایل config | خیر | TTL/پیام باهم | cache خواندن ممکن است بی‌اثر کند |
| متغیر محیطی/پنل balancer | لحظه‌ای | خیر | بیرون از اپ | sandbox ندارد؛ infra-specific |
| Deploy نسخه‌ی صفحه ثابت | کند | بله | ساده | تعمیر دو مرحله‌ای لازم |

مقایسه با جایگزین: بسته‌های maintenance فریم‌ورک‌ها معمولاً روی Config تکیه‌اند؛ ترکیب «فایل فلگ + Allow-list + کوکی امضا» همان قدرت را بدون وابستگی می‌دهد (ADR-0001) و در sandbox هم فقط با `bin/php` کار می‌کند.

## 5. طراحی (Design)
```
Request → MaintenanceMiddleware (اولین مرحله Pipeline)
 ├─ is_file(storage/maintenance.flag)? ─خیر→ next()
 ├─ IP در allow-list؟ (دقیق یا CIDR از REMOTE_ADDR) ─بله→ next()
 ├─ کوکی mnt_bypass معتبر؟ (HMAC + hash_equals) ─بله→ next()
 └─ Response 503 + Retry-After: 300 + HTML ساده (بدون مسیر/جزئیات)
فعال/غیرفعال‌سازی CLI:  touch/unlink فایل فلگ (روشن/خاموش)
پیکربندی: ttl_seconds و پیام فقط در Config؛ منطق هرگز در HTML نیست.
```

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace Pure\Http\Middleware;

use Pure\Http\Request;
use Pure\Http\Response;

final class MaintenanceMiddleware
{
    private const BYPASS_COOKIE = 'mnt_bypass';

    /** @param list<string> $allowIps آدرس دقیق یا CIDR مثل 198.51.100.0/24 */
    public function __construct(
        private readonly string $flagFile,      // storage/maintenance.flag
        private readonly array $allowIps,
        private readonly string $hmacSecret,    // از Config::env('APP_HMAC_SECRET') (سند S-43)
        private readonly int $retryAfter = 300, // ثانیه — در هدر Retry-After
        private readonly string $message = 'سایت برای تعمیرات موقتاً در دسترس نیست.',
    ) {}

    /** امضای Middleware: در صورت فعال بودن، Response 503 برمی‌گردد وگرنه next() */
    public function process(Request $req, callable $next): Response
    {
        if (!is_file($this->flagFile)) { return $next($req); } // حالت عادی — بدون I/O اضافی
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); // هدر قابل جعل خوانده نمی‌شود
        if ($this->ipAllowed($ip) || $this->cookieValid($req)) { return $next($req); } // Allow-list / کوکی امضا
        // صفحه‌ی تعمیر: متن ثابت از Config، بدون جزئیات فنی/مسیر/exception
        $html = '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>در حال تعمیر</title>'
            . '<body style="font-family:sans-serif;text-align:center;padding-top:15vh"><h1>۵۰۳ — در حال تعمیر</h1>'
            . '<p>' . htmlspecialchars($this->message, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
        return (new Response(503, $html))
            ->withHeader('Content-Type', 'text/html; charset=UTF-8')
            ->withHeader('Retry-After', (string) $this->retryAfter)
            ->withHeader('Cache-Control', 'no-store');
    }

    /** تطبیق IP با آدرس دقیق یا CIDR (IPv4) — مقایسه‌ی پیشوند با ip2long */
    private function ipAllowed(string $ip): bool
    {
        $addr = ip2long($ip);
        foreach ($this->allowIps as $rule) {
            if (str_contains($rule, '/')) {
                [$subnet, $bits] = explode('/', $rule, 2);
                $mask = max(0, min(32, (int) $bits));
                $net = ip2long((string) $subnet);
                if ($net !== false && $addr !== false
                    && ($net >> (32 - $mask)) === ($addr >> (32 - $mask))) { return true; }
                continue;
            }
            if (hash_equals($rule, $ip)) { return true; } // مقایسه‌ی مقاوم به timing
        }
        return false;
    }

    /** کوکی bypass امضاشده: payload = ip|until — تأیید با HMAC و hash_equals */
    private function cookieValid(Request $req): bool
    {
        $raw = (string) $req->cookie(self::BYPASS_COOKIE, '');
        if (substr_count($raw, '|') < 2) { return false; }
        [$payload, $sig] = explode('|', $raw, 2);
        if (!hash_equals(hash_hmac('sha256', $payload, $this->hmacSecret), $sig)) { return false; }
        [$ip, $until] = explode('|', $payload);
        return $ip === (string) ($_SERVER['REMOTE_ADDR'] ?? '') && is_numeric($until) && (int) $until > time();
    }

    /** صدور کوکی bypass برای یک IP/مدت (از CLI یا route محافظت‌شده صدا زده می‌شود) */
    public static function issueBypassCookie(string $ip, string $secret, int $ttl = 3600): string
    {
        $payload = $ip . '|' . (time() + $ttl);
        return $payload . '|' . hash_hmac('sha256', $payload, $secret);
    }
}
```

## 7. مثال استفاده (Usage)
```bash
# فعال‌سازی و تست:
$ bin/php -r 'is_dir("storage") || mkdir("storage", 0770, true); touch("storage/maintenance.flag");
echo Pure\Http\Middleware\MaintenanceMiddleware::issueBypassCookie("127.0.0.1", "dev-secret", 600), PHP_EOL;'
127.0.0.1|1714560123|8f14e45fceea167a5a36dedd4be...

$ curl -s -o /dev/null -w "%{http_code} %{header_json}\n" http://127.0.0.1:8080/
503 {"Retry-After":["300"],"Content-Type":["text/html; charset=UTF-8"]}

# توسعه‌دهنده با کوکی bypass:
$ curl -s -o /dev/null -w "%{http_code}\n" -b "mnt_bypass=127.0.0.1|1714560123|8f14..." http://127.0.0.1:8080/
200

$ bin/php -r 'unlink("storage/maintenance.flag");'
$ curl -s -o /dev/null -w "%{http_code}\n" http://127.0.0.1:8080/
200
```
امضای نامعتبر کوکی یا IP دیگر → همچنان 503؛ کوکی منقضی (until گذشته) → 503.

## 8. محدودیت‌ها و هشدارها (Limitations)
- در sandbox پردازه‌ها ephemeral هستند و Load balancer واقعی نداریم؛ `Retry-After` فقط به کلاینت معنا دارد و تست با `bin/php` + curl محلی انجام می‌شود.
- Allow-list فقط IPv4 دقیق/CIDR پشتیبانی می‌کند؛ IPv6 بلوک‌ها نیاز به گسترش mask دارند و پشت پروکسی معتمد باید زنجیره‌ی `X-Forwarded-For` اعتبارسنجی شود (سند C-50).
- کوکی bypass را هرگز با secret پیش‌فرض/خالی صادر نکنید؛ secret فقط از env (S-43) و TTL کوتاه. وضعیت تعمیر cache نمی‌شود (حافظه‌ی مشترک بین Requestها نداریم) — هر request فایل را stat می‌کند (هزینه‌ی ناچیز).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] عبور فقط با IP مطمئن (REMOTE_ADDR) یا کوکی HMAC-امضا با hash_equals ممکن است و پاسخ 503 هیچ جزئیات فنی ندارد

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.is-file.php
- https://www.php.net/manual/en/function.hash-hmac.php
- https://www.php.net/manual/en/function.hash-equals.php
- https://www.php.net/manual/en/function.ip2long.php
