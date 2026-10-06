# S-23 — XSS

## 1. هدف (Purpose)
خنثی‌سازی Cross-Site Scripting با escaping آگاه از بستر (Context-aware): HTML، Attribute، JS و URL — هر بستر تابع خودش، به‌همراه هدرهای CSP — بدون وابستگی خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با `htmlspecialchars`، `json_encode`، `rawurlencode`
- scaffolds/view.php (خروجی نما) و scaffolds/response.php (هدرها)
- آشنایی با ۴ بستر خروجی درون سند HTML
- پاسخ‌های JSON بدون قرار دادن مستقیم ورودی کاربر در `<script>`

## 3. مفهوم (Concept)
XSS یعنی قرار گرفتن ورودی کاربر در بستری که مرورگر آن را کد تفسیر کند. قاعده‌ی طلایی: escaping فقط در لحظه‌ی خروجی و مطابق بستر — در HTML body با `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')`؛ در Attribute همان تابع (کوتیشن‌ها هم encode می‌شوند)؛ در JS فقط `json_encode` با `JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP` و هرگز پیوست خام رشته به script؛ در URL فقط `rawurlencode` روی هر segment و validate طرح/دامنه. Encoding خروجی همیشه UTF-8 باشد تا حمله‌های multi-byte بی‌اثر شود. CSP (به‌ویژه `default-src 'self'` و بدون inline) لایه‌ی دفاع دوم است، نه جایگزین escaping.

## 4. تحلیل گزینه‌ها (Trade-offs)

| بستر | تابع امن | خطای رایج | وضعیت |
|---|---|---|---|
| HTML Body | htmlspecialchars(ENT_QUOTES,'UTF-8') | بدون ENT_QUOTES یا بدون charset | ✅ انتخاب‌شده |
| Attribute | همان تابع + کوتیشن کامل | value بدون quote | ✅ |
| داخل `<script>` | json_encode با فلگ‌های HEX | echo خام یا addslashes | ✅ یا پرهیز کامل |
| URL (href/src) | rawurlencode + whitelist طرح | javascript: URI | ✅ |
| توابع دستی strip_tags | حفظ قالب ناقص | حذف نشدن event handler | ❌ به‌عنوان دفاع |
| Markdown/HTML sanitize کامل | نیاز به کتابخانه | وابستگی خارجی | ⚠️ خارج از scope |

مقایسه با جایگزین: strip_tags و جایگزینی دستی `<>` در بسترهای مختلف (attribute، JS string، URL) شکست می‌خورد؛ تابع‌محورِ بستری، هر تفسیرپذیری مرورگر را جداگانه خنثی می‌کند و قابل‌آزمون است.

## 5. طراحی (Design)
- helperهای e()/eAttr()/eJs()/eUrl() در لایه‌ی View — خروجی همه‌ی متغیرها از اینها عبور کند
- قاعده‌ی default-deny در قالب: متغیر خام `$var` در view.php ممنوع؛ فقط `<?= e($var) ?>`
- JSON در body پاسخ Ajax با هدر `Content-Type: application/json` (نه HTML) تا اجرا نشود
- CSP header: `default-src 'self'; script-src 'self'; object-src 'none'; base-uri 'none'` + `frame-ancestors 'none'`
- ورودی کاربر در attribute src/href فقط با طرح‌های whitelist (https، mailto) مجاز

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Security;

final class Escaper {
    public function e(string $v): string {   // HTML Body + Attribute
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    /** درج رشته داخل <script> — JSON امن با hex */
    public function eJs(mixed $v): string {
        return json_encode($v, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE)
            ?: throw new \RuntimeException('json encode failed');
    }
    /** هر segment از URL جداگانه encode می‌شود */
    public function eUrl(string $v): string { return rawurlencode($v); }
    /** فقط طرح‌های امن برای href/src */
    public function safeHref(string $url): ?string {
        $scheme = parse_url($url, PHP_URL_SCHEME) ?? '';
        if ($scheme !== '' && !in_array(strtolower($scheme), ['http', 'https', 'mailto'], true)) { return null; }
        if (str_starts_with(strtolower(trim($url)), 'javascript')) { return null; }
        return $url;
    }
    public function cspHeader(): string {
        return "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'";
    }
}
```

❌ **ناامن و ✅ امن در ۴ بستر:**

```php
// ۱) HTML Body
❌ echo "<p>سلام " . $userInput . "</p>";              // <script>alert(1)</script> اجرا می‌شود
✅ echo "<p>سلام " . $esc->e($userInput) . "</p>";     // فقط متن؛ reason: encode <>&'"

// ۲) Attribute
❌ echo "<input value='" . $userInput . "'>";           // ' onmouseover='alert(1) فرار می‌کند
✅ echo '<input value="' . $esc->e($userInput) . '">';  // reason: ENT_QUOTES کوتیشن را هم می‌بندد

// ۳) داخل script
❌ echo "<script>var u = '" . $userInput . "';</script>"; // </script><script> می‌شکند
✅ echo "<script>var u = " . $esc->eJs($userInput) . ";</script>"; // reason: خروجی JSON با hex-escape

// ۴) URL
❌ echo '<a href="' . $userInput . '">link</a>';        // javascript:alert(1) اجرا می‌شود
✅ $h = $esc->safeHref($userInput); echo '<a href="' . $esc->eUrl((string) $h) . '">link</a>';
                                                        // reason: whitelist طرح + encode segment
```

## 7. مثال استفاده (Usage)
کد بخش ۶ را در `src/Pure/Security/Escaper.php` ذخیره کنید:

```bash
bin/php -r '
require "src/Pure/Security/Escaper.php";
$x = new \Pure\Security\Escaper(); $in = "<script>alert(1)</script>";
echo $x->e($in), PHP_EOL;
echo $x->eJs($in), PHP_EOL;
echo $x->eUrl("q=ز&page=2"), PHP_EOL;
var_dump($x->safeHref("javascript:alert(1)"));
var_dump($x->safeHref("https://example.com/a?b=1"));
'
```

خروجی انتظاری:
```
&lt;script&gt;alert(1)&lt;/script&gt;
"\u003Cscript\u003Ealert(1)\u003C\/script\u003E"
q%3D%D8%B2%26page%3D2
bool(false)
string(24) "https://example.com/a?b=1"
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- CSP با inline script سازگار نیست؛ اگر inline لازم است فقط با nonce یک‌بارمصرف و بدون unsafe-inline.
- escaping جای sanitize محتوای غنی (editor HTML) را نمی‌گیرد؛ آن حوزه نیازمند sanitizer تخصصی است و از scope این پروژه خارج.
- htmlspecialchars درست عمل نمی‌کند اگر charset صفحه غیر UTF-8 باشد؛ charset در meta/header ثابت شود.
- خروجی JSON به‌صورت HTML با MIME اشتباه، حتی با encoding امن، خطر دارد؛ Content-Type درست الزامی است.
- href نسبت‌ها (`/path`) از parse_url scheme خالی می‌گذرند — همان‌جا (دامنه‌ی خودی) امن فرض می‌شود؛ برای دامنه‌ی خارجی افزودن whitelist لازم است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ echo/print مستقیم متغیر ورودی کاربر در viewها باقی نمانده (grep `<?= \$` بدون e())
- [ ] هدر CSP در response.php برای همه‌ی صفحات تنظیم می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.htmlspecialchars.php
- https://cheatsheetseries.owasp.org/cheatsheets/Cross_Site_Scripting_Prevention_Cheat_Sheet.html
- https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy
