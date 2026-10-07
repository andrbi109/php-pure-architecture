# D-34 — Dockerfile سبک (هدف دیپلوی)

## 1. هدف (Purpose)
ساخت یک ایمیج PHP-FPM سبک و امن به‌عنوان «هدف دیپلوی»: پایه `php:8.4-fpm-alpine`، بدون Composer در build و در ایمیج نهایی، کپی مستقیم فایل‌های مخزن. تصویر نهایی فقط کد + PHP هسته است؛ پروژه ذاتاً وابستگی صفر دارد.

## 2. پیش‌نیازها (Prerequisites)
- مخزن با ساختار استاندارد: `bin src public scripts scaffolds config tests`.
- محیط ساخت با Docker Engine (فقط هدف دیپلوی — کد پروژه هیچ وابستگی به Docker ندارد).
- فایل `docker/php-prod.ini` از سند D-25 (تنظیمات Hardening).
- اجرای تست‌ها پیش از Build: `bin/php scripts/test-runner.php` و `bin/php tests/dependency-scan.php`.

## 3. مفهوم (Concept)
چون هیچ وابستگی خارجی وجود ندارد، Build یک Dockerfile فقط «کپی» است — نه نصب. نتیجه:
- لایه‌های کم، ایمیج کوچک، Build در چند ثانیه.
- عدم وجود Composer یعنی هیچ دانلود بسته، هیچ `vendor/` و هیچ سطح حمله از lockfile.
- اجرای PHP با کاربر غیر root (`app`) و ini سخت‌گیرانه از D-25.
- Nginx به‌صورت کانتینر جداگانه (تصویر رسمی) در سند D-35 متصل می‌شود؛ این سند فقط ایمیج PHP را می‌سازد.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه پایه | حجم تقریبی | پیچیدگی | مناسب |
|---|---|---|---|
| php:8.4-fpm-alpine (این سند) | ~۷۰–۹۰ MB | کم | پیش‌فرض سبک |
| php:8.4-fpm-bookworm | ~۱۵۰+ MB | کم | سازگاری glibc |
| Alpine + ساخت خودمان از PHP | کوچک‌تر | زیاد | نیاز خاص |
| ایمیج Composer | بزرگ + شبکه | زیاد | نامناسب اینجا |

مقایسه با جایگزین: قالب‌های رایج composer-install در هر Build وابستگی شبکه و کش می‌خواهند و سطح حمله Supply-Chain را بالا می‌برند؛ در معماری وابستگی‌صفر، `COPY` خالص ساده‌ترین، سریع‌ترین و امن‌ترین مسیر است.

## 5. طراحی (Design)
- ایمیج نهایی تک‌مرحله‌ای: هیچ ابزار build در تصویر نمی‌ماند.
- ترتیب لایه‌ها: کاربر/دایرکتوری‌ها → کد → ini؛ تغییر کد لایه‌ی کاربر را باطل نمی‌کند.
- `COPY` جدا برای هر پوشه → کش لایه بهتر؛ `.dockerignore` موارد غیرلازم را می‌بندد.
- کاربر `app` غیر root؛ `WORKDIR /var/www/app`؛ ریشه عمومی `public/`.

## 6. پیاده‌سازی (Implementation)
### 6.1 docker/Dockerfile
```dockerfile
# هدف دیپلوی: تصویر سبک PHP-FPM — بدون Composer، کپی مستقیم فایل‌ها
FROM php:8.4-fpm-alpine

RUN addgroup -S app && adduser -S -G app app \
 && mkdir -p /var/www/app /var/log/php \
 && chown -R app:app /var/www/app /var/log/php

COPY bin/       /var/www/app/bin/
COPY src/       /var/www/app/src/
COPY public/    /var/www/app/public/
COPY scripts/   /var/www/app/scripts/
COPY scaffolds/ /var/www/app/scaffolds/
COPY config/    /var/www/app/config/
COPY tests/     /var/www/app/tests/

# تنظیمات Production (سند D-25)
COPY docker/php-prod.ini /usr/local/etc/php/conf.d/zz-prod.ini

USER app
WORKDIR /var/www/app
```

### 6.2 docker/php-prod.ini (همان D-25)
```ini
display_errors = Off
display_startup_errors = Off
log_errors = On
error_log = /var/log/php/error.log
expose_php = Off
allow_url_include = Off
session.cookie_httponly = 1
session.cookie_secure = 1
session.use_strict_mode = 1
disable_functions = exec,shell_exec,system,passthru,proc_open,popen
```

### 6.3 .dockerignore
```
.git
dist
docs
examples
*.md
runtime/
```

### 6.4 سمت Nginx (فقط مرجع — اتصال در D-35)
```nginx
location ~ \.php$ {
    fastcgi_pass php:9000;                      # نام سرویس در Compose
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /var/www/app/public$fastcgi_script_name;
}
```

## 7. مثال استفاده (Usage)
```bash
docker build -f docker/Dockerfile -t app-php:dev .
docker run --rm -v /tmp/phplog:/var/log/php app-php:dev php scripts/verify-php-env.php
# خروجی انتظاری: پیام موفق بررسی محیط PHP، کد خروج ۰
docker run --rm app-php:dev php -v          # PHP 8.4.x (fpm-fcgi)
```
خروجی انتظاری: Build بدون هیچ step نصب/دانلود انجام شود؛ ایمیج نهایی زیر ~۱۰۰MB؛ `whoami` داخل کانتینر `app` باشد.

## 8. محدودیت‌ها و هشدارها (Limitations)
- توسعه ext ها: فقط اگر واقعاً لازم است (`docker-php-ext-install`)؛ هر افزونه لایه و حمله سطح می‌دهد.
- ini توسعه (`display_errors=On`) هرگز داخل ایمیج Production کپی نشود.
- ایمیج برای smoke-test شامل `tests` است؛ اگر می‌خواهید سبک‌تر شود، لایه tests را در نسخه Production حذف کنید.
- Docker فقط هدف دیپلوی است؛ همه اسکریپت‌ها بدون Docker با `bin/php` اجرا می‌شوند.
- نگهداشت نسخه ایمیج پایه را پین کنید (مثلاً `php:8.4-fpm-alpine3.20`) تا Build تکرارپذیر بماند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (کاربر غیر root، ini سخت‌گیرانه، بدون ابزار build)
- [ ] ایمیج نهایی هیچ Composer/vendor ندارد
- [ ] کد پروژه هیچ ارجاعی به Docker ندارد (فقط هدف دیپلوی)

## 10. منابع و ارجاعات (References)
- php.net — PHP 8.4 و پیکربندی ini: https://www.php.net/manual/en/ini.list.php
- php.net — Sodium در هسته PHP: https://www.php.net/manual/en/book.sodium.php
- nginx.org — ngx_http_fastcgi_module: https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html
