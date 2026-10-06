# S-47 — Error Handling Security

## 1. هدف (Purpose)
جلوگیری از افشای اطلاعات از طریق خطاها: در Production پیام عمومی + شناسه‌ی خطا (Error ID) به کاربر داده شود و جزئیات کامل فقط در لاگ امن ثبت گردد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x.
- `scaffolds/error-handler.php` با کلاس `Pure\Core\ErrorHandler`.
- `display_errors=Off` طبق S-45 و لاگ امن طبق S-48.

## 3. مفهوم (Concept)
پیام خطای خام برای توسعه‌دهنده گنج است و برای مهاجم هم: مسیرهای فایل، نسخه‌ی PHP، قطعه‌ی SQL، نام فیلدها و ساختار کد. الگوی امن:
1) خطای کامل **در لاگ** با یک شناسه‌ی تصادفی (Error ID)؛
2) کاربر فقط پیام عمومی + همان ID می‌بیند تا پشتیبانی بتواند خطا را بیابد؛
3) هیچ مسیر/تریس/کوئری در پاسخ HTTP نمی‌آید.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| نمایش خطا در Production | عیب‌یابی فوری | افشای Path/SQL/ساختار | ❌ |
| پیام عمومی + Error ID + لاگ کامل | امن + قابل عیب‌یابی | یک لایه‌ی کد اضافه | ✅ انتخاب‌شده |
| بی‌صدا کردن خطا با @ | صفحه نمی‌شکند | خطا ناپدید می‌شود؛ لاگ هم نمی‌آید | ❌ ممنوع |

جایگزین: نمایش خطا فقط به IP توسعه‌دهنده — با هدر XFF قابل جعل است و با کش ناسازگار؛ رد شد.

## 5. طراحی (Design)
- ثبت سراسری: `set_exception_handler` + `set_error_handler` (+ shutdown در scaffolds).
- تولید Error ID با `bin2hex(random_bytes(8))` در لحظه‌ی خطا.
- پاسخ پیش‌فرض: ۵۰۰ عمومی برای خطاهای سیستم؛ اعتبارسنجی‌ها پیام تعاملی مشخص می‌دهند.
- محیط dev: همان کلاس با environment=development خطا را کامل (و Escape‌شده) نمایش می‌دهد.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — نمایش خام خطا:**
```php
try {
    $db->query($sql);
} catch (PDOException $e) {
    echo 'خطا: ' . $e->getMessage();                    // شامل قطعه‌ی SQL و DSN
    echo '<pre>' . $e->getTraceAsString() . '</pre>';    // مسیرها و ساختار کد
}
```
دلیل ناامنی: پیام PDO مسیر/DSN/کوئری را افشا می‌کند؛ مهاجم نقشه‌ی درونی اپ را می‌گیرد و سایر صفحات هم با همین الگو افشا می‌شوند.

✅ **امن — ErrorHandler با Error ID:**
```php
<?php
namespace Pure\Core;

final class ErrorHandler
{
    private static ?self $i = null;
    private string $env = 'production';

    public static function instance(): self { return self::$i ??= new self(); }
    public function environment(string $env): self { $this->env = $env; return $this; }

    public function register(): void
    {
        set_exception_handler(fn(\Throwable $e) => $this->handle($e));
        set_error_handler(function (int $no, string $msg, string $file, int $line): bool {
            if (!(error_reporting() & $no)) return false;
            throw new \ErrorException($msg, 0, $no, $file, $line);
        });
        ini_set('display_errors', $this->env === 'development' ? '1' : '0');
    }

    public function handle(\Throwable $e): void
    {
        $id = bin2hex(random_bytes(8)); // شناسه‌ی پیگیری برای کاربر
        error_log(sprintf(
            '[%s] %s: %s @ %s:%d',
            $id, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()
        ));
        http_response_code(500);
        if ($this->env === 'development') {
            echo htmlspecialchars((string) $e, ENT_QUOTES, 'UTF-8');
            return;
        }
        header('Content-Type: text/html; charset=UTF-8');
        echo 'خطای داخلی رخ داد. کد پیگیری: ' . $id;
    }
}

// Boot:
// \Pure\Core\ErrorHandler::instance()->register();
```
دلیل امنیت: جزئیات فقط در لاگ؛ کاربر پیام ثابت + ID تصادفی می‌بیند؛ خروجی محیط dev هم با htmlspecialchars ایمن است.

پیاده‌سازی کامل (شامل Fatal/Shutdown با `register_shutdown_function` و `error_get_last`) در `scaffolds/error-handler.php`.

## 7. مثال استفاده (Usage)
```bash
bin/php -r 'require "scaffolds/error-handler.php";
\Pure\Core\ErrorHandler::instance()->register();
throw new RuntimeException(" تست درگاه پرداخت ");'
```
خروجی انتظاری در Production: «خطای داخلی رخ داد. کد پیگیری: 3f9a1c55e2b84d10» و خطای کامل در لاگ؛ در development متن کامل استثنا.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Fatal Errorهای سخت (مثل exhaustion حافظه) ممکن است پیش از هندلر پایان یابند؛ پوشش Shutdown در scaffolds الزامی است.
- Error ID فقط با دسترسی به لاگ مفید است؛ ابزار جست‌وجوی لاگ یا دسترسی ادمین لازم است.
- پیام عمومی نباید وضعیت را قابل حدس کند (مثلاً «کاربر موجود نیست»)؛ بحث شمارش‌پذیری در S-49.
- لاگ خطاها خودش می‌تواند حاوی داده‌ی حساس باشد؛ سیاست S-48 را رعایت کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون Stack/Path در پاسخ، Error ID، لاگ کامل)
- [ ] هیچ catch خالی یا @ برای بی‌صدا کردن خطا وجود ندارد

## 10. منابع و ارجاعات (References)
- php.net: `set_exception_handler`، `set_error_handler`، `ErrorException`
- OWASP: Error Handling Cheat Sheet (مرجع)
