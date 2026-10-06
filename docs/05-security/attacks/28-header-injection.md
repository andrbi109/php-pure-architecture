# S-28 — Header Injection

> پوشه‌ی حملات امنیتی · سطح خطر: بالا (High) · OWASP A05:2021 — Security Misconfiguration · مرتبط با سند S-33

## 1. هدف (Purpose)
جلوگیری از تزریق CRLF (`\r\n`) به هدرهای پاسخ HTTP که به Header Splitting، تزریق کوکی، Cache Poisoning و XSS منجر می‌شود. اسکفولد `scaffolds/response.php` در `Response::withHeader()` و `Response::redirect()` مقدار شامل CR/LF را **رد** می‌کند؛ این سند قاعده‌ی منبع‌سازی این رفتار را مستند می‌کند.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولد `scaffolds/response.php` (`Pure\Http\Response`) و `scaffolds/request.php` (`Pure\Http\Request`).
- آشنایی با ساختار پاسخ در Front Controller (سند C-01) و مرتبط‌سازها (Middleware).
- خط پایه: هیچ‌جا مستقیماً از `header()` PHP با داده‌ی کاربر استفاده نمی‌شود؛ پاسخ‌ها از `Response` عبور می‌کنند.

## 3. مفهوم (Concept)
پروتکل HTTP با CRLF هدرها را جدا می‌کند. اگر مقدار هدر از ورودی کاربر بیاید و CR/LF را فیلتر نکنیم، مهاجم می‌تواند «هدر دوم» یا حتی «بدنه‌ی دلخواه» بسازد. مثال کلاسیک: مقدار `Location` شامل `\r\nSet-Cookie: session=attacker\r\n\r\n<script>…` — یعنی هم تزریق کوکی و هم رندر HTML دلخواه.
- PHP از نسخه‌های ۸ به بعد در `header()` برخی فرم‌های CRLF را می‌بندد، اما اتکا به رفتار runtime زبان، دفاع معماری نیست؛ لایه‌ی Response باید خودش reject کند.
- همان ریسک در `Set-Cookie` (مقادیر با `;` و CR/LF) و در هدرهای `Content-Disposition` (نام فایل) و ایمیل‌ها وجود دارد (`scaffolds/mailer.php::assertNoHeaderInjection` نیز همین قاعده را برای SMTP اجرا می‌کند).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | دفاع | نقص اصلی | وضعیت |
|---|---|---|---|
| اعتبارسنجی در نقطه‌ی set (Response::withHeader) | مرکزی و غیرقابل دور زدن | اگر کد مستقیم `header()` بزند دور زده می‌شود | ✅ خط پایه + قاعده‌ی «هیچ header() مستقیم» |
| اعتبارسنجی در منبع ورودی (Controller/Validator) | خطای زودتر و شفاف‌تر | پوشش ناقص؛ هر مسیر جدید باید تکرار شود | ✅ مکمل |
| whitelist نام/مقدار هدرها | سفت‌ترین مدل | انعطاف کم برای هدرهای پویا | ⚠️ برای هدرهای حساس (جدول زیر) |
| اتکا به محافظت runtime PHP | بدون کد | نسخه‌محور؛ غیرقابل تست؛ فرم‌های خفیف CRLF ممکن است رد شوند | ❌ دفاع اصلی نیست |

مقایسه با جایگزین: بعضی فریمورک‌ها فقط در `header()` نهایی escape می‌کنند؛ ما reject می‌کنیم (نه sanitize)، چون مقدار حاوی CR/LF ذاتاً معتبر نیست و سکوت‌کردن آن تست رفتار را خراب می‌کند.

## 5. طراحی (Design)
- قاعده‌ی ۱: هر مقدار هدر پیش از ورود به `Response::withHeader()` با الگوی امنیت چک می‌شود: `preg_match('/[\r\n\0]/', $value) === 0`.
- قاعده‌ی ۲: نام هدر فقط `[A-Za-z0-9-]`؛ نام از ورودی کاربر هرگز نمی‌آید.
- جدول هدرهای حساس (مقدارشان از ورودی کاربر می‌آید و خط اول دفاع هستند):

| هدر | ریسک تزریق | کنترل لازم |
|---|---|---|
| `Location` | Open Redirect + Header Splitting | مسیر نسبی معتبر (سند S-33) + رد CR/LF |
| `Set-Cookie` | تعیین کوکی مهاجم / session fixing | نام و مقدار از whitelist؛ کوکی‌ها فقط با `withCookie()` |
| `Content-Disposition` | تزریق filename + Splitting | حذف `"`، CR/LF از filename (در `Response::download` انجام شده) |
| `Refresh`، `Link` | ریدایرکت مخفی / کش | فقط از مسیرهای ثابت داخلی |
| `X-` های پویا (مثل Trace-Id) | لاگ‌آلودگی/پواژن | خروجی از `random_bytes`، نه ورودی کاربر |

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — Location از ورودی کاربر، مستقیماً به هدر
$url = $_GET['next'] ?? '/';
header('Location: ' . $url);
// دلیل خطر: next = "/ok\r\nSet-Cookie: admin=1\r\n\r\n<script>steal()</script>"
// → تزریق کوکی + بدنه‌ی HTML دلخواه + آلودگی کش‌های میانی (Cache Poisoning).
```

```php
// ✅ امن — عبور از Response (با reject داخلی) + منبع اعتبارسنجی‌شده
use Pure\Http\Request;
use Pure\Http\Response;

function safeHeader(string $value): string {
    if (preg_match('/[\r\n\0]/', $value)) {           // رد صریح، نه پاک‌سازی
        throw new InvalidArgumentException('header injection detected');
    }
    return $value;
}
$req  = Request::fromGlobals();
$res  = Response::text('moved')
    ->withHeader('Location', safeHeader($req->queryStr('next', '/')));
// دلیل امن بودن: (۱) safeHeader قبل از رسیدن به هدر CR/LF/NUL را می‌بندد؛
// (۲) حتی اگر توسعه‌دهنده فراموش کند، withHeader خودِ Response دوباره reject می‌کند
// («دفاع دو لایه» — منبع + نقطه‌ی set).
```

## 7. مثال استفاده (Usage)
از ریشه‌ی پروژه با `bin/php`:
```bash
$ bin/php -r 'require "scaffolds/response.php";
try { (new Pure\Http\Response(302))->withHeader("Location", "/ok\r\nEvil: 1"); }
catch (InvalidArgumentException $e) { echo $e->getMessage(), PHP_EOL; }'
header injection detected
$ bin/php -r 'require "scaffolds/response.php";
$r = Pure\Http\Response::redirect("/dashboard");
echo $r->status(), " | ", array_keys($r->headers())[0];'
302 | Location
```
خروجی انتظاری: مقدار آلوده با پیام `header injection detected` رد می‌شود؛ مقدار تمیز به‌عنوان هدر معتبر ست می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- این دفاع فقط پاسخ‌های خروجی را پوشش می‌دهد؛ اگر کد پروژه مستقیماً `header()` بزند، از لایه‌ی Response عبور کرده و ممنوع است (باید در code review و اسکن گیر بیفتد).
- درخواست‌های ورودی (هدرهای کلاینت) را این سند ضدعفونی نمی‌کند؛ آن‌ها را همیشه غیرقابل‌اعتماد ببینید و فقط بعد از اعتبارسنجی منعکس کنید (مثلاً `X-Forwarded-Host`).
- حذف CR/LF به‌جای reject («پاک‌سازی») رفتار مبهم می‌سازد و تست‌ها را گمراه می‌کند؛ فقط reject مجاز است.
- پروکسی‌های میانی ممکن است هدرهای تکراری را با هم ادغام کنند؛ هرگز یک هدر امنیتی را دو بار با مقادیر متفاوت نفرستید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ فراخوانی مستقیم `header()` با داده‌ی کاربر در کد وجود ندارد

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.header.php
- OWASP: https://owasp.org/www-project-web-security-testing-guide/latest/4-Web_Application_Security_Testing/02-Configuration_and_Deployment_Management_Testing/07-Test_for_HTTP_Splitting_Smuggling
- OWASP Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/HTTP_Headers_Cheat_Sheet.html
