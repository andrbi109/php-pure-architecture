# D-02 — Web Server Configuration

## 1. هدف (Purpose)
پیکربندی کامل و امن Nginx و Apache برای سروکردن اپلیکیشن با Front Controller واحد (`public/index.php`)، هدایت همه‌ی درخواست‌ها به آن، سرو فایل‌های استاتیک مستقیم، و مسدودسازی کامل فایل‌های حساس (`config/`، `src/`، `.env`، `storage/`).

## 2. پیش‌نیازها (Prerequisites)
- Nginx ≥ 1.22 یا Apache 2.4 با mod_rewrite فعال.
- PHP-FPM نصب و سوکت unix معتبر (`/run/php/php-fpm.sock`).
- ساختار دایرکتوری سند D-04 (webroot = `public/`).

## 3. مفهوم (Concept)
در معماری Front Controller همه‌ی مسیرهای غیر استاتیک باید به یک نقطه برسند تا Router (سند C-04) کنترل کامل داشته باشد. Nginx این را با `try_files $uri /index.php$is_args$args` انجام می‌دهد؛ Apache با `RewriteRule . index.php [L]`. نکته‌ی امنیتی حیاتی: **هرگز webroot را روی ریشه‌ی پروژه نگذارید**؛ `src/` و `config/` و `.env` باید از نظر فیزیکی بیرون از webroot باشند و با الگوهای deny هم دفاع دوم داشته باشیم (دفاع در عمق — سند P-52).

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| Nginx + FPM (unix socket) | کارایی بالا، پیکربندی شفاف، epoll | بازنویسی ساده‌تر در Apache | ✅ انتخاب prod |
| Apache + mod_php | راه‌اندازی سریع | هر request حافظه‌ی کامل PHP، lockstep نسخه | رد در prod |
| Apache + FPM (proxy_fcgi) | .htaccess توزیع‌پذیر | لایه اضافه‌تر از Nginx | ✅ انتخاب جایگزین |
| PHP built-in server (`php -S`) | صفر پیکربندی برای dev | تک‌نخی، امن نیست | فقط dev (scripts/serve.sh) |

مقایسه با جایگزین: Apache به‌دلیل `.htaccess` در هاست اشتراکی برتری دارد؛ Nginx در سرور اختصاصی با workerman-ish throughput بالاتر و پیکربندی صریح‌تر برنده است. هر دو اینجا کامل ارائه می‌شوند.

## 5. طراحی (Design)
اصول مشترک دو وب‌سرور:
1. document root فقط `public/`.
2. try_files/RewriteRule به Front Controller.
3. deny برای `\.(env|ini|log|sh|php~)$` و دایرکتوری‌های مخفی.
4. هدرهای امنیتی: HSTS، X-Content-Type-Options، X-Frame-Options، Referrer-Policy (سند H-41).
5. static: کش بلندمدت برای assets، کشِ خیر برای index.php.

## 6. پیاده‌سازی (Implementation)

```nginx
# /etc/nginx/sites-available/pure-app — پیکربندی کامل Nginx
server {
    listen 80; server_name example.com;
    return 301 https://$host$request_uri;
}
server {
    listen 443 ssl http2; server_name example.com;
    root /var/www/app/current/public;         # فقط public! (D-04)
    index index.php;
    charset utf-8;

    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    location ~ /\.(?!well-known) { deny all; }
    location ~* \.(env|ini|log|bak|sh|phar|zip)$ { deny all; }
    location ~* ^/(storage|config|src|var)/ { deny all; }

    location /assets/ {
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files $uri =404;
    }
    location / {
        try_files $uri /index.php$is_args$args;   # Front Controller
    }
    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;  # unix socket (D-03)
        fastcgi_read_timeout 60s;
    }
    location = /healthz { include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php; fastcgi_pass unix:/run/php/php-fpm.sock; }
}
```

```apache
# public/.htaccess — پیکربندی کامل Apache 2.4 (mod_rewrite)
Options -Indexes -FollowSymLinks
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . index.php [L]
<FilesMatch "\.(env|ini|log|bak|sh|phar)$">
    Require all denied
</FilesMatch>
Header always set X-Content-Type-Options "nosniff"
Header always set X-Frame-Options "DENY"
php_flag display_errors off
```

## 7. مثال استفاده (Usage)
```bash
sudo nginx -t && sudo systemctl reload nginx      # خروجی انتظاری: syntax is ok / test is successful
curl -I https://example.com/config/prod.php       # انتظاری: HTTP/2 403
curl -I https://example.com/.env                  # انتظاری: HTTP/2 403
curl -s https://example.com/ | head -c 80         # انتظاری: خروجی صفحه خانه از Front Controller
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `$realpath_root` + symlink (D-09) یعنی opcache قدیمی تا reload؛ راه‌حل D-03/D-11.
- `.htaccess` فقط با `AllowOverride All` فعال می‌شود؛ در prod برای کارایی `AllowOverride None` + قواعد داخل vhost.
- هدرهای `add_header` در بلاک location مادر را override می‌کنند؛ در هر location باید تکرار شوند اگر لازم است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (بدون CDN/پکیج؛ nginx.org/php.net فقط مرجع)
- [ ] سازگار با PHP 8.x (FPM سوکت unix، fastcgi_params استاندارد)
- [ ] اجراشدنی با bin/php (تست مهاجرت با `php -S` در dev معادل است)
- [ ] امن (deny .env، src/، config/، storage/؛ هدرهای امنیتی)
- [ ] document root فقط public/
- [ ] هر دو پیکربندی کامل و قابل‌کپی ارائه شد

## 10. منابع و ارجاعات (References)
- nginx.org: https://nginx.org/en/docs/http/ngx_http_core_module.html#try_files
- nginx.org: https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html
- php.net: https://www.php.net/manual/en/install.unix.nginx.php
- Apache httpd (مرجع): https://httpd.apache.org/docs/2.4/rewrite/
