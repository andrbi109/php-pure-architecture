# S-33 — Open Redirect

> پوشه‌ی حملات امنیتی · سطح خطر: متوسط (Medium) · OWASP A01:2021 — Broken Access Control · مرتبط با سند S-28

## 1. هدف (Purpose)
مهار ریدایرکت‌هایی که مقصدشان از ورودی کاربر می‌آید (`return_to`, `next`, `url`)؛ مهاجم با لینک‌سازی به دامنه‌ی خودش، اعتماد کاربر را فریب می‌دهد و کاربرِ وارد‌شده را به صفحه‌ی فیشینگ یا شکار توکن می‌فرستد. خط پایه: مقصد فقط مسیر نسبیِ درون‌سایتی است؛ مطلق فقط از whitelist هاست.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولدها: `scaffolds/response.php` (`Response::redirect`) و `scaffolds/request.php` (`Request::queryStr`).
- مطالعه‌ی سند S-28 (رد CR/LF در مقادیر هدر) — این سند آن را با اعتبارسنجی مقصد کامل می‌کند.
- خط پایه: پاسخ‌های HTML با `htmlspecialchars(ENT_QUOTES,'UTF-8')` escape می‌شوند.

## 3. مفهوم (Concept)
حمله: `https://site.com/login?return_to=https://evil.com/clone` — صفحه‌ی login پس از موفقیت به دامنه‌ی مهاجم می‌فرستد؛ کاربر «لاگین دوباره» را می‌بیند و اعتبارش لو می‌رود. شکل‌های خطرناک مقصد:
- مطلق: `https://evil.com`
- scheme-relative: `//evil.com` (به‌عنوان نسبی به نظر می‌رسد!)
- نسبیِ مسیر-عبوری: `/\evil.com`، `/redirect?url=evil.com` (chain)
- با CR/LF: برای Header Injection (سند S-28)
دفاع: الگوی سخت‌گیرانه‌ی مسیر نسبی + whitelist هاست برای موارد استثنایی مستند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | پوشش | نقص | وضعیت |
|---|---|---|---|
| فقط مسیر نسبی معتبر (شروع با `/`، بدون `//` و `\\`) | حملات مطلق و scheme-relative | قابلیت بازگشت به شریک بیرونی ندارد | ✅ خط پایه |
| whitelist هاست‌های مجاز برای URL مطلق | دامنه‌های شریک | نگهداری لیست؛ چک نیمه‌ی رخ («evil-site.com» در برابر «site.com») | ✅ استثنا با ADR |
| blacklist دامنه‌های بد | — | همیشه ناقص؛ مسابقه‌ی بی‌پایان | ❌ |
| صفحه‌ی «ادامه با تأیید کاربر» | UX ضعیف، مقاوم‌ترین | پیچیدگی | ⚠️ فقط برای پیوندهای بیرونی تبلیغاتی |

مقایسه با جایگزین: رمزنگاری/امضای پارامتر بازگشت (state token با `Crypto::hmacSign`) گزینه‌ی قدرتمندی است اما برای نیاز ساده‌ی «بازگشت به صفحه‌ی قبلی داخلی» سنگین است؛ در OAuth/SSO به‌عنوان مکمل استفاده می‌شود نه جایگزینِ الگوی نسبی.

## 5. طراحی (Design)
قواعد اعتبارسنجی `return_to` به ترتیب: (۱) طول ≤ 512؛ (۲) فقط کاراکترهای قابل‌چاپ، بدون CR/LF/NUL؛ (۳) با `/` شروع شود؛ (۴) `//` یا `\\` نداشته باشد؛ (۵) پاک‌سازی query جدا شود (`parse_url`); (۶) در حالت مطلقِ دارای ADR، مقایسه‌ی هاست دقیق با whitelist (`===` روی host) و نه substring. آدرس پیش‌فرض امن (`/dashboard`) هنگام رد.

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — بازگشت مستقیم به ورودی کاربر
header('Location: ' . ($_GET['return_to'] ?? '/'));
// دلیل خطر: return_to=https://evil.com/clone → کاربرِ لاگین‌شده به دامنه‌ی
// مهاجم می‌رود؛ با //evil.com و /\evil.com هم چک‌های ساده‌ی str_contains('http') دور می‌شوند.
```

```php
// ✅ امن — مسیر نسبی سخت‌گیرانه (+ whitelist مطلق فقط با ADR)
use Pure\Http\Request;
use Pure\Http\Response;

