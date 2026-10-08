# S-24 — CSRF

## 1. هدف (Purpose)
مقابله با Cross-Site Request Forgery در تمام فرم‌های تغییردهنده‌ی وضعیت: توکن تصادفی ذخیره در Session + امضای HMAC، Double Submit Cookie، و SameSite — با ارجاع به scaffolds/csrf.php.

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/session.php (Session امن با هدرهای صحیح)
- Secret اپ حداقل ۳۲ بایت از scaffolds/config.php / .env
- scaffolds/csrf.php با کلاس `Pure\Security\Csrf`
- آشنایی با اصل: هر متد تغییردهنده POST/PUT/DELETE باید توکن داشته باشد

## 3. مفهوم (Concept)
CSRF یعنی مرورگرِ احرازشده‌ی قربانی، درخواست مخرب از سایت دیگر ارسال می‌کند و کوکی به‌طور خودکار ضمیمه می‌شود. دفاع پایه: توکن یکتای per-session که فقط خود صفحه می‌داند و در فرم درج می‌شود؛ سرور در submit آن را با `hash_equals` می‌سنجد. تقویت HMAC: توکن خام با secret اپ امضا می‌شود تا توکن جعلی حتی با نشت رمز session قابل قبول نباشد. Double Submit Cookie لایه‌ی دوم است (کوکی + فیلد فرم باید برابر باشند) و SameSite=Lax/Strict جلوی ارسال خودکار کوکی در navigationهای بین‌سایتی را می‌گیرد. GET هرگز تغییر وضعیت نمی‌دهد — بدون این شرط، دفاع CSRF بی‌معناست.

## 4. تحلیل گزینه‌ها (Trade-offs)

| دفاع | پوشش | عیب | وضعیت |
|---|---|---|---|
| توکن Session + HMAC (این سند) | کامل فرم‌های داخلی | هر فرم نیاز به فیلد | ✅ انتخاب‌شده |
| SameSite=Lax/Strict | بیشتر حملات بین‌سایتی | مرورگر قدیمی/حالت خاص | ✅ لایه‌ی دوم |
| Double Submit Cookie | بدون state سمت سرور | subdomain قابل دستکاری | ✅ لایه‌ی سوم |
| Origin/Referer header | ساده | قابل حذف در برخی سناریوها | ⚠️ مکمل |
| CORS | فقط JS فراخوان | فرم HTML را نمی‌پوشاند | ⚠️ مکمل |
| بدون توکن | هیچ | — | ❌ ممنوع |

مقایسه با جایگزین: Origin-check به‌تنهایی در برخی مرورگرها/پروکسی‌ها ناقص است؛ توکن امضاشده مستقل از هدرهای قابل جعل کار می‌کند و SameSite فقط حاشیه‌ی امن اضافه می‌دهد نه دفاع اصلی.

## 5. طراحی (Design)
- `token()`: اگر در Session نیست، `bin2hex(random_bytes(16))` تولید و ذخیره؛ خروجی `raw.HMAC(raw, secret)`
- `hiddenField()`: input مخفی escape‌شده برای فرم؛ `validate()`: دو چک hash_equals (امضا و انطباق Session)
- `requireValid()`: در مسیر میان‌افزار همه‌ی POST/PUT/DELETE الزامی؛ GET بدون توکن
- کوکی دابل‌سابمیت: `doubleSubmitCookieValue()` با SameSite=Strict، Secure، HttpOnly برای کوکی
- چرخش توکن پس از لاگین (session_regenerate_id) برای جلوگیری از fixation
- **قرارداد Provider در Middleware (رفع N9)**: اگر session فعال است ولی هنوز توکنی ندارد، provider باید همان‌جا توکن بسازد (generate-on-first-request) و هرگز برای session فعال null برنگرداند؛ null فقط وقتی معنا دارد که هیچ credential محیطی (session/cookie) وجود ندارد — در آن حالت سطح حمله‌ی CSRF وجود ندارد و عبور درخواست هم‌خوان OWASP است.

## 6. پیاده‌سازی (Implementation)
پیاده‌سازی کامل در `scaffolds/csrf.php`؛ هسته‌ی منطق:

```php
$raw = $session->get('_csrf_raw') ?? bin2hex(random_bytes(16)); // توکن خام per-session
$token = $raw . '.' . hash_hmac('sha256', $raw, $secret);       // امضای HMAC
// اعتبارسنجی دو مرحله‌ای:
[$r, $sig] = explode('.', $provided, 2);
if (!hash_equals(hash_hmac('sha256', $r, $secret), $sig)) { return false; } // امضا
return is_string($sessionRaw) && hash_equals($sessionRaw, $r);              // انطباق session
```

همراه با هدر/کوکی:

```php
setcookie('csrf', $csrf->doubleSubmitCookieValue(), [
    'expires' => 0, 'path' => '/', 'secure' => true,
    'httponly' => false, 'samesite' => 'Strict', // فیلد فرم باید با این کوکی برابر باشد
]);
header('Set-Cookie: session=...; HttpOnly; Secure; SameSite=Lax');
```

❌ **ناامن (بدون توکن):**
```php
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $db->exec("DELETE FROM users WHERE id = " . (int) $_POST['id']); // هر سایتی می‌تواند فرم ارسال کند
}
```
دلیل: درخواست فقط به کوکی اعتماد می‌کند و کوکی خودکار ضمیمه می‌شود؛ فرم مخرب در سایت دیگر با auto-submit قابل اجراست.

✅ **امن:**
```php
$csrf->requireValid(); // میان‌افزار قبل از handler — امضا + انطباق session با hash_equals
```
دلیل: فرم بدون توکن معتبر امضاشده‌ی متعلق به همان session رد می‌شود؛ درخواست cross-site به توکن دسترسی ندارد.

## 7. مثال استفاده (Usage)
با scaffolds/csrf.php و scaffolds/session.php:

```bash
bin/php -r '
require "scaffolds/csrf.php"; require "scaffolds/session.php";
$session = (new \Pure\Security\Session())->start();
$csrf = new \Pure\Security\Csrf(hash("sha256", "app-secret-from-env"), $session);
$t1 = $csrf->token();
var_dump($csrf->validate($t1));                      // معتبر
var_dump($csrf->validate("deadbeef.deadbeef"));      // امضای جعلی
$t2 = explode(".", $t1); $t2[1] = str_repeat("0", 64);
var_dump($csrf->validate(implode(".", $t2)));        // امضای دستکاری‌شده
echo substr($csrf->hiddenField(), 0, 34), PHP_EOL;
'
```

خروجی انتظاری:
```
bool(true)
bool(false)
bool(false)
<input type="hidden" name="_csrf" value=
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- توکن per-session است؛ چند tab هم‌زمان مشکلی ندارد اما بدون رفرش فرم قدیمی (منقضی session) رد می‌شود — پیام کاربرپسند لازم است.
- Double Submit Cookie با subdomain مشترک مخاطره دارد؛ domain کوکی را دقیق تنظیم کنید.
- AJAX باید توکن را از هدر `X-CSRF-Token` بفرستد؛ validate() آن را از $_POST یا هدر می‌خواند.
- SameSite جلوی حملات same-site (subdomain آلوده) را نمی‌گیرد؛ کنترل subdomain مستقل لازم است.
- logout با GET هرگز؛ تغییر وضعیت فقط POST + توکن.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] تمام فرم‌های POST توکن hidden دارند و میان‌افزار requireValid فعال است
- [ ] کوکی session با SameSite و Secure و HttpOnly تنظیم شده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-equals.php
- https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html
- https://owasp.org/www-community/attacks/csrf
