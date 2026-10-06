# S-35 — User Enumeration

> پوشه‌ی حملات امنیتی · سطح خطر: متوسط (Medium) · OWASP A07:2021 — Identification and Authentication Failures · مرتبط با سند S-34

## 1. هدف (Purpose)
متوقف‌کردن فهرست‌سازی کاربران از طریق پیام‌ها و زمان‌بندی پاسخ‌ها: «Login»، «Reset رمز» و «ثبت‌نام» باید برای کاربر موجود و ناموجود **پاسخ یکسان** با **زمان یکسان** بدهند، تا مهاجم نتواند لیست ایمیل‌های معتبر بسازد.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولدها: `scaffolds/crypto.php`، `scaffolds/rate-limiter.php` (`Pure\Security\RateLimiter`)، `scaffolds/logger.php`.
- خط پایه‌ی رمز عبور: `password_hash`/`password_verify` (bcrypt/argon2) — هیچ هش سریع (md5/sha1) نیست.
- خوانش سند S-34 (مقایسه‌ی زمان-ثابت) و S-12 (Session).

## 3. مفهوم (Concept)
سه نشت‌کننده‌ی وجود کاربر:
- **پیام**: «این ایمیل ثبت نشده» در برابر «رمز اشتباه است».
- **وضعیت HTTP**: 404 برای کاربر ناموجود در برابر 401 برای رمز غلط.
- **زمان**: مسیر «کاربر ناموجود» از `password_verify` (که عمداً کند است) عبور نمی‌کند و پاسخش سریع‌تر می‌آید؛ مهاجم تفاوت چند صد میلی‌ثانیه را اندازه می‌گیرد.
راه‌حل استاندارد: وقتی کاربر یافت نشد، `password_verify` با یک **هش دامی (dummy hash)** انجام می‌شود تا هر دو مسیر هم‌زمان شوند؛ پیام و کد وضعیت هم یکسان‌اند. در ثبت‌نام، پیام موفقیت ظاهری («اگر ایمیل تازه باشد، لینکی برایتان می‌فرستیم») و در reset هم پیام یکسان ارسال می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | نشتی پیام | نشتی زمان | پیچیدگی | وضعیت |
|---|---|---|---|---|
| پاسخ یکسان + dummy hash (زمان‌بندی ثابت) | حذف | حذف | کم | ✅ خط پایه |
| پاسخ یکسان بدون dummy hash | حذف | باقی است (اندازه‌پذیر) | کم | ⚠️ ناکافی |
| CAPTCHA برای هر تلاش | کاهش نرخ حدس | — | UX پایین + وابستگی | ⚠️ فقط بعد از الگو |
| RateLimiter روی IP/حساب | افزایش هزینه‌ی فهرست‌سازی | — | کم | ✅ مکمل الزامی |
| پیام‌های تفکیکی (وضع شفاف) | — | — | — | ❌ نقض سند |

مقایسه با جایگزین: بعضی سیستم‌ها «زمان‌بندی ثابت» را با sleep ثابت جعل می‌کنند؛ این، حداقل زمان را به حداکثر می‌چسباند اما با بار سرور بازی‌پذیر است و تست را خراب می‌کند؛ dummy hash عملاً همان کارِ گران‌قیمت (bcrypt) را در هر دو مسیر انجام می‌دهد و طبیعی‌تر است.

