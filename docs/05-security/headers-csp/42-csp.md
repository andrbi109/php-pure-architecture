# CSP (S-42) — Content Security Policy

## 1. هدف (Purpose)
ساخت سیاست CSP مناسب یک اپ PHP خالص (بدون bundler و CDN) با Nonce و Hash، به‌گونه‌ای که حتی در صورت رخداد XSS، اجرای اسکریپت تزریقی ناممکن شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `scaffolds/pipeline.php` + `scaffolds/response.php`.
- خواندن S-41 (هدرها) — CSP یکی از هدرهای همان لایه است.
- تمایل به حذف اسکریپت‌های inline بدون Nonce/Hash از Viewها.

## 3. مفهوم (Concept)
CSP فهرست اجازه‌ی منابع است که مرورگر اجرایش را اعمال می‌کند. ستون‌های اصلی:
- **Nonce:** عدد یک‌بارمصرف تصادفی در هر پاسخ؛ فقط تگ‌های `nonce="..."` مجازند.
- **Hash:** SHA-256 از محتوای اسکریپت ثابت؛ تغییر محتوا = قطع اجرا.
- **Report-Only:** سیاست فقط گزارش می‌دهد و اجرا را نمی‌شکند؛ برای آزمایش خط‌مشی پیش از فعال‌سازی.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| بدون CSP | هیچ کاری لازم نیست | XSS آزادانه اجرا می‌شود | ❌ |
| CSP با `'unsafe-inline'` | سازگار با کد موجود | عملاً بی‌اثر علیه XSS | ❌ |
| Nonce برای پویا + Hash برای ثابت | قوی، سازگار با PHP خالص | اصلاح Viewها لازم | ✅ انتخاب‌شده |

جایگزین: `'unsafe-inline'` + `'unsafe-eval'` برای راحتی — رد شد چون با این منابع، CSP دفاع معناداری علیه XSS ندارد.

## 5. طراحی (Design)
- Nonce در هر پاسخ با `random_bytes(16)` تولید و هم به هدر و هم به View داده می‌شود.
- خط‌مشی پایه: `default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'`.
- اسکریپت inline ثابت با Hash، اسکریپت پویا با Nonce.
- فاز گذار: `Content-Security-Policy-Report-Only` تا پاک‌سازی Viewها، سپس اعمال.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — CSP باز و بدون Nonce:**
```php
header("Content-Security-Policy: default-src 'self' 'unsafe-inline' 'unsafe-eval';");
```
دلیل ناامنی: هر اسکریپت inline تزریقی (خروجی Escape‌نشده در HTML) اجرا می‌شود؛ CSP عملاً دفاعی ندارد.

✅ **امن — CspMiddleware کامل با Nonce:**
```php
<?php
namespace Pure\Http;

final class CspMiddleware
{
    private string $nonce;

    public function __construct(private bool $reportOnly = false) {
        $this->nonce = base64_encode(random_bytes(16));
    }

    public function nonce(): string { return $this->nonce; }

    public function process(Request $req, Response $res): Response
    {
        $policy = implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$this->nonce}'",
            "style-src 'self'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self'",
            "object-src 'none'",
            "base-uri 'none'",
            "form-action 'self'",
            "frame-ancestors 'none'",
            "upgrade-insecure-requests",
        ]);
        $name = $this->reportOnly ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
        $res->header($name, $policy);
        $res->attribute('csp_nonce', $this->nonce); // در دسترس View
        return $res;
    }
}
```
دلیل امنیت: بدون unsafe-inline/eval، اسکریپت فقط با Nonce همین پاسخ اجرا می‌شود؛ Nonce با random_bytes در هر پاسخ متفاوت است.

استفاده در View:
```php
<script nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
    /* منطق صفحات */
</script>
```

### جدول directiveها

| Directive | مقدار | اثر |
|---|---|---|
| default-src | 'self' | بن‌بست پیش‌فرض همه‌ی منابع |
| script-src | 'self' + 'nonce-…' | فقط اسکریپت‌های محلی و Nonce‌دار |
| style-src | 'self' | بدون استایل بیرونی |
| img-src | 'self' data: | تصویر محلی + data URI |
| object-src | 'none' | بستن plugin/embed |
| base-uri | 'none' | ضد دستکاری پایه‌ی URL |
| form-action | 'self' | مقصد فرم‌ها فقط خود اپ |
| frame-ancestors | 'none' | جایگزین مدرن X-Frame-Options |
| upgrade-insecure-requests | (فعال) | ارتقای http به https |

## 7. مثال استفاده (Usage)
```bash
bin/php -r 'require "scaffolds/pipeline.php"; require "scaffolds/request.php"; require "scaffolds/response.php";
$csp = new \Pure\Http\CspMiddleware(false);
$res = \Pure\Http\Response::html("<p>تست</p>");
$csp->process(\Pure\Http\Request::fromGlobals(), $res); // در CLI سوپرگلوبال‌ها خالی‌اند؛ در وب از $_GET/$_POST پر می‌شود
echo $res->headers("Content-Security-Policy"), PHP_EOL, $csp->nonce();'
```
خروجی انتظاری: یک خط سیاست شامل `script-src 'self' 'nonce-<مقدار تصادفی>'` و سپس مقدار Nonce.

## 8. محدودیت‌ها و هشدارها (Limitations)
- CSP جای خروجی‌گیری را نمی‌گیرد؛ Escape با `htmlspecialchars` همچنان الزامی است (DOM-XSS را کامل نمی‌بندد).
- هر `<?=` در attribute یا اسکریپت inline بدون Nonce/Hash اجرا نمی‌شود؛ انتظار شکستگی در فاز اول را داشته باشید.
- Nonce در صفحات کش‌شده‌ی مشترک مشکل‌ساز است؛ کش اپ را برای پاسخ‌های CSP‌دار شخصی کنید.
- Report-Only را بیش از یک اسپرینت رها نکنید؛ هدف گذار به سیاست اعمالی است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون unsafe-inline/unsafe-eval، Nonce تصادفی)
- [ ] گذار Report-Only → Enforce مستند شده است

## 10. منابع و ارجاعات (References)
- php.net: `random_bytes`، `header`، `hash`
- OWASP: Content Security Policy Cheat Sheet (مرجع)
