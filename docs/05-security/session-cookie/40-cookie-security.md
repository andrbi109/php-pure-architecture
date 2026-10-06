# S-40 — Cookie Security

## 1. هدف (Purpose)
تعریف سیاست امن صدور و مصرف کوکی‌ها در اپ PHP خالص: پرچم‌های اجباری، محدوده‌ی Path/Domain، و امضای مقدار کوکی با HMAC تا هیچ داده‌ی سمت کاربر بدون تأیید صحت مصرف نشود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x.
- کلید HMAC با طول ≥ ۳۲ بایت از `scaffolds/crypto.php` یا S-44 (KeyRing با kid).
- آشنایی با S-39 (کوکی نشست) و `scaffolds/response.php`.

## 3. مفهوم (Concept)
کوکی ورودیِ کنترل‌شده‌ی کاربر است، نه حافظه‌ی سرور: هر مقدارش قابل دیدن و دستکاری است. دو قانون:
1) **حداقل افشا:** فقط شناسه/پرچم ساده در کوکی؛ داده‌ی اصلی سمت سرور بماند.
2) **صحت‌سنجی:** اگر داده در کوکی ضروری است، با HMAC امضا شود و هنگام خواندن با `hash_equals` تأیید شود؛ امضای نامعتبر = کوکی ناموجود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| مقدار خام + اعتماد سرور | ساده‌ترین | دستکاری آزاد → ارتقای نقش | ❌ ممنوع |
| کوکی امضاشده (HMAC) | ضد دستکاری، بدون وابستگی | محرمانگی ندارد | ✅ انتخاب‌شده |
| کوکی رمزنگاری‌شده | محرمانگی + صحت | پیچیدگی و چرخش کلید | 🔶 فقط داده حساس |

جایگزین: رمزنگاری کامل مقدار با `scaffolds/crypto.php`؛ برای «remember me» و توکن‌های معنادار توصیه می‌شود، اما برای پرچم‌های ساده امضا سریع‌تر و کافی است.

## 5. طراحی (Design)
- قالب مقدار: `base64(payload)|expiry.hexmac` و امضا روی `name|blob`.
- پرچم‌های ثابت: `Secure; HttpOnly; SameSite=Strict; Path=/` و بدون `Domain`.
- نام کوکی حساس با پیشوند `__Host-` (ریزش به subdomain حذف می‌شود).
- خواندن = تأیید امضا + انقضا؛ هر دو ناموفق ⇒ `null`.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — اعتماد به کوکی خام:**
```php
setcookie('role', 'admin');
if ($_COOKIE['role'] === 'admin') { grantAdminPanel(); }
```
دلیل ناامنی: کاربر در DevTools مقدار را به admin تغییر می‌دهد → ارتقای نقش؛ نبود پرچم‌ها نیز نشت (بدون Secure/HttpOnly) و CSRF (بدون SameSite) را باز می‌گذارد.

✅ **امن — CookieManager کامل با امضا:**
```php
<?php
namespace Pure\Security;

final class CookieManager
{
    public function __construct(private string $hmacKey) {
        if (strlen($hmacKey) < 32) {
            throw new \InvalidArgumentException('کلید HMAC باید >= ۳۲ بایت باشد');
        }
    }

    public function set(string $name, string $value, int $ttl = 86400): void {
        $exp  = time() + $ttl;
        $blob = base64_encode($value) . '|' . $exp;
        $mac  = bin2hex(hash_hmac('sha256', $name . '|' . $blob, $this->hmacKey, true));
        header(sprintf(
            'Set-Cookie: %s=%s; Expires=%s; Path=/; Secure; HttpOnly; SameSite=Strict',
            rawurlencode($name), rawurlencode($blob . '.' . $mac),
            gmdate('D, d M Y H:i:s', $exp) . ' GMT'
        ));
    }

    public function get(string $name): ?string {
        $raw = $_COOKIE[$name] ?? null;
        if ($raw === null || substr_count($raw, '.') !== 1) return null;
        [$blob, $mac] = explode('.', $raw, 2);
        $expected = bin2hex(hash_hmac('sha256', $name . '|' . $blob, $this->hmacKey, true));
        if (!hash_equals($expected, $mac)) return null;      // دستکاری ⇒ نامعتبر
        [$b64, $exp] = explode('|', $blob);
        if ((int) $exp < time()) return null;                // انقضا ⇒ نامعتبر
        return base64_decode($b64, true) ?: null;
    }

    public function delete(string $name): void {
        header('Set-Cookie: ' . rawurlencode($name) .
            '=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Strict');
        unset($_COOKIE[$name]);
    }
}
```
دلیل امنیت: مقایسه با `hash_equals` (ضد Timing Attack)، امضا شامل نام و انقضا، پرچم‌های کامل، و پنجره‌ی انقضای کوتاه.

### جدول فلگ‌ها

| فلگ | الزام | دلیل |
|---|---|---|
| `Secure` | همیشه در Production | ارسال فقط روی HTTPS |
| `HttpOnly` | همه‌ی کوکی‌های اپ | خواندنی نبودن از JS (XSS) |
| `SameSite=Strict` | پیش‌فرض | عدم ارسال در درخواست کراس‌سایت (CSRF) |
| `Path=/` | پیش‌فرض | مسیر کوچک‌تر فقط آگاهانه |
| `Domain` | تعیین نشود | محدود به هاست فعلی |
| `Max-Age/Expires` | کوتاه و مشخص | کاهش پنجره‌ی سوءاستفاده |
| `__Host-` | کوکی‌های حساس | ضد حمله‌ی کوکی به subdomain |

## 7. مثال استفاده (Usage)
```bash
bin/php -r 'require "scaffolds/config.php";
\Pure\Core\Config::instance()->loadEnv("/etc/myapp/.env");
$key = \Pure\Core\Config::instance()->get("APP_COOKIE_KEY");
$c = new \Pure\Security\CookieManager($key);
$c->set("theme", "dark", 3600);
var_dump($c->get("theme"));
$c->delete("theme");'
```
خروجی انتظاری: `string(4) "dark"`؛ پس از دستکاری مقدار در مرورگر، خروجی `NULL` می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- امضا محرمانگی نمی‌دهد؛ payload برای کاربر قابل خواندن است.
- تغییر الگوی امضا همه‌ی کوکی‌های موجود را باطل می‌کند؛ با kid در S-44 مدیریت کنید.
- در تست محلی بدون HTTPS، فلگ `Secure` ارسال کوکی را می‌بندد؛ غیرفعال‌سازی فقط با تصمیم مستند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (HMAC + hash_equals + پرچم‌های کامل)
- [ ] هیچ تصمیم مجوزی از کوکی امضانشده گرفته نمی‌شود

## 10. منابع و ارجاعات (References)
- php.net: `setcookie`، `hash_hmac`، `hash_equals`
- OWASP: Session Management / Cookie Security Cheat Sheets (مرجع)
