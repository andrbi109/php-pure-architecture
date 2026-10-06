# S-27 — Command Injection

> پوشه‌ی حملات امنیتی · سطح خطر: حیاتی (Critical) · OWASP A03:2021 — Injection · مرتبط با ADR-0001 و ADR-0008

## 1. هدف (Purpose)
پیشگیری از اجرای دستور سیستمی توسط مهاجم از طریق ورودی کاربر. خط پایه‌ی پروژه صریحاً همه‌ی توابع فراخوانی فرآیند خارجی — `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen` — را **ممنوع** می‌کند. تنها استثنا: ابزاری که با یک ADR صریح، دامنه‌ی محدود و نظارت (لاگ + Rate Limit) مجاز شده باشد.

## 2. پیش‌نیازها (Prerequisites)
- مطالعه‌ی ADR-0001 (سیاست بدون وابستگی خارجی) و ADR-0008 (خط پایه‌ی امنیت).
- آشنایی با `filter_var`، `preg_match`، `ZipArchive` و GD برای کارهایی که معمولاً اشتباهاً به ابزار سیستمی واگذار می‌شوند.
- اسکفولدها: `scaffolds/validator.php` (کلاس `Pure\Validation\Validator`) و `scaffolds/logger.php` (`Pure\Logging\Logger`).

## 3. مفهوم (Concept)
وقتی ورودیِ کنترل‌نشده به یک رشته‌ی دستور shell الحاق شود، متاکرکترها (`;`, `|`, `&&`, `$()`, بک‌تیک) معنای دستور را عوض می‌کنند و کد مهاجم اجرا می‌شود.
- `escapeshellarg($arg)` کل آرگومان را در کوتیشن می‌پیچد و آرگومانِ یکتا می‌سازد؛ `escapeshellcmd($cmd)` کل رشته‌ی دستور را escape می‌کند و تقریباً همیشه غلط استفاده می‌شود (کاراکترهای مجاز‌شده و منطق کوتیشن متفاوت است).
- هر دو **کاهش‌دهنده‌ی ریسک** هستند نه حذف‌کننده‌ی آن: ترکیب flagها، تاریخچه‌ی باگ در localeها و خطای انسانی، همچنان پنجره‌ی حمله باز می‌گذارد.
- راه‌حل اصولی: **بدون shell**. اگر فرآیند خارجی واقعاً لازم است، `proc_open` با آرایه‌ی آرگومان‌های جدا (بدون واسطه‌ی shell) و فقط در ابزاری که ADR آن را تصویب کرده.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | امنیت | قابلیت حمل | پیچیدگی | وضعیت در پروژه |
|---|---|---|---|---|
| کارِ موردنیاز با PHP خالص | بالا (سطح حمله حذف می‌شود) | بالا | کم | ✅ خط پایه |
| `proc_open` + آرایه‌ی args بدون shell | بالا با شرط ADR/نظارت | متوسط | متوسط | ⚠️ فقط ابزار صریحاً مدیریت‌شده |
| `exec/shell_exec` + `escapeshellarg` | متوسط (خطای انسانی زیاد) | متوسط | بالا | ❌ ممنوع |
| `system/passthru/popen/backtick` | پایین | — | — | ❌ ممنوع |
| کتابخانه‌ی Process خارجی | متوسط | متوسط | بالا | ❌ نقض ADR-0001 |

مقایسه با جایگزین: استفاده از `escapeshellarg` به‌عنوان «دفاع واحد» با مدل اعتماد ما نمی‌سازد؛ چون یک فراموشی کوچک در یک مسیر جدید، RCE کامل می‌دهد. حذف کامل سطح حمله (PHP خالص) با همان هزینه‌ی پیاده‌سازی، ضمانت ساختاری دارد.

## 5. طراحی (Design)
جدول تصمیم: «نیاز متداول → معادل PHP خالص» (تقریباً همه‌ی نیازها بدون فرآیند خارجی حل می‌شود):

| نیاز | راه‌حل PHP خالص |
|---|---|
| فشرده/بازکردن ZIP | `ZipArchive` |
| تغییر اندازه/برش تصویر | GD (`imagecreatefrom*`) |
| هش و رمزنگاری | `hash_*`، `sodium_*`، `Pure\Security\Crypto` |
| پردازش JSON/CSV | `json_*`، `Pure\Data\Csv` |
| محاسبات دقیق مالی | `bcmath` / `gmp` |
| DNS lookup | `gethostbyname`، `dns_get_record` |
| HTTP خروجی | `Pure\Http\HttpClient` |
| دانلود از اینترنت | `HttpClient::get` |

قاعده‌ی طراحی: هر خواسته‌ی جدید برای اجرای فرآیند، ابتدا باید در جدول بالا بی‌جواب بماند؛ سپس یک ADR با دامنه‌ی بسته (دستور ثابت، آرگومان‌های جدا، بدون ورودی آزاد کاربر) نوشته شود.

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — ورودی کاربر در رشته‌ی shell
$ip = $_GET['ip'] ?? '127.0.0.1';
$out = shell_exec("ping -c 1 " . $ip);
// دلیل خطر: ورودی مثل "127.0.0.1; cat /etc/passwd" یا
// "127.0.0.1 && rm -rf /" دستور دوم را هم اجرا می‌کند → RCE کامل.
```

```php
// ✅ امن — اعتبارسنجی سخت‌گیرانه + بدون shell / یا proc_open با args جدا
use Pure\Validation\Validator;

function runNetworkTool(string $rawIp): array {
    if (filter_var($rawIp, FILTER_VALIDATE_IP) === false) {
        throw new InvalidArgumentException('IP نامعتبر'); // مسیر حمله بسته شد
    }
    // اولویت: کار با PHP خالص (بدون فرآیند خارجی)
    return ['host' => gethostbyaddr($rawIp), 'ip' => $rawIp];

    // فقط در ابزار دارای ADR: فرآیند خارجی با آرایه‌ی آرگومان جدا (بدون shell)
    // $spec = [['ping', '-c', '1', '-W', '2', $rawIp], ['pipes']];
    // $proc = proc_open($spec[0], $spec[1], $pipes); // آرگومان‌ها جدا؛ metachar ها بی‌اثر
}
```
دلیل امن بودن: (۱) `filter_var` ورودی را به قالب IP سفت می‌کند، پس هیچ متاکرکتری از فیلتر رد نمی‌شود؛ (۲) `proc_open` با آرایه، مستقیماً `execve` می‌زند و shell در مسیر نیست؛ (۳) در هیچ شاخه‌ای رشته‌ی دستور از ورودی ساخته نمی‌شود.

نکته‌ی مفهومی درباره‌ی escapers: `escapeshellarg` برای **آرگومان** است (`escapeshellarg($userInput)` به‌عنوان یک آرگومان کامل)، و `escapeshellcmd` برای **کل دستور ثابت**؛ جابه‌جایی این دو یا الحاق خروجی یکی در دیگری، خطای کلاسیک است و در پروژه ممنوع است.

## 7. مثال استفاده (Usage)
از ریشه‌ی پروژه با `bin/php`:
```bash
$ bin/php -r 'var_dump(filter_var("127.0.0.1; rm -rf /", FILTER_VALIDATE_IP));'
NULL
$ bin/php -r 'var_dump(filter_var("10.0.0.7", FILTER_VALIDATE_IP));'
string(8) "10.0.0.7"
$ bin/php -r 'echo gethostbyname("php.net"), PHP_EOL;'
145.223.76.14   (بسته به DNS — خروجی عددی انتظاری)
```
خروجی انتظاری: ورودی آلوده `NULL` می‌شود (قبل از هر فرآیندی رد می‌شود) و مسیر PHP خالص پاسخ می‌دهد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `proc_open` با آرایه فقط وقتی امن است که **همه‌ی** آرگومان‌ها از منابع کنترل‌شده بیایند؛ آرگومان‌های پرچم‌مانند (`-o`) باید hardcode شوند، نه از ورودی.
- حتی بدون shell، اجرای فرآیند خارجی ریسک DoS (منابع CPU) و نشت اطلاعات دارد؛ حتماً timeout و RateLimiter لازم است.
- اسکن نرم‌افزار باید `exec|shell_exec|system|passthru|proc_open|popen` را به‌عنوان توابع ممنوع علامت‌گذاری کند (فایل امنیت پروژه).
- محیط‌های shared host ممکن است توابع بالا را کلاً ببندند؛ طراحی PHP خالص این را از ابتدا بی‌اثر می‌کند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ توابع ممنوع (exec/shell_exec/system/passthru/proc_open/popen) در کد تازه وجود ندارد
- [ ] هر استثنای فرآیند خارجی، ADR مستند دارد

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.proc-open.php
- php.net: https://www.php.net/manual/en/function.escapeshellarg.php
- OWASP: https://owasp.org/www-community/attacks/Command_Injection
- OWASP Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/OS_Command_Injection_Defense_Cheat_Sheet.html
