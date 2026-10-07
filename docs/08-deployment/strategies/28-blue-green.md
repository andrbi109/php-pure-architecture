# D-28 — Blue-Green Deployment

## 1. هدف (Purpose)
اجرای دو محیط موازی و کامل (Blue و Green) روی یک سرور یا دو نود، به‌گونه‌ای که انتشار نسخه جدید و بازگشت فوری فقط با یک سوییچ ترافیک انجام شود؛ کاربر هیچ لحظه‌ای نسخه ناسازگار یا downtime نبیند.

## 2. پیش‌نیازها (Prerequisites)
- Nginx با پشتیبانی upstream و امکان reload بدون قطع سرویس.
- دو pool جدا از PHP-FPM: Blue روی `127.0.0.1:9001` و Green روی `127.0.0.1:9002`.
- دو ساختار نسخه مستقل: `/var/www/app-blue/current` و `/var/www/app-green/current`.
- مهاجرت‌های دیتابیس سازگار رو به عقب (هر دو رنگ با یک دیتابیس کار می‌کنند).
- اسکریپت‌های مخزن: `tests/smoke-test.php`، `scaffolds/health-check.php`.

## 3. مفهوم (Concept)
در هر لحظه یک رنگ «فعال» است و ترافیک واقعی را می‌گیرد؛ رنگ دیگر «آماده». جریان انتشار:
1. نسخه جدید در رنگ غیرفعال باز و Smoke می‌شود.
2. با بازنویسی یک فایل include و `nginx -s reload`، ترافیک به رنگ جدید سوییچ می‌شود.
3. رنگ قبلی به‌عنوان نسخه بازگشتی حفظ می‌شود؛ Rollback یعنی اجرای دوباره سوییچ به رنگ قبلی — در حد یک ثانیه.

## 4. تحلیل گزینه‌ها (Trade-offs)
| روش | زمان سوییچ | بازگشت | منابع | ریسک اصلی |
|---|---|---|---|---|
| Blue-Green (این سند) | < ۱ ثانیه | فوری | ۲ برابر pool PHP | نشست‌های فعال حین سوییچ |
| Rolling (نوبتی) | دقیقه‌ها | دشوارتر | کم | اختلاط نسخه‌ها |
| Re-create (توقف/راه‌اندازی) | دقیقه‌ها | ندارد | کم | downtime کامل |
| Canary (سند D-29) | تدریجی | فوری | ۲ برابر | رصد متریک لازم |

مقایسه با جایگزین: درجا-rsync ارزان‌تر است اما نه نسخه قبلی را نگه می‌دارد و نه لحظه سوییچ اتمی است؛ Blue-Green با هزینه‌ی حافظه‌ی دو pool، ساده‌ترین بازگشت ممکن را می‌دهد.

## 5. طراحی (Design)
- فایل سوئیچ‌شدنی `/etc/nginx/conf.d/app-active.conf` تنها نقطه حقیقت است: یک `set $app_root` + یک upstream با یک server.
- سایت عمومی این فایل را include می‌کند و از `$app_root` هم به‌عنوان root و هم در `SCRIPT_FILENAME` استفاده می‌کند.
- اسکریپت `switch.sh` فایل را بازنویسی، `nginx -t` می‌گیرد و reload می‌کند؛ خطای پیکربندی = سوییچ نمی‌شود.

## 6. پیاده‌سازی (Implementation)
### 6.1 پیکربندی سایت عمومی
```nginx
server {
    listen 80;
    server_name app.example.com;
    include /etc/nginx/conf.d/app-active.conf;     # set $app_root + upstream app_pool
    root $app_root;
    index index.php;
    include /etc/nginx/snippets/app-headers.conf;  # هدرهای D-25
    location / { try_files $uri /index.php?$query_string; }
    location ~ \.php$ {
        fastcgi_pass app_pool;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $app_root$fastcgi_script_name;
        fastcgi_read_timeout 30s;
    }
    location = /healthz {
        fastcgi_pass app_pool;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $app_root/healthz.php;
    }
}
```

### 6.2 switch.sh — سوییچ و بازگشت
```bash
#!/usr/bin/env bash
set -euo pipefail
# استفاده: switch.sh blue|green
COLOR="${1:?blue|green}"
CONF=/etc/nginx/conf.d/app-active.conf
case "$COLOR" in
  blue)  PORT=9001; ROOT=/var/www/app-blue/current/public ;;
  green) PORT=9002; ROOT=/var/www/app-green/current/public ;;
  *) echo "رنگ نامعتبر (blue|green)" >&2; exit 2 ;;
esac
cat > "$CONF" <<EOF
set \$app_root ${ROOT};
upstream app_pool { server 127.0.0.1:${PORT}; }
EOF
nginx -t && nginx -s reload
echo "ACTIVE=${COLOR}"
```

### 6.3 انتشار به رنگ غیرفعال
```bash
bash ci/deploy.sh green dist/app-abc123.tar.gz    # سند D-27 (BASE=/var/www/app-green)
APP_URL=http://127.0.0.1/healthz curl -fsS http://127.0.0.1:8082/healthz
bash blue-green/switch.sh green                   # سوییچ ترافیک
```

## 7. مثال استفاده (Usage)
```bash
bash blue-green/switch.sh green
curl -fsS https://app.example.com/healthz
# خروجی انتظاری:
#   ACTIVE=green
#   {"status":"ok"}  (پاسخ 200)
bash blue-green/switch.sh blue     # Rollback فوری در حادثه
```
خروجی انتظاری: پس از هر سوییچ، `nginx -t` با `syntax is ok` و `test is successful` و سپس پیام `ACTIVE=<رنگ>`؛ `healthz` بلافاصله ۲۰۰ برگرداند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- سوییچ حین درخواست‌های طولانی می‌تواند آن‌ها را قطع کند؛ عملیات سنگین را خارج از لحظه سوییچ زمان‌بندی کنید.
- هر دو رنگ یک دیتابیس دارند؛ هیچ مهاجرتی نباید کد نسخه N-1 را بشکند.
- opcache دو pool جدا دارد؛ پس از سوییچ در صورت نیاز `kill -USR2` به Master مربوطه.
- اگر Blue و Green روی دو نود جدا هستند، به‌جای `127.0.0.1` نشانی نود را در upstream بگذارید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (سوییچ فقط با nginx -t موفق انجام می‌شود)
- [ ] Smoke روی رنگ غیرفعال پیش از سوییچ PASS شده است
- [ ] Rollback یک‌فرمانی و زیر ۱۰ ثانیه آزموده شده

## 10. منابع و ارجاعات (References)
- php.net — opcache و پاک‌سازی: https://www.php.net/manual/en/book.opcache.php
- nginx.org — ngx_http_upstream_module: https://nginx.org/en/docs/http/ngx_http_upstream_module.html
- nginx.org — کنترل فرایند و reload: https://nginx.org/en/docs/control.html
