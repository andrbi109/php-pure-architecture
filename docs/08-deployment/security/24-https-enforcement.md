# D-24 — HTTPS Enforcement

## 1. هدف (Purpose)
اجبار HTTPS در کل سرویس: Redirect تمام درخواست‌های HTTP به HTTPS، تنظیم HSTS، مدیریت گواهی با certbot (مفهومی)، و پیکربندی کامل nginx با TLS امن و هدرهای امنیتی.

## 2. پیش‌نیازها (Prerequisites)
- nginx نصب و دامنه معتبر متصل به IP سرور
- فایروال باز روی 80 و 443
- دسترسی root برای bind پورت 443 و اجرای certbot (مفهومی)
- مطالعه سندهای 41-security-headers.md و 46-web-server-hardening.md

## 3. مفهوم (Concept)
سه لایه اجبار:
1. **Redirect سرور-محور**: nginx تمام درخواست‌های پورت 80 را با `301` به HTTPS می‌فرستد — به‌جز مسیر `/.well-known/acme-challenge` برای صدور/تمدید گواهی
2. **HSTS**: هدر `Strict-Transport-Security` مرورگر را وادار می‌کند درخواست‌های بعدی هم همیشه HTTPS باشند؛ فقط پس از اطمینان از پایداری HTTPS با `max-age` تدریجی فعال شود
3. **Certificate lifecycle**: صدور/تمدید با certbot (مفهومی)؛ گواهی Let's Encrypt 90 روزه است؛ تمدید خودکار با cron انجام می‌شود و پس از آن nginx reload می‌شود (الگوی سیگنال سند D-15)؛ تنظیمات کلیدی: `ssl_protocols TLSv1.2 TLSv1.3`، `ssl_session_tickets off` (PFS قوی‌تر)، `ssl_stapling on`، HSTS فازبندی‌شده با `max-age` تدریجی، و کد Redirect `301` برای cache شدن مسیر.

## 4. تحلیل گزینه‌ها (Trade-offs)

| لایه | مزیت | محدودیت |
|---|---|---|
| Redirect nginx (301) | همه کلاینت‌ها را پوشش می‌دهد | اولین Request هنوز روی HTTP است (MITM فعال) |
| HSTS | درخواست‌های بعدی مرورگر همیشه HTTPS | کلاینت‌های غیرمرورگر را نمی‌پوشاند؛ بازگشت دشوار |
| Redirect در PHP | در نبود nginx کار می‌کند | دیرتر (پس از اجرای PHP)؛ مسیر سرور-محور بهتر است |
| Preload HSTS | قوی‌ترین حالت | ورود به لیست عمومی تقریباً برگشت‌ناپذیر |

مقایسه با جایگزین: TLS termination در LB ابری ساده‌تر است ولی کنترل (cipherها، HSTS، لاگ) از سرور خارج می‌شود و Audit سخت‌تر می‌شود؛ termination روی nginx همه لایه‌ها را در یک فایل پیکربندی متمرکز می‌کند — انتخاب ما nginx با TLS 1.2/1.3 است.

## 5. طراحی (Design)
- دو server block: پورت 80 فقط redirect + ACME؛ پورت 443 با TLS، HSTS و هدرهای امن
- HSTS فازبندی‌شده: `max-age=300` در تست → `max-age=31536000; includeSubDomains` در تولید
- ریشه سرویس با symlink نسخه فعلی (سند D-13)؛ deny روی `storage/` (سند D-23)
- مسیر `/health.php` بدون access_log برای probeهای LB (سند D-18)

## 6. پیاده‌سازی (Implementation)
`/etc/nginx/sites-available/app.conf` — پیکربندی کامل:

```nginx
# HTTP → HTTPS Redirect + ACME challenge
server {
    listen 80;
    server_name app.example.com;
    location ^~ /.well-known/acme-challenge/ {
        root /var/www/letsencrypt;         # تمدید گواهی بدون قطع HTTPS
    }
    location / {
        return 301 https://$host$request_uri;
    }
}

# HTTPS اصلی
server {
    listen 443 ssl http2;
    server_name app.example.com;

    ssl_certificate     /etc/letsencrypt/live/app.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/app.example.com/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384;
    ssl_prefer_server_ciphers off;
    ssl_session_cache shared:SSL:10m;
    ssl_session_tickets off;
    ssl_stapling on;
    ssl_stapling_verify on;

    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    root /var/www/app/current/public;
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTPS on;
    }
    location ~* ^/storage/ { deny all; }   # سند D-23 — Runtime اجرا نشود
    location = /health.php {               # سند D-18 — probe بدون لاگ
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        access_log off;
    }
}
```

تمدید گواهی (مفهومی — certbot):

```bash
#!/usr/bin/env bash
set -euo pipefail
# scripts/cert-renew.sh — مفهومی؛ certbot تمدید و reload می‌کند
certbot renew --quiet --deploy-hook "nginx -s reload"
```

Redirect در PHP فقط به‌عنوان fallback (محیط بدون nginx):

```php
<?php
declare(strict_types=1);
// در Front Controller — وقتی TLS termination جای دیگری انجام نشده است
$scheme = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ($_SERVER['REQUEST_SCHEME'] ?? 'http');
if ($scheme !== 'https' && (getenv('APP_ENV') ?: 'production') !== 'development') {
    header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '')
        . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
    exit;
}
```

## 7. مثال استفاده (Usage)

```bash
nginx -t && nginx -s reload     # یا bash scripts/web-start.sh
curl -sI http://app.example.com/ | head -n2
# خروجی انتظاری:
# HTTP/1.1 301 Moved Permanently
# Location: https://app.example.com/

curl -sI https://app.example.com/ | grep -i strict
# خروجی انتظاری: Strict-Transport-Security: max-age=31536000; includeSubDomains
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- HSTS را در محیط تست با `max-age` کوتاه فعال کنید؛ `max-age` بلند اشتباه دامنه را قفل می‌کند
- پشت LB با TLS termination، nginx باید فقط از IP شناخته‌شده به `X-Forwarded-Proto` اعتماد کند
- روش http-01 تمدید گواهی، باز بودن پورت 80 را لازم دارد
- `includeSubDomains` روی همه زیردامنه‌ها اثر دارد؛ پیش از فعال‌سازی بررسی شود
- Redirect در PHP جایگزین nginx نیست؛ فقط آخرین سپر است

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (TLS 1.2+، HSTS، deny روی storage، بدون افشای جزئیات)
- [ ] Redirect و هدرها با تست curl تأیید می‌شوند

## 10. منابع و ارجاعات (References)
- nginx.org/en/docs/http/ngx_http_ssl_module.html
- php.net/manual/en/function.header.php
- مخزن: سندهای 41-security-headers.md و 46-web-server-hardening.md
