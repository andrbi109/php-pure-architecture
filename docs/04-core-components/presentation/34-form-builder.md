# C-34 — Form Builder سبک

## 1. هدف (Purpose)
ابزاری سبک برای ساخت فرم‌های HTML امن در PHP خالص: تولید فیلدها، تزریق خودکار توکن CSRF، پرکردن مقادیر قبلی (Old Input) پس از رد اعتبارسنجی و نمایش خطاها زیر هر فیلد. پایه‌ی امنیتی آن scaffold «scaffolds/csrf.php» (کلاس `Pure\Security\Csrf`) است.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `declare(strict_types=1);`
- scaffold «scaffolds/csrf.php» — متدهای `hiddenField()` و `requireValid()`
- scaffold «scaffolds/session.php» برای Old Input و خطاها (ببینید C-23 و C-38)

## 3. مفهوم (Concept)
- FormBuilder فقط «نمایش» می‌سازد؛ اعتبارسنجی همیشه سمت سرور انجام می‌شود.
- **CSRF خودکار**: `open()` توکن را با `Csrf::hiddenField()` داخل فرم می‌گذارد و پردازش POST با `requireValid()` بسته می‌شود.
- **Old Input**: پس از redirect در الگوی Post/Redirect/Get مقادیر تایپ‌شده از Session خوانده می‌شود؛ رمز عبور هرگز برنمی‌گردد. خطاها آرایه‌ی `نام‌فیلد => پیام` هستند و زیر کنترل مربوطه، escape‌شده، رندر می‌شوند.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | FormBuilder دستی (این سند) | HTML خام در هر قالب | فریم‌ورک کامل |
|---|---|---|---|
| CSRF خودکار | بله | مستعد فراموشی | بله |
| Old Input متمرکز | بله | تکرار در هر فرم | بله |
| نمایش خطا یکنواخت | بله | متغیر | بله |
| وابستگی | صفر | صفر | سنگین |
| کنترل کامل markup | کامل | کامل | محدود |

جایگزین، نوشتن HTML خام است؛ سریع اما سه خطای امنیتی رایج (فراموشی CSRF، escape نشدن مقدار، ناهماهنگی خطاها) در هر فرم تکرار می‌شود. FormBuilder این سه نگرانی را در یک نقطه قفل می‌کند.

## 5. طراحی (Design)
- متدهای فیلد رشته‌ی HTML امن برمی‌گردانند؛ همه‌ی مقادیر از `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')` می‌گذرند.
- `open()` تگ form + hidden توکن CSRF؛ `close()` بستن فرم؛ خطا با `<small class="error">` زیر فیلد.
- `password` و فایل‌ها هرگز Old Input نمی‌گیرند؛ این قاعده در خود کلاس قفل شده است.

## 6. پیاده‌سازی (Implementation)
فایل کامل `src/Pure/Web/FormBuilder.php`:

```php
<?php
declare(strict_types=1);

namespace Pure\Web;

use Pure\Security\Csrf;

/** سازنده‌ی فرم امن: CSRF خودکار، Old Input، نمایش خطاها — همه‌ی خروجی‌ها escape */
final class FormBuilder
{
    public function __construct(
        private readonly Csrf $csrf,
        /** @var array<string,string> مقادیر قبلی پس از redirect */
        private readonly array $old = [],
        /** @var array<string,string> خطاهای اعتبارسنجی به‌ازای فیلد */
        private readonly array $errors = [],
    ) {}

    /** تگ form + توکن CSRF به‌طور خودکار */
    public function open(string $action, string $method = 'POST', string $enctype = ''): string
    {
        $enc = $enctype !== '' ? ' enctype="' . self::e($enctype) . '"' : '';
        return '<form action="' . self::e($action) . '" method="' . self::e(strtoupper($method))
            . '"' . $enc . ' novalidate>' . $this->csrf->hiddenField();
    }
    public function close(): string { return '</form>'; }
    public function text(string $name, string $label, string $type = 'text'): string
    {
        return $this->wrap($name, $label,
            '<input type="' . self::e($type) . '" name="' . self::e($name)
            . '" value="' . self::e((string) ($this->old[$name] ?? '')) . '">');
    }

    /** رمز عبور: هرگز مقدار قبلی برنمی‌گردد */
    public function password(string $name, string $label): string
    {
        return $this->wrap($name, $label,
            '<input type="password" name="' . self::e($name) . '" autocomplete="new-password">');
    }
    public function textarea(string $name, string $label, int $rows = 4): string
    {
        return $this->wrap($name, $label,
            '<textarea name="' . self::e($name) . '" rows="' . $rows . '">'
            . self::e((string) ($this->old[$name] ?? '')) . '</textarea>');
    }

    public function submit(string $label): string
    {
        return '<button type="submit">' . self::e($label) . '</button>';
    }
    /** برچسب + کنترل + خطای escape‌شده زیر فیلد */
    private function wrap(string $name, string $label, string $control): string
    {
        $err = $this->errors[$name] ?? null;
        return '<label>' . self::e($label) . $control
            . ($err !== null ? '<small class="error">' . self::e($err) . '</small>' : '')
            . '</label>';
    }
    private static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}
```

## 7. مثال استفاده (Usage)
کنترلر فرم ثبت‌نام با الگوی Post/Redirect/Get:

```php
$csrf = new Pure\Security\Csrf('…secret-32-byte-hex…', $session);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf->requireValid(); // بدون توکن معتبر پردازش نمی‌شود
    $name = (string) ($_POST['name'] ?? '');
    $email = (string) ($_POST['email'] ?? '');
    $errors = [];
    if ($name === '') $errors['name'] = 'نام الزامی است';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors['email'] = 'ایمیل نامعتبر است';
    if ($errors !== []) {
        $session->flash('old', ['name' => $name, 'email' => $email]);
        $session->flash('errors', $errors);
        header('Location: /register'); exit;
    }
}
$form = new Pure\Web\FormBuilder($csrf, (array) $session->flash('old', []), (array) $session->flash('errors', []));
echo $form->open('/register');
echo $form->text('name', 'نام کامل');
echo $form->text('email', 'ایمیل', 'email');
echo $form->password('password', 'رمز عبور');
echo $form->submit('ثبت‌نام');
echo $form->close();
```

اجرا با `bin/php` و خروجی انتظاری:

```
$ bin/php -r 'require "src/autoload.php";
$f = new Pure\Web\FormBuilder(new Pure\Security\Csrf(str_repeat("a", 32), Pure\Security\Session::start()));
echo $f->text("name", "نام کامل");'
<label>نام کامل<input type="text" name="name" value=""></label>
```

اگر کاربر ایمیل خراب بفرستد، پس از redirect فیلد `name` پر می‌ماند و `<small class="error">ایمیل نامعتبر است</small>` زیر فیلد ایمیل ظاهر می‌شود؛ توکن CSRF به‌صورت hidden داخل فرم است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- فقط فیلدهای پایه پوشش داده شده‌اند؛ فیلد پیچیده (select، آپلود) را با partial بسازید.
- Old Input را فقط برای فیلدهای غیرحساس در Session ذخیره کنید تا داده لو نرود.
- توکن CSRF باید پیش از خواندن `$_POST` با `requireValid()` سنجیده شود؛ رندر فرم به‌تنهایی کافی نیست.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (CSRF خودکار + escape کامل خروجی)
- [ ] رمز عبور و فایل هرگز در Old Input برنمی‌گردند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.htmlspecialchars.php
- https://www.php.net/manual/en/function.filter-var.php
- https://www.php.net/manual/en/function.password-hash.php
