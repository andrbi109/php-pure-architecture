# S-25 — SSRF

## 1. هدف (Purpose)
جلوگیری از Server-Side Request Forgery: هر URL ورودی کاربر قبل از fetch با whitelist دامنه و بررسی IP رزولوشن‌شده (محدوده‌های خصوصی/loopback) تایید شود — با ارجاع به scaffolds/http-client.php (گزینه‌ی ssrfAllowlist).

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/http-client.php با `Pure\Http\HttpClient` و پارامتر `ssrfAllowlist`
- آشنایی با تابع‌های `parse_url`، `gethostbyname`، `dns_get_record`
- فهرست دامنه‌های مجاز هر ویژگی (webhook، import، fetch avatar)
- غیرفعال بودن follow redirect بی‌مرز یا کنترل redirect در خود کلاینت

## 3. مفهوم (Concept)
SSRF یعنی مهاجم سرور را مجبور می‌کند به مقصد دلخواه او (معمولاً داخلی: 127.0.0.1، 169.254.169.254 متادیتای ابر، 10.0.0.0/8) درخواست بزند و پاسخ یا اثر آن را استفاده کند. دو دام رایج: (۱) whitelist دامنه اما رزول نکردن DNS — مهاجم با DNS rebinding دامنه‌ی مجاز را به IP داخلی می‌بندد؛ (۲) چک اولیه اما redirect به localhost بعد از آن. راه‌حل: parse_url برای طرح/دامنه، رزول host و رد همه‌ی IPهای خصوصی/loopback/link-local، و whitelist دامنه (شامل زیردامنه فقط با مقایسه‌ی دقیق `host === allowed || str_ends_with(host, '.'.allowed)`).

## 4. تحلیل گزینه‌ها (Trade-offs)

| دفاع | پوشش | ضعف | وضعیت |
|---|---|---|---|
| Allowlist دامنه + چک IP رزول‌شده | قوی | نگهداشت فهرست | ✅ انتخاب‌شده |
| Blocklist IPهای خصوصی فقط | متوسط | bypass با rebinding/IPv6 | ⚠️ مکمل |
| egress proxy/network policy | قوی‌ترین | خارج از اپ | ⚠️ لایه‌ی infra |
| regex روی URL خام | ضعیف | URL parsing divergent | ❌ ممنوع |
| httpOnly=false برای متادیتا | — | — | ❌ بی‌ربط |

مقایسه با جایگزین: blocklist به‌تنهایی با جدول‌های IPv6، decimal IP و DNS rebinding دور زده می‌شود؛ allowlist به‌علاوه‌ی رزول DNS، سطح حمله را به «فقط این دامنه‌ها» محدود می‌کند و ساده‌تر audit می‌شود.

## 5. طراحی (Design)
- کلاس `SsrfGuard::assertSafe(string $url, array $allowlist): void` — throws در هر تخلف
- چک‌ها به ترتیب: طرح (فقط https/http)، host در allowlist (با شرط دقیق زیردامنه)، پورت غیرمدیریتی، رزول DNS و رد IPهای خصوصی/loopback/link-local/حلقه‌ی غیر عمومی
- HttpClient با `ssrfAllowlist` به‌عنوان دفاع دوم (hostAllowed در scaffolds/http-client.php)
- عدم follow خودکار به دامنه‌ی دیگر: HttpClient هر hop redirect را دستی طی می‌کند و هر hop دوباره با همان guard بررسی می‌شود
- پاسخ‌های fetch به کاربر هرگز به‌صورت raw HTML نمایش داده نمی‌شوند (S-23)

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Security;

final class SsrfGuard {
    public static function assertSafe(string $url, array $allowlist): void {
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' && ($parts['scheme'] ?? '') !== 'http') {
            throw new \RuntimeException('scheme not allowed');
        }
        $host = strtolower($parts['host'] ?? '');
        foreach ($allowlist as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) { $ok = true; }
        }
        if (($ok ?? false) === false) { throw new \RuntimeException('host not in allowlist'); }
        if (isset($parts['port']) && !in_array($parts['port'], [80, 443], true)) {
            throw new \RuntimeException('port not allowed');
        }
        $ip = gethostbyname($host); // DNS resolve — ضد rebinding
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new \RuntimeException('resolves to private/reserved IP');
        }
    }
}
```

❌ **ناامن:**
```php
$html = file_get_contents($_POST['url']); // fetch avatar از URL کاربر
```
دلیل: مهاجم `http://169.254.169.254/latest/meta-data/` یا `http://127.0.0.1:8500` می‌فرستد؛ سرور درخواست داخلی را اجرا و ممکن است پاسخ را لو دهد.

✅ **امن:**
```php
SsrfGuard::assertSafe($url, ['api.example.com', 'cdn.example.com']);
$http = new \Pure\Http\HttpClient(10, 3, 2, ['api.example.com', 'cdn.example.com']); // دفاع دوم
$resp = $http->get($url);
```
دلیل: سه لایه — طرح/دامنه whitelist، IP رزول‌شده باید عمومی باشد، و کلاینت خودش allowlist دارد.

## 7. مثال استفاده (Usage)
کد بخش ۶ را در `src/Pure/Security/SsrfGuard.php` ذخیره کنید:

```bash
bin/php -r '
require "src/Pure/Security/SsrfGuard.php";
$al = ["api.example.com"];
foreach ([
  "https://api.example.com/v1/users" => "OK",
  "https://evil.com/api"             => "دامنه خارج از whitelist",
  "http://169.254.169.254/meta"      => "IP داخلی/رزرو (خطای host)",
  "file:///etc/passwd"               => "طرح غیرمجاز",
] as $url => $note) {
  try { \Pure\Security\SsrfGuard::assertSafe($url, $al); echo "PASS: ", $note, PHP_EOL; }
  catch (\RuntimeException $e) { echo "BLOCK: ", $e->getMessage(), " | ", $note, PHP_EOL; }
}
'
```

خروجی انتظاری (در شبکه‌ی بدون اینترنت، خط اول BLOCK می‌شود که طبیعی است):
```
PASS یا BLOCK: خطای DNS (وابسته به شبکه) | OK
BLOCK: host not in allowlist | دامنه خارج از whitelist
BLOCK: host not in allowlist | IP داخلی/رزرو (خطای host)
BLOCK: scheme not allowed | طرح غیرمجاز
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- gethostbyname فقط IPv4 برمی‌گرداند؛ برای IPv6 از dns_get_record(AAAA) و بن‌چک جداگانه استفاده کنید.
- TOCTOU: بین رزول و اتصال، DNS ممکن است تغییر کند؛ راه‌حل قطعی، pin کردن IP + هدر Host در لایه‌ی infra است.
- redirect: HttpClient خودش hopها را دستی طی می‌کند (FOLLOWLOCATION=false و follow_location=0) و هر hop دوباره allowlist چک می‌شود (SSRF)؛ فقط schemeهای http/https مجازند.
- دامنه‌های wildcard (`*.example.com`) فقط با مقایسه‌ی دقیق پسوند — `evil-example.com` نباید match شود (کد بالا با `.` پیشوند رعایت می‌کند).
- SSRF در متادیتای ابری خطرناک‌ترین شکل است؛ در cloud هرگز مسیر fetch user-driven بدون guard نباشد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ file_get_contents/curl با URL خام کاربر باقی نمانده (grep شده)
- [ ] همه‌ی HttpClientها با ssrfAllowlist غیرخالی ساخته می‌شوند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.parse-url.php
- https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html
- https://owasp.org/www-project-top-ten/ (A10: SSRF)
