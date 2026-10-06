# C-38 — Flash Messages

## 1. هدف (Purpose)
پیام‌های یک‌بارمصرف (Flash) بین دو درخواست با الگوی Post/Redirect/Get: ثبت پیام قبل از redirect، نمایش در درخواست بعدی و پاک‌شدن خودکار. چهار نوع استاندارد success/error/warning/info با رندر امن HTML. Scaffold مرجع: «scaffolds/session.php» (کلاس `Pure\Security\Session`) و سند C-23 (Session Manager).

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `declare(strict_types=1);`
- scaffold «scaffolds/session.php» — متدهای `set()/get()/remove()` و `flash()` یک‌بارمصرف
- سند C-23 (Session Manager) و آشنایی با الگوی Post/Redirect/Get (C-03)

## 3. مفهوم (Concept)
- پیام flash در Session ذخیره می‌شود چون بین دو درخواست HTTP باید زنده بماند.
- **یک‌بارمصرف**: در نخستین خواندن، داده از Session حذف می‌شود؛ refresh مجدد پیام را تکرار نمی‌کند.
- چهار نوع استاندارد: `success` (موفقیت)، `error` (خطای بحرانی)، `warning` (هشدار)، `info` (اطلاع).
- رندر فقط از راه متد امن انجام می‌شود؛ هر متن با `htmlspecialchars(ENT_QUOTES,'UTF-8')` escape می‌شود.
- نوع ناشناخته به `info` تبدیل می‌شود تا کلاس CSS دلخواه تزریق نشود (دفاع در برابر ورودی نامعتبر).

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | Flash در Session (این سند) | Query String ?msg= | Cookie موقت |
|---|---|---|---|
| دوام تا درخواست بعد | دقیقاً یک درخواست | تا رفرش/اشتراک‌گذاری | تا انقضا |
| ریسک امنیتی | پایین (سرورمحور) | URL تزریقی + XSS | ریسک دستکاری |
| نمایش در refresh | نه — پیام یک‌بار | بله — مزاحم | بله |
| حجم پیام | بدون محدودیت عملی | محدود (طول URL) | ۴ کیلوبایت |

جایگزین، ارسال پیام در Query String است؛ URL زشت می‌شود، پیام با اشتراک‌گذاری لینک لو می‌رود و escape فراموش‌شدنی است. Session-based flash این سه ریسک را حذف می‌کند.

## 5. طراحی (Design)
- کلاس `final` با تزریق `Pure\Security\Session`؛ داده در کلید ثابت `_flash_messages`.
- ساختار ذخیره: `نوع => آرایه‌ای از پیام‌ها` (چند پیام هم‌زمان ممکن است).
- `pull()` خواندن + حذف اتمی است؛ `render()` همان `pull()` را امن به HTML تبدیل می‌کند.
- نام نوع پیش از ساخت کلاس CSS اعتبارسنجی می‌شود (سفهرِ `success|error|warning|info`).
- `role="status"` برای اعلان به screen readerها.

## 6. پیاده‌سازی (Implementation)
فایل کامل `src/Pure/Web/Flash.php`:

```php
<?php
declare(strict_types=1);

namespace Pure\Web;

use Pure\Security\Session;

/** پیام‌های یک‌بارمصرف در Session — چهار نوع استاندارد + رندر امن */
final class Flash
{
    private const KEY = '_flash_messages';
    /** انواع مجاز — هر چیز دیگر به info تبدیل می‌شود */
    private const TYPES = ['success', 'error', 'warning', 'info'];

    public function __construct(private readonly Session $session) {}

    /** افزودن پیام با نوع؛ نوع ناشناخته ⇒ info */
    public function add(string $type, string $message): void
    {
        if (!in_array($type, self::TYPES, true)) {
            $type = 'info';
        }
        $all = (array) $this->session->get(self::KEY, []);
        $all[$type][] = $message;
        $this->session->set(self::KEY, $all);
    }

    public function success(string $message): void { $this->add('success', $message); }
    public function error(string $message): void   { $this->add('error', $message); }
    public function warning(string $message): void { $this->add('warning', $message); }
    public function info(string $message): void    { $this->add('info', $message); }

    /** خواندن و پاک‌کردن — یک‌بارمصرف؛ فراخوانی دوم آرایه‌ی خالی می‌دهد */
    public function pull(): array
    {
        $all = (array) $this->session->get(self::KEY, []);
        $this->session->remove(self::KEY);
        return $all;
    }

    /** رندر امن HTML — همه‌ی متن‌ها و نوع‌ها escape می‌شوند */
    public function render(): string
    {
        $out = '';
        foreach ($this->pull() as $type => $messages) {
            $t = htmlspecialchars((string) $type, ENT_QUOTES, 'UTF-8');
            foreach ((array) $messages as $m) {
                $out .= '<div class="flash flash-' . $t . '" role="status">'
                    . htmlspecialchars((string) $m, ENT_QUOTES, 'UTF-8')
                    . '</div>' . "\n";
            }
        }
        return $out;
    }
}
```

## 7. مثال استفاده (Usage)
کنترلر (ساخت پیام قبل از redirect) و layout (نمایش):

```php
// کنترلر: پس از ذخیره‌ی موفق فرم
$flash = new Pure\Web\Flash($session);
$flash->success('ثبت‌نام با موفقیت انجام شد');
header('Location: /dashboard'); exit;

// layout.php: نقطه‌ی نمایش پیام‌ها — خروجی امن است
echo $flash->render();
```

اجرا با `bin/php` و خروجی انتظاری:

```
$ bin/php -r 'require "src/autoload.php";
$s = Pure\Security\Session::start(); $f = new Pure\Web\Flash($s);
$f->success("ثبت‌نام با موفقیت انجام شد");
$f->error("<script>alert(1)</script>");
echo $f->render();'
<div class="flash flash-success" role="status">ثبت‌نام با موفقیت انجام شد</div>
<div class="flash flash-error" role="status">&lt;script&gt;alert(1)&lt;/script&gt;</div>
```

خروجی انتظاری دومین `render()` در همان درخواست: رشته‌ی خالی (پیام‌ها یک‌بارمصرف بودند).

## 8. محدودیت‌ها و هشدارها (Limitations)
- پیام‌ها فقط تا درخواست بعدی زنده‌اند؛ اگر درخواست بدون render بُرد (مثلاً exit وسط)، پیام می‌سوزد.
- Session باید پیش از هر خروجی start شده باشد (C-23).
- هرگز متن پیام را از ورودی خام کاربر نگیرید؛ اگر اجبار است، فقط پس از اعتبارسنجی.
- JSON و HTML دو مسیر جدا هستند؛ برای API از `pull()` استفاده کنید نه `render()`.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (escape کامل + whitelist نوع پیام)
- [ ] فراخوانی دومِ pull() همیشه آرایه‌ی خالی برمی‌گرداند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.htmlspecialchars.php
- https://www.php.net/manual/en/function.in-array.php
- https://www.php.net/manual/en/function.session-start.php
- https://www.php.net/manual/en/reserved.variables.session.php