function safeReturnUrl(string $raw, string $fallback = '/dashboard'): string
{
    if ($raw === '' || strlen($raw) > 512) { return $fallback; }
    if (preg_match('/[\r\n\0]/', $raw)) { return $fallback; }        // S-28
    if ($raw[0] !== '/') { return $fallback; }                        // فقط مسیر نسبی
    if (str_starts_with($raw, '//') || str_starts_with($raw, '\\\\')) { return $fallback; }
    if (preg_match('#//[a-z0-9]#i', $raw)) { return $fallback; }      // //evil.com در وسط مسیر
    return $raw;
}
// در کنترلر:
$req = Request::fromGlobals();
return Response::redirect(safeReturnUrl($req->queryStr('return_to', '')));
// دلیل امن بودن: مقصد ساختار «مسیر داخلی» را دارد؛ دامنه‌ی دیگر هر شکلِ نوشتاری
// (مطلق، scheme-relative، backslash) به fallback امن سقوط می‌کند نه به رد بی‌صدا.
```

## 7. مثال استفاده (Usage)
از ریشه‌ی پروژه با `bin/php`:
```bash
$ bin/php -r 'function safeReturnUrl(string $raw){ if($raw===""||strlen($raw)>512){return "/dashboard";}
 if(preg_match("/[\r\n\0]/",$raw)){return "/dashboard";} if($raw[0]!=="/"){return "/dashboard";}
 if(str_starts_with($raw,"//")||str_starts_with($raw,"\\\\")){return "/dashboard";}
 return $raw; }
foreach(["/user/profile","https://evil.com","//evil.com","/\\evil.com"] as $u)
 echo $u, " => ", safeReturnUrl($u), PHP_EOL;'
/user/profile => /user/profile
https://evil.com => /dashboard
//evil.com => /dashboard
/\evil.com => /dashboard
```
خروجی انتظاری: فقط مسیرهای نسبی درون‌سایتی قبول می‌شوند؛ سه شکل حمله به `/dashboard` سقوط می‌کنند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- الگوی نسبی، ریدایرکتِ زنجیره‌ای داخلی را بلاک نمی‌کند؛ اگر مسیر `/go?url=...` دارید، خودش باید با همین قاعده بسته شود.
- whitelist هاست باید هاست دقیق باشد (`site.com`) و نه ساب‌استرینگ؛ با `parse_url` + مقایسه‌ی حساس به کوچکیِ بزرگ‌ی (`strtolower`).
- در redirect های پیام‌رسان‌شده (۳۰۱ کش‌شده)، اصلاح بعدی سریع اعمال نمی‌شود؛ مسیرهای بازگشت با 302/303 بفرستید.
- `return_to` فقط رفتاریست؛ session/tokenها را همیشه با Cookie امن (`SameSite=Strict`) حمل کنید نه در query.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ ریدایرکتی مقصدِ مطلقِ کنترل‌نشده ندارد؛ مسیرهای استثنا با ADR مستندند

## 10. منابع و ارجاعات (References)
- OWASP (Testing Guide — Unvalidated Redirects): https://owasp.org/www-project-web-security-testing-guide/v41/4-Web_Application_Security_Testing/07-Input_Validation_Testing/10-Testing_for_Unvalidated_Redirects_and_Forwards
- OWASP Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Unvalidated_Redirects_and_Forwards_Cheat_Sheet.html
- php.net: https://www.php.net/manual/en/function.parse-url.php
