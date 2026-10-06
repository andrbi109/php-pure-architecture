# S-45 — PHP Configuration Hardening

## 1. هدف (Purpose)
تعیین یک php.ini سخت‌گیرانه و پیشنهادی برای Production اپ PHP خالص: بستن توابع اجرای فرآیند، محدودکردن مسیرهای فایل، خاموشی افشاگری، و تنظیم امن نشست و آپلود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x (FPM یا CLI).
- دسترسی به php.ini محیط مقصد و امکان restart سرویس.
- فهرست مسیرهای مجاز اپ برای open_basedir.
- امکان اجرای `bin/php -i` برای تأیید مقادیر فعال پس از اعمال.

## 3. مفهوم (Concept)
سه خانواده‌ی کنترل: (۱) **کاهش سطح حمله** — disable_functions و open_basedir مسیرهای سوءاستفاده پس از یک باگ جزئی را می‌بندند؛ (۲) **جلوگیری از افشا** — display_errors/expose_php/phpinfo؛ (۳) **پیش‌فرض‌های امن رفتاری** — نشست، آپلود، فایل‌های URL. این تنظیمات دفاع «در عمق» هستند و جای مرور کد را نمی‌گیرند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| ini سرور بدون تغییر | بدون کار | پیش‌فرض‌های ناامن احتمالی | ❌ |
| ini سخت‌گیرانه‌ی سراسری | امنیت یکنواخت | ممکن است اپ دیگری را بشکند | 🔶 در هاست اشتراکی مواظب |
| ini اختصاصی اپ (FPM pool) | دقت بالا، ایزوله | نگهداری یک فایل دیگر | ✅ انتخاب‌شده |

جایگزین: تنظیم ini در .user.ini یا ini_set در Boot — برای display_errors خوب است اما disable_functions/open_basedir فقط در php.ini/FPM قابل تنظیم‌اند؛ پس ini اختصاصی لازم است.

## 5. طراحی (Design)
- فایل ini اختصاصی اپ با بخش‌های: خطا، افشا، اجرا، مسیر، نشست، آپلود.
- `disable_functions` شامل فهرست کامل ممنوعه‌ی پروژه (به‌جز eval — نکته در بخش ۸).
- `open_basedir` فقط روی ریشه‌ی اپ + مسیر tmp.
- اعتبارسنجی پس از اعمال با `bin/php -i` و اجرای تست رگرسیون.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — ini پیش‌فرض توسعه در Production:**
```ini
display_errors = On
expose_php = On
; disable_functions خالی
; open_basedir خالی
```
دلیل ناامنی: استثناها و مسیرهای سرور به کاربر نمایش داده می‌شوند (S-47)، امضای PHP افشا می‌شود، و پس از یک باگ جزئی مهاجم به اجرای دستور سیستم دسترسی دارد.

✅ **امن — php.ini پیشنهادی کامل:**
```ini
; --- خطا ---
display_errors = Off
display_startup_errors = Off
log_errors = On
error_log = "/var/log/php/app-errors.log"
error_reporting = E_ALL

; --- افشا ---
expose_php = Off

; --- اجرای فرآیند (فهرست ممنوعه‌ی پروژه) ---
disable_functions = exec,shell_exec,system,passthru,proc_open,popen,pcntl_exec,phpinfo

; --- مسیرها ---
open_basedir = "/var/www/app:/var/www/app/storage:/tmp"
sys_temp_dir = "/tmp"
upload_tmp_dir = "/tmp"

; --- URL و فایل ---
allow_url_fopen = Off
; allow_url_include در PHP 8 حذف شده و همیشه خاموش است

; --- نشست (هماهنگ با S-39) ---
session.use_strict_mode = 1
session.use_only_cookies = 1
session.cookie_httponly = 1
session.cookie_secure = 1
session.cookie_samesite = Strict

; --- آپلود و منابع ---
file_uploads = On
upload_max_filesize = 2M
max_file_uploads = 5
post_max_size = 8M
memory_limit = 128M
max_input_vars = 1000
```
دلیل امنیت: حتی با یک باگ کوچک، اجرای دستور سیستم و خروج از sandbox اپ بسته است؛ افشای خطا/نسخه صفر می‌شود و نشست با سیاست S-39 قفل می‌شود.

### جدول تنظیمات کلیدی

| تنظیم | مقدار | دلیل |
|---|---|---|
| display_errors | Off | عدم افشای Stack/Path (S-47) |
| expose_php | Off | حذف امضای X-Powered-By |
| disable_functions | فهرست ممنوعه | بستن اجرای فرآیند |
| open_basedir | ریشه‌ی اپ + tmp | جلوگیری از خواندن فایل‌های سیستمی |
| allow_url_fopen | Off | بستن SSRF از طریق فایل‌خوانی |
| session.* | سیاست S-39 | قفل کوکی نشست |
| upload_max_filesize | 2M | کاهش سطح DoS آپلود |

## 7. مثال استفاده (Usage)
```bash
bin/php -d display_errors=0 -d disable_functions=exec,shell_exec,system,passthru,proc_open,popen \
  -r 'var_dump(ini_get("display_errors"), @exec("echo test"));'
```
خروجی انتظاری: `string(0) ""` برای display_errors (خاموش) و هشدار ممنوعیت برای فراخوانی exec — تابع بسته است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `eval` یک سازه‌ی زبان است و با disable_functions بسته نمی‌شود؛ ممنوعیت آن با Code Review و جست‌وجوی سورس اعمال می‌شود (S-50).
- open_basedir ممکن است کتابخانه‌ها یا مسیرهای سیستمی خاص را بشکند؛ فهرست را با تست کامل اعمال کنید.
- disable_functions به‌تنهایی لایه‌ی دفاع کامل نیست و در برخی پیکربندی‌ها قابل دورزدن است.
- تغییر ini نیازمند restart سرویس است؛ پنجره‌ی نگهداری برنامه‌ریزی کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (توابع ممنوعه بسته، افشا خاموش، open_basedir فعال)
- [ ] مقادیر فعال پس از deploy با bin/php -i تأیید شده‌اند

## 10. منابع و ارجاعات (References)
- php.net: `ini.core`، `ini.list`، `function_exists`
- OWASP: PHP Configuration Cheat Sheet (مرجع)