## 5. طراحی (Design)
قواعد سه مسیر:
- Login: پیام واحد «ایمیل یا رمز نادرست» + HTTP 401 برای هر دو حالت؛ کوئری و verify در هر دو مسیر اجرا شود.
- Reset: پاسخ همیشه «اگر حساب موجود باشد، لینک ارسال شد» + زمان‌بندی یکسان؛ ارسال واقعی فقط برای حساب موجود.
- Registration: پاسخ همیشه «اگر ایمیل تازه باشد، لینک فعال‌سازی می‌آید»؛ ایمیلِ «قبلاً ثبت‌شده» فقط به خودِ صاحب ایمیل می‌رود.
قواعد عرضه: یک `RateLimiter` روی کلید `login:ip+email`؛ پیام‌ها از constantهای ثابت کد می‌آیند نه از ورودی؛ لاگ‌های امنیتی می‌توانند دقیق باشند (درون لاگ وضعیت واقعی ذخیره می‌شود)، فقط پاسخ کلاینت یکسان است.

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — تفکیک پیام و زمان
$user = $repo->findByEmail($email);
if ($user === null) {
    throw new UnauthorizedHttpException('ایمیل ثبت نشده است');   // پیام + زمانِ سریع
}
if (!password_verify($password, $user->passwordHash)) {
    throw new UnauthorizedHttpException('رمز عبور نادرست');       // زمانِ کند
}
// دلیل خطر: مهاجم با پیام‌های متفاوت و تفاوت زمان‌سنجی (~۰٫۳s bcrypt)
// لیست ایمیل‌های معتبر می‌سازد و فقط آن‌ها را حمله‌ی رمز می‌کند.
```

```php
// ✅ امن — مسیر واحد، پیام واحد، زمان یکسان با هش دامی
use Pure\Security\RateLimiter;

final readonly class LoginService {
    private const MSG = 'ایمیل یا رمز نادرست';
    public function login(string $email, string $password, RateLimiter $rl): void {
        $key = RateLimiter::key('login', $email);
        if ($rl->tooManyAttempts($key)) { throw new RuntimeException(self::MSG); } // ثبت اتمی تلاش

        $user = $this->repo->findByEmail($email);
        // هش دامی: هزینه‌ی bcrypt در هر دو مسیر پرداخت می‌شود
        $hash = $user->passwordHash ?? password_hash(random_bytes(16), PASSWORD_DEFAULT);
        $ok = password_verify($password, $hash) && $user !== null;
        if (!$ok) { throw new RuntimeException(self::MSG); }       // پیام/وضعیت/زمان یکسان
        $this->session->regenerate()->set('uid', $user->id);
    }
}
// دلیل امن بودن: password_verify در هر دو مسیر اجرا می‌شود (زمان هم‌گن)، پیام
// از ثابت می‌آید و status یکسان است؛ اندازه‌گیری آماری مهاجم نتیجه‌ای ندارد.
```

## 7. مثال استفاده (Usage)
از ریشه‌ی پروژه با `bin/php`:
```bash
$ bin/php -r '$h = password_hash("x", PASSWORD_DEFAULT);
$d = password_hash(random_bytes(16), PASSWORD_DEFAULT);
$t0 = microtime(true); password_verify("wrong", $h);
$t1 = microtime(true); password_verify("wrong", $d);
printf("ms1=%.0f ms2=%.0f\n", ($t1-$t0)*1000, (microtime(true)-$t1)*1000);'
ms1=92 ms2=95   ← زمانِ هر دو مسیر در همان مرتبه است (خروجی عددی متغیر)
```
خروجی انتظاری: تفاوت زمانی معنادار بین «کاربر موجود/ناموجود» دیده نمی‌شود؛ پیام هر دو مسیر یکی است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- در reset، «پیام یکسان» باید در پاسخِ API هم رعایت شود (همان status و همان schema JSON)، وگرنه کلاینت‌های مهاجم از body استخراج می‌کنند.
- ثبت‌نام با شماره موبایل/SMS هم همین قواعد را دارد؛ متن پیامک برای موجود/ناموجود یکسان ارسال می‌شود.
- dummy hash روی هر درخواست، CPU می‌سوزاند؛ در کنار RateLimiter هزینه مقرون است اما بدون محدودسازی نرخ، خودش DoS سطحی می‌شود.
- صفحات عمومی (پروفایل عمومی، forgot-username) نباید اصلاً وضعیت وجود را منعکس کنند؛ بازطراحی سمت محصول لازم است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] پیام، کد وضعیت و زمانِ سه مسیر Login/Reset/Registration برای موجود/ناموجود یکسان است

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.password-verify.php
- OWASP Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
- OWASP (Account Enumeration): https://owasp.org/www-project-web-security-testing-guide/latest/4-Web_Application_Security_Testing/03-Identity_Management_Testing/04-Testing_for_Enumerations
