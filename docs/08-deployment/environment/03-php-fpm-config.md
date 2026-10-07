# D-03 — PHP-FPM Configuration

## 1. هدف (Purpose)
ارائه‌ی یک Pool کامل PHP-FPM با تعداد Worker محاسبه‌شده، timeoutهای منطقی، `pm.max_requests` برای کنترل نشتی حافظه، لاگ و slowlog؛ تا اپلیکیشن خالص PHP تحت بار پایدار و قابل‌عیب‌یابی باشد.

## 2. پیش‌نیازها (Prerequisites)
- php-fpm نصب روی سرور (فایل pool در `/etc/php/8.x/fpm/pool.d/`).
- Nginx پیکربندی‌شده طبق سند D-02 با سوکت unix هم‌نام.
- شناخت حداقل حافظه‌ی هر request اپ (اندازه‌گیری با سند P-30).

## 3. مفهوم (Concept)
FPM به‌جای هر request یک process تازه، مجموعه‌ای از Workerهای آماده نگه می‌دارد. سه حالت pm داریم: `static`، `dynamic`، `ondemand`. در سرور اختصاصی با RAM مشخص، `static` پیش‌بینی‌پذیرترین رفتار را دارد (بدون سورپرایز spike زمان‌بندی). تعداد Worker از فرمول کلاسیک می‌آید:

```
pm.max_children = (RAM سرور - سهم MySQL/Nginx/OS) ÷ حافظه‌ی متوسط هر PHP worker
```

مثال: سرور 2GB با سهم غیرPHP حدود 600MB → ~1400MB ÷ 45MB ≈ 30 worker. `pm.max_requests` (مثلاً 500) باعث بازیافت process می‌شود تا نشتی‌های جزئی حافظه تجمع نیابند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| pm = static | پایداری حافظه، latency یکنواخت | هدر RAM وقتی ترافیک کم است | ✅ prod |
| pm = dynamic | انعطاف بار متغیر | jitter در spawn، tuning دو متغیره | dev/staging |
| pm = ondemand | صفر مصرف در سکون | cold-start روی burst | cron-worker فقط |
| mod_php | بدون FPM | حافظه per-request کامل، restart سخت | رد |

مقایسه با جایگزین: `dynamic` برای VPS کوچک با ترافیک نوسانی بهتر است اما در load test ما، static روی p99 بهتر بود؛ چون PHP خالص و سبک است حافظه‌ی هر worker کم و static مقرون‌به‌صرفه درمی‌آید.

## 5. طراحی (Design)
- سوکت unix به‌جای TCP (پهنای‌باند صفر، بدون namespace شبکه).
- `request_terminate_timeout = 60s` و `fastcgi_read_timeout 60s` در Nginx هم‌تراز.
- Slowlog با آستانه 3s برای کشف requestهای کند قبل از شکایت کاربر.
- لاگ‌های error و access فایل‌محور؛ rotation با logrotate خارج از scope این سند.
- برای deploy با symlink (D-09): opcache باید بعد از هر release با `systemctl reload php-fpm` ری‌ست شود (گام D-11).

## 6. پیاده‌سازی (Implementation)

```ini
; /etc/php/8.3/fpm/pool.d/pure.conf — پیکربندی کامل Pool
[pure]
user = www-data
group = www-data
listen = /run/php/php-fpm.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

; --- مدیریت Worker (فرمول: (RAM - سهم سایر سرویس‌ها) ÷ mem_per_worker) ---
pm = static
pm.max_children = 30            ; 1400MB ÷ 45MB ≈ 30
pm.start_servers = 10           ; برای dynamic
pm.min_spare_servers = 4
pm.max_spare_servers = 12
pm.max_requests = 500           ; بازیافت worker ضد نشتی حافظه

; --- Timeout ---
request_terminate_timeout = 60s
request_slowlog_timeout = 3s
slowlog = /var/log/php-fpm/pure-slow.log

; --- Log ---
php_admin_value[error_log] = /var/log/php-fpm/pure-error.log
php_admin_flag[log_errors] = on
php_admin_value[display_errors] = off     ; هرگز خطا به کلاینت (P-47)
catch_workers_output = yes
decorate_workers_output = no

; --- امنیت ---
php_admin_value[open_basedir] = /var/www/app/current/public:/var/www/app/current/src:/var/www/app/current/config:/var/www/app/current/storage:/var/www/app/current/var:/tmp
php_admin_value[session.save_path] = /var/www/app/current/var/sessions
php_admin_value[memory_limit] = 128M
php_admin_value[upload_max_filesize] = 10M
php_admin_value[post_max_size] = 12M
php_admin_flag[expose_php] = off

; --- opcache (سند P-01) ---
php_admin_value[opcache.enable] = 1
php_admin_value[opcache.max_accelerated_files] = 20000
php_admin_value[opcache.validate_timestamps] = 0   ; فقط deploy در ری‌ست مسئول است
php_admin_value[opcache.jit] = tracing
php_admin_value[opcache.jit_buffer_size] = 64M
```

Reload استاندارد بعد از هر deploy (بدون قطع connection):
```bash
sudo systemctl reload php-fpm  # خروجی: بدون پیام، exit 0
```

## 7. مثال استفاده (Usage)
```bash
sudo php-fpm8.3 -t            # انتظاری: [NOTICE] configuration is ok — test is successful
sudo systemctl restart php-fpm
echo 'status' | sudo socat - UNIX-CONNECT:/run/php/php-fpm.sock 2>/dev/null || \
  curl -s localhost/status    # با location /status فعال در D-02
```
خروجی انتظاری status: `pool: pure`, `process manager: static`, `active processes: 3`, `slow requests: 0`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `open_basedir` باید با ساختار release واقعی هم‌مسیر باشد؛ در symlink-switch مسیر `current` ثابت است پس امن است.
- `validate_timestamps=0` یعنی تغییر فایل بدون reload اعمال نمی‌شود — deploy حتماً reload کند (D-11).
- مقادیر `pm.max_children` باید بعد از اندازه‌گیری واقعی حافظه تنظیم شوند، نه کپی کورکورانه.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط php-fpm رسمی)
- [ ] سازگار با PHP 8.x (سینتکس pool دایرکتیوهای 8.x)
- [ ] اجراشدنی با bin/php (dev معادل: `php -S` با همان timeoutها در serve.sh)
- [ ] امن (display_errors off، open_basedir، expose_php off، سوکت 0660)
- [ ] فرمول تعداد worker مستند و مثال‌دار
- [ ] slowlog + max_requests برای عیب‌یابی و ضد نشتی

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/install.fpm.configuration.php
- php.net: https://www.php.net/manual/en/opcache.configuration.php
- nginx.org: https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html#fastcgi_read_timeout
