# S-39 — Session Security

## 1. هدف (Purpose)
ایمن‌سازی کامل چرخه‌ی عمر نشست (Session) در PHP خالص: پیکربندی امن کوکی نشست، مقابله با Session Hijacking و Session Fixation، و بازتولید شناسه‌ی نشست در نقاط حساس (به‌ویژه پس از ورود).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با اکستنشن پیش‌فرض `session`.
- اسکفولد `scaffolds/session.php` با کلاس `Pure\Security\Session` (start/regenerate/flash/destroy).
- TLS روی Production (شرط لازم برای فلگ `Secure`).
- مطالعه‌ی S-40 برای جزئیات کوکی و S-50 برای بازبینی انتشار.
- تمرین با `bin/php` قبل از اعمال تنظیمات روی سرور واقعی.

## 3. مفهوم (Concept)
PHP وضعیت کاربر را با یک شناسه‌ی تصادفی (Session ID) نگه می‌دارد که در کوکی `PHPSESSID` حمل می‌شود. دو تهدید اصلی:
- **Hijacking:** مهاجم شناسه را (از XSS، شبکه، لاگ‌ها) می‌دزدد و خود را کاربر جا می‌زند.
- **Fixation:** مهاجم شناسه‌ی معلوم خودش را به قربانی تحمیل می‌کند؛ پس از ورود، نشست مهاجم همان نشست قربانی می‌شود.
سه خط دفاعی: کوکی سخت‌گیرانه، پذیرش شناسه فقط از کوکی با Strict Mode، و بازتولید شناسه در نقاط ارتقای اعتبار.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| نشست PHP + کوکی سخت‌گیرانه | پشتیبانی بومی، ابطال سمت سرور | نیازمند تنظیم دقیق ini | ✅ انتخاب‌شده |
| شناسه نشست در URL (`use_trans_sid`) | سازگاری با مرورگر بی‌کوکی | نشت SID در لاگ/ریفِرر/بوکمارک | ❌ ممنوع |
| JWT Stateless به‌جای نشست | بدون State سمت سرور | ابطال فوری دشوار، Flash ناممکن | ❌ خارج از دامنه |

جایگزین بررسی‌شده: JWT — چون ابطال فوری و پیام‌های Flash به State سمت سرور نیاز دارند و نشست PHP هر دو را رایگان می‌دهد، رد شد.

## 5. طراحی (Design)
- `Session::start()` پیش از هر بایت خروجی؛ تنظیمات صریح به‌جای اتکا به php.ini سرور.
- کوکی نشست: `HttpOnly` + `Secure` + `SameSite=Strict` + پیشوند `__Host-`.
- `use_strict_mode=1` و `use_only_cookies=1`: شناسه‌ی تعریف‌نشده و منبع URL رد می‌شود.
- بازتولید شناسه: پس از ورود، تغییر رمز، تغییر Role، و هر ۳۰ دقیقه.
- عمر نشست: `gc_maxlifetime` کوتاه سمت سرور + Timeout بی‌کاری در اپ.
- داده‌های حساس نشست فقط سمت سرور می‌مانند؛ در کوکی نشست فقط SID سفر می‌کند.
- پس از تغییر نقش/رمز: `regenerate(true)` + پاک‌سازی داده‌های نشست قدیمی.
- رویدادهای نشست (ورود، regenerate، ابطال) به لاگ امنیتی S-48 سپرده می‌شوند.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — session_start بدون پیکربندی:**
```php
session_start(); // تنظیمات نامعلوم سرور
```
دلیل ناامنی: کوکی بدون HttpOnly از JS خواندنی است (XSS → سرقت نشست)، بدون Secure از HTTP نیز ارسال می‌شود، `use_trans_sid` ممکن است SID را در URL بگذارد، و پس از ورود شناسه بازتولید نمی‌شود → Fixation.

✅ **امن — شروع ساختاریافته:**
```php
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', '1440');
session_name('__Host-sid');
session_set_cookie_params([
    'lifetime' => 0, 'path' => '/', 'secure' => true,
    'httponly' => true, 'samesite' => 'Strict',
]);
session_start();
if (!isset($_SESSION['created'])) {
    $_SESSION['created'] = time();
} elseif (time() - $_SESSION['created'] > 1800) {
    session_regenerate_id(true);
    $_SESSION['created'] = time();
}
```
دلیل امنیت: HttpOnly علیه XSS، Secure علیه نشت شبکه، Strict علیه Fixation، و بازتولید دوره‌ای علیه Hijacking طولانی‌مدت.

پیاده‌سازی مرجع و تست‌شده در `scaffolds/session.php`؛ این کد را مستقیم در اپ تکرار نکنید.

## 7. مثال استفاده (Usage)
```bash
bin/php -r 'require "scaffolds/session.php";
\Pure\Security\Session::start();
$_SESSION["uid"] = 42;
\Pure\Security\Session::regenerate();
echo \Pure\Security\Session::flash("ok", "خوش آمدید");
\Pure\Security\Session::destroy();'
```
خروجی انتظاری: متن «خوش آمدید»؛ هدر `Set-Cookie: __Host-sid=...; Secure; HttpOnly; SameSite=Strict; Path=/` و حذف کوکی پس از destroy.

## 8. محدودیت‌ها و هشدارها (Limitations)
- هر هدر/کوکی باید پیش از هر خروجی HTML ارسال شود؛ وگرنه «headers already sent» می‌گیرید.
- `SameSite=Strict` کوکی را روی ناوبری ورودی خارجی نمی‌فرستد؛ اگر جریان ورود از سرویس دیگر دارید، آگاهانه و مستند به `Lax` برگردید.
- پیشوند `__Host-` نیازمند HTTPS و بدون Domain است؛ روی دامنه‌های تستی بدون TLS کار نمی‌کند.
- این سند جایگزین TLS نیست؛ فلگ Secure بدون HTTPS در عمل بی‌اثر می‌ماند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (HttpOnly + Secure + SameSite + Strict Mode)
- [ ] regenerate پس از Login و تغییر امتیاز فراخوانی می‌شود

## 10. منابع و ارجاعات (References)
- php.net: `session_set_cookie_params`، `session_regenerate_id`، `ini.session`
- OWASP: Session Management Cheat Sheet (مرجع)
