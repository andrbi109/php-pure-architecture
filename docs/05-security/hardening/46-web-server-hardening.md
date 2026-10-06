# S-46 — Web Server Hardening

## 1. هدف (Purpose)
سخت‌سازی لایه‌ی وب‌سرور (Nginx/Apache): بستن فایل‌های حساس، جلوگیری از Directory Listing، محدودکردن اجرای PHP به ریشه‌ی public، و افزودن هدرهای امنیتی به‌عنوان لایه‌ی دوم S-41.

## 2. پیش‌نیازها (Prerequisites)
- Nginx ≥ 1.20 یا Apache ≥ 2.4 با mod_headers و mod_authz_core.
- ساختار پروژه: فقط `public/` به‌عنوان webroot؛ سورس/اسکفولد/دوکیومنت بیرون آن.
- دسترسی به پیکربندی سرور (نه فقط .htaccess).

## 3. مفهوم (Concept)
وب‌سرور آخرین سد قبل از اپ است. سه خطای کلاسیک که اینجا بسته می‌شوند:
1) دانلود فایل‌های حساس (.env، لاگ، سورس) به‌خاطر پیکربندی غلط؛
2) Directory Listing فهرست‌های بدون index؛
3) اجرای PHP در مسیرهایی که نباید اجرا شود (مثل آپلود کاربر).
اپ «فقط public را می‌شناسد» و وب‌سرور باید همین را تضمین کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | نتیجه |
|---|---|---|---|
| وب‌سرور پیش‌فرض | بدون کار | فایل‌ها و فهرست‌ها افشا می‌شوند | ❌ |
| قواعد سخت‌گیرانه در وب‌سرور | دفاع پیش از PHP، برای همه‌ی مسیرها | نگهداری config جداگانه | ✅ انتخاب‌شده |
| اتکای کامل به اپ | منطق یک‌جا | درخواست‌های مهاجم به PHP می‌رسند | ❌ |

جایگزین: مدیریت تنها با .htaccess — قابل قبول فقط در هاست اشتراکی؛ رد شد چون Nginx اصلاً .htaccess ندارد و قواعد نیمه‌کاره قابل دورزدن‌اند.

## 5. طراحی (Design)
- webroot = فقط `public/`؛ deny سراسری برای dotfiles، پسوند‌های حساس و پوشه‌های scaffolds/docs/storage.
- `autoindex off` / `Options -Indexes`.
- هدرهای S-41 با فلگ `always` تا پاسخ‌های خطا هم پوشش شوند.
- `try_files` بدون پذیرش مسیر ناشناخته؛ اجرای PHP فقط در public.

## 6. پیاده‌سازی (Implementation)

❌ **ناامن — ریشه به کل پروژه و بدون deny:**
```nginx
root /var/www/app;   # webroot = کل پروژه
autoindex on;        # فهرست‌سازی روشن
```
دلیل ناامنی: با `/scaffolds/config.php` سورس (و با یک پیکربندی غلط، `.env`) در دسترس است؛ فهرست‌ها قابل مرورند.

✅ **امن — Nginx کامل:**
```nginx
server {
    listen 443 ssl http2;
    server_name app.example.com;
    root /var/www/app/public;
    index index.php;
    autoindex off;

    # فایل‌های حساس و dotfiles
    location ~ /\.(?!well-known) { deny all; }
    location ~* \.(env|ini|log|md|lock|bak)$ { deny all; }
    location ^~ /scaffolds/ { deny all; }
    location ^~ /docs/      { deny all; }
    location ^~ /storage/   { internal; }

    location / { try_files $uri $uri/ /index.php?$query_string; }

    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    # لایه‌ی دوم S-41 — با always برای پاسخ‌های خطا
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;
}
```
دلیل امنیت: فقط public سرو می‌شود؛ پسوند‌ها و مسیرهای حساس 403 می‌گیرند؛ آپلودها اجرا نمی‌شوند.

✅ **امن — Apache کامل:**
```apache
# vhost اصلی
<VirtualHost *:443>
    ServerName app.example.com
    DocumentRoot /var/www/app/public
    <Directory /var/www/app/public>
        Options -Indexes
        AllowOverride None
        Require all granted
    </Directory>
    # بستن کل پروژه به‌جز public
    <Directory /var/www/app>
        Require all denied
    </Directory>
    Header always set X-Content-Type-Options "nosniff"
    Header always set X-Frame-Options "DENY"
</VirtualHost>

# ریشه‌ی پروژه/.htaccess (دفاع دوم در هاست اشتراکی)
Options -Indexes
<FilesMatch "\.(env|ini|log|md|lock|bak)$">
    Require all denied
</FilesMatch>
```
دلیل امنیت: DirectoryIndex تنها مسیر ورود است و کل پروژه خارج از public بسته است.

### جدول کنترل‌ها

| کنترل | Nginx | Apache | هدف |
|---|---|---|---|
| بستن فایل حساس | location deny | FilesMatch | ضد نشت راز/سورس |
| بستن Listing | autoindex off | Options -Indexes | ضد مرور دایرکتوری |
| webroot محدود | root = public | DocumentRoot = public | سورس خارج از دسترس |
| هدرهای امنیتی | add_header always | Header always set | لایه‌ی دوم S-41 |

## 7. مثال استفاده (Usage)
```bash
curl -I https://app.example.com/.env        # انتظاری: 403 یا 404
curl -I https://app.example.com/scaffolds/  # انتظاری: 403 (نه فهرست)
curl -I https://app.example.com/docs/       # انتظاری: 403
curl -I https://app.example.com/ | rg -i 'x-frame|x-content'  # هدرها موجود
```
خروجی انتظاری: همه‌ی مسیرهای حساس 403/404 و هدرهای امنیتی در پاسخ ریشه.

## 8. محدودیت‌ها و هشدارها (Limitations)
- در Nginx، add_header سطح server هدرهای location را بازنویسی می‌کند؛ هدرها را در همه‌ی سطوح تکرار کنید.
- .htaccess فقط اگر AllowOverride فعال باشد اثر دارد؛ در تولیدِ سرعت‌محور خاموشش بهتر است.
- این تنظیمات جای سخت‌سازی PHP (S-45) و مدیریت راز (S-43) را نمی‌گیرد؛ دفاع در عمق.
- تغییرات وب‌سرور باید در Git یا Infrastructure-as-Code مستند شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x (FPM 8.x)
- [ ] اجراشدنی با bin/php (اپ مستقل از وب‌سرور هم کار می‌کند)
- [ ] امن (deny فایل‌های حساس، بدون Listing، webroot محدود)
- [ ] تست curl برای مسیرهای حساس در CI ثبت شده است

## 10. منابع و ارجاعات (References)
- php.net: `ini.fpm` (تنظیم FPM)
- OWASP: Nginx / Apache Hardening Cheat Sheets (مرجع)
