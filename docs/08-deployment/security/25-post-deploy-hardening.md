# D-25 — Security Hardening پس از Deploy

## 1. هدف (Purpose)
بلافاصله پس از انتشار نسخه در Production، محیط باید از حالت «توسعه» به حالت عملیاتی سخت‌گیری‌شده (Hardened) منتقل شود: خاموش‌کردن نمایش خطاها، پنهان‌سازی اطلاعات حساس، اعمال هدرهای امنیتی و اجرای یک چک‌اسکریپت تکرارپذیر. این مرحله آخرین گیتِ الزامی هر Pipeline است؛ اگر شکست بخورد، انتشار باید متوقف و Rollback انجام شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x با دسترسی نوشتن به `php.ini` یا مسیر `conf.d` سرور.
- دسترسی به پیکربندی Nginx و امکان `nginx -t` و `nginx -s reload`.
- مخزن معماری خالص: `bin/php`، `scripts/verify-php-env.php`، `tests/security-audit.php`.
- اجرای همه اسکریپت‌ها فقط با `bin/php`؛ بدون Composer و بدون وابستگی خارجی.

## 3. مفهوم (Concept)
Hardening یعنی کاهش سطح حمله بدون تغییر منطق برنامه و در سه لایه انجام می‌شود:
1. **لایه PHP**: تنظیمات ini سخت‌گیرانه — خطا ثبت شود، نه نمایش؛ اطلاعات نسخه پنهان بماند.
2. **لایه وب‌سرور**: هدرهای امنیتی استاندارد و `server_tokens off` در Nginx.
3. **لایه فایل‌سیستم**: نبود هیچ فایل افشاگر (`phpinfo`، `.git`، `*.bak`، `*.sql`، `debug`) در ریشه عمومی.

اصل کلیدی: information disclosure کوچک‌ترین درِ نفوذ است؛ هر بایت اضافی در پاسخ HTTP یک سیگنال رایگان به مهاجم است.

## 4. تحلیل گزینه‌ها (Trade-offs)
| مورد | مقدار توسعه | مقدار Production | ریسک در نبودِ آن |
|---|---|---|---|
| `display_errors` | On | Off | افشای مسیر، کوئری و ساختار کد |
| `log_errors` | Off | On + `error_log` | بی‌خبری کامل از حوادث |
| `expose_php` | On | Off | انگشت‌نگاری نسخه PHP |
| `allow_url_include` | Off | Off | RFI از راه دور |
| `session.cookie_httponly` | 0 | 1 | سرقت سشن با XSS |
| `server_tokens` (Nginx) | on | off | افشای نسخه وب‌سرور |

مقایسه با جایگزین: «وات‌کام دستی پس از هر انتشار» ارزان به‌نظر می‌رسد اما فراموش‌شدنی، غیرقابل‌ردیابی و وابسته به فرد است؛ چک‌اسکریپت تکرارپذیر با کد خروج صفر/غیرصفر، هم در CI و هم روی سرور قابل‌اجرا و قابل‌گزارش است.

## 5. طراحی (Design)
- `php-prod.ini`: قطعه ini نهایی که در `conf.d` کپی می‌شود (اولویت بالای ini پیش‌فرض).
- `nginx-headers.conf`: هدرهای امنیتی با `always` تا در پاسخ‌های خطا هم اعمال شوند.
- `scripts/post-deploy-check.php`: چک‌اسکریپت خالص PHP — فقط خواندنی، بدون فراخوانی فرایند خارجی؛ در شکست، کد خروج ۱.
- `tests/security-audit.php` (موجود در مخزن): اسکن متنی فراخوانی‌های ممنوع (`eval/exec/shell_exec/system/passthru/proc_open/popen`) در کل مخزن.

## 6. پیاده‌سازی (Implementation)
### 6.1 php-prod.ini
```ini
; کپی در /usr/local/etc/php/conf.d/zz-prod.ini (یا /etc/php/8.x/fpm/conf.d/)
display_errors = Off
display_startup_errors = Off
log_errors = On
error_log = /var/log/php/error.log
expose_php = Off
allow_url_include = Off
session.cookie_httponly = 1
session.cookie_secure = 1
session.use_strict_mode = 1
; توابع اجرای دستور ممنوع — eval ساخت زبانی است و با اسکن کد کنترل می‌شود
disable_functions = exec,shell_exec,system,passthru,proc_open,popen
```

### 6.2 nginx-headers.conf
```nginx
server_tokens off;
add_header X-Frame-Options        "DENY" always;
add_header X-Content-Type-Options "nosniff" always;
add_header Referrer-Policy        "strict-origin-when-cross-origin" always;
add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
add_header Content-Security-Policy "default-src 'self'" always;
```

### 6.3 scripts/post-deploy-check.php
```php
<?php
declare(strict_types=1);
/** چک Hardening پس از Deploy — فقط خواندنی، بدون فراخوانی فرایند خارجی */
$failures = [];
$expect = [
    'display_errors'         => '0',
    'display_startup_errors' => '0',
    'expose_php'             => '0',
    'log_errors'             => '1',
    'allow_url_include'      => '0',
    'session.cookie_httponly' => '1',
    'session.use_strict_mode' => '1',
];
foreach ($expect as $key => $want) {
    $got = (string) ini_get($key);
    $state = $got === $want ? 'OK' : 'FAIL';
    echo sprintf("[%s] %s = %s (انتظار: %s)\n", $state, $key, $got === '' ? '(unset)' : $got, $want);
    if ($got !== $want) { $failures[] = $key; }
}
$docRoot = rtrim((string) getenv('DOCUMENT_ROOT') ?: __DIR__ . '/../public', '/');
$suspicious = ['phpinfo', '.git', '.bak', '.sql', 'debug', '.env~'];
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($docRoot, FilesystemIterator::SKIP_DOTS)
);
foreach ($it as $f) {
    $name = strtolower($f->getFilename());
    foreach ($suspicious as $s) {
        if (str_contains($name, $s)) {
            $failures[] = $f->getPathname();
            echo "[FAIL] فایل مشکوک در ریشه عمومی: {$f->getPathname()}\n";
        }
    }
}
if ($failures !== []) {
    fwrite(STDERR, 'HARDENING FAILED: ' . count($failures) . " مورد\n");
    exit(1);
}
echo "HARDENING OK\n";
```

## 7. مثال استفاده (Usage)
```bash
bin/php scripts/verify-php-env.php        # سلامت محیط PHP
bin/php tests/security-audit.php          # اسکن فراخوانی‌های ممنوع
bin/php scripts/post-deploy-check.php     # چک ini + فایل‌های ریشه عمومی
curl -sI https://app.example.com | grep -Ei 'x-frame|x-content|strict-transport|content-security|x-powered'
```
خروجی انتظاری: چک‌اسکریپت با `HARDENING OK` و کد خروج ۰ تمام شود؛ `curl` هر پنج هدر را نشان دهد و هیچ `X-Powered-By` یا نشانی نسخه‌ای دیده نشود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `eval` ساخت زبانی است و با `disable_functions` غیرفعال نمی‌شود؛ کنترل آن فقط با `tests/security-audit.php` ممکن است.
- `add_header` در سطح `server` به بلوک‌های `location` که خودشان `add_header` دارند ارث نمی‌رسد — هدرها را در آن‌ها تکرار کنید.
- `add_header` بدون `always` فقط برای پاسخ‌های موفق اعمال می‌شود؛ در این سند همیشه `always` استفاده شده است.
- خاموش‌کردن `allow_url_fopen` ممکن است کلاینتمان داخلی HTTP را بشکند؛ فقط اگر مطمئنید لازم نیست.
- این اسکریپت جایگزین WAF یا پایش‌گر نیست؛ گیتِ پایهٔ پس از انتشار است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] `display_errors=Off` و `log_errors=On` اعمال و با اسکریپت تأیید شده
- [ ] پنج هدر امنیتی با `curl` تأیید شده و `X-Powered-By` حذف شده
- [ ] `tests/security-audit.php` بدون یافته اجرا شده است

## 10. منابع و ارجاعات (References)
- php.net — تنظیمات هسته ini: https://www.php.net/manual/en/ini.core.php
- php.net — `ini_get` و runtime configuration: https://www.php.net/manual/en/function.ini-get.php
- nginx.org — ngx_http_headers_module: https://nginx.org/en/docs/http/ngx_http_headers_module.html
- nginx.org — `server_tokens`: https://nginx.org/en/docs/http/ngx_http_core_module.html#server_tokens
