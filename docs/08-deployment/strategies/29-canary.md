# D-29 — Canary Release

## 1. هدف (Purpose)
ارسال درصدیِ کنترل‌شده از ترافیک به نسخه جدید (Canary) و ارتقای تدریجی آن تنها در صورتی که متریک‌ها سالم بمانند؛ خطای نسخه جدید حداکثر به همان درصد محدود می‌شود و بازگشت با یک reload انجام می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- دو pool PHP-FPM: Stable روی `127.0.0.1:9001` و Canary روی `127.0.0.1:9002` (دو release مستقل).
- Nginx با ماژول `ngx_http_split_clients_module` یا upstream وزن‌دار.
- دسترسی به لاگ Nginx برای محاسبه نرخ خطا؛ `tests/smoke-test.php` برای تست مستقیم Canary.
- نسخه Canary باید Smoke کامل را روی پورت پیش‌نمایش `8082` PASS کرده باشد.

## 3. مفهوم (Concept)
دو مکانیزم تقسیم ترافیک:
1. **split_clients**: بر اساس کلیدی مانند `remote_addr + user agent`، درصد مشخصی به pool Canary می‌رود؛ تخصیص برای هر کلید پایدار است (کاربرِ یکسان، مقصدِ یکسان).
2. **weighted upstream**: دو server با `weight` — توزیع نسبت وزن‌ها روی همه درخواست‌ها (تخصیص per-request و کمتر پایدار).

ارتقا پله‌ای است: ۵٪ → ۲۵٪ → ۵۰٪ → ۱۰۰٪؛ هر پله با گیت متریک (نرخ 5xx، تأخیر p95، Smoke Canary) حفظ می‌شود و در شکست، درصد صفر و نسخه قبلی می‌ماند.

## 4. تحلیل گزینه‌ها (Trade-offs)
| روش | پایداری تخصیص | دقت درصد | پیچیدگی | مناسب |
|---|---|---|---|---|
| split_clients (این سند) | بالا (کلید پایدار) | دقیق | کم | پیش‌فرض |
| weighted upstream | پایین (per-request) | تقریبی | کم | تست سریع |
| مبتنی بر کوکی/هدر | خیلی بالا | دقیق | بیشتر | تست A/B محصولی |

مقایسه با جایگزین: weighted upstream پیاده‌سازی ساده‌تری دارد اما تخصیص per-request است و جلسه‌ی یک کاربر بین دو نسخه می‌پرد؛ split_clients با کلید پایدار این مشکل را حذف می‌کند و انتخاب پیش‌فرض است.

## 5. طراحی (Design)
- قالب `canary-split.conf.tpl` با جایگاه `__PCT__`؛ اسکریپت `canary-set.sh` درصد را جایگزین، `nginx -t` و reload می‌کند.
- سرور پیش‌نمایش روی پورت `8082` فقط Canary را می‌بیند تا تست مستقیم بدون تصادف ممکن باشد.
- `promotion-check.sh` نرخ 5xx از لاگ را می‌سنجد؛ آستانه پیش‌فرض: کمتر از ۱٪ در پنجره اخیر.
- پله‌ها با گیت: Smoke Canary PASS + نرخ خطا زیر آستانه + سلامت `healthz`.

## 6. پیاده‌سازی (Implementation)
### 6.1 قالب و پیکربندی
```nginx
# /etc/nginx/snippets/canary-split.conf.tpl — قالب با __PCT__
split_clients "${remote_addr}${http_user_agent}" $canary_upstream {
    __PCT__%  canary_pool;
    *         stable_pool;
}
upstream stable_pool { server 127.0.0.1:9001; }
upstream canary_pool { server 127.0.0.1:9002; }
```
```nginx
# داخل بلوک server اصلی
include /etc/nginx/snippets/canary-split.conf;
location ~ \.php$ {
    fastcgi_pass $canary_upstream;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
}
```
```nginx
# سرور پیش‌نمایش Canary — فقط داخلی
server {
    listen 8082;
    root /var/www/app-canary/current/public;
    index index.php;
    location ~ \.php$ {
        fastcgi_pass canary_pool;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
}
```

### 6.2 canary-set.sh
```bash
#!/usr/bin/env bash
set -euo pipefail
PCT="${1:?0..100}"
(( PCT >= 0 && PCT <= 100 )) || { echo "درصد نامعتبر" >&2; exit 2; }
TPL=/etc/nginx/snippets/canary-split.conf.tpl
OUT=/etc/nginx/snippets/canary-split.conf
if [ "$PCT" -eq 0 ]; then
  printf 'split_clients "%s" $canary_upstream {\n    * stable_pool;\n}\n' \
    '${remote_addr}${http_user_agent}' > "$OUT"
else
  sed "s/__PCT__/${PCT}/" "$TPL" > "$OUT"
fi
nginx -t && nginx -s reload
echo "CANARY=${PCT}%"
```

### 6.3 promotion-check.sh — گیت ارتقا
```bash
#!/usr/bin/env bash
set -euo pipefail
LOG="${1:-/var/log/nginx/access.log}"
tail -n 2000 "$LOG" | awk '{total++; if ($9 >= 500) err++} END {
  if (total == 0) { print "error_rate=n/a"; exit 1 }
  r = (err / total) * 100; printf "error_rate=%.2f%%\n", r; exit (r < 1.0 ? 0 : 1)
}'
```

## 7. مثال استفاده (Usage)
```bash
bash canary/canary-set.sh 5
curl -fsS http://127.0.0.1:8082/healthz                # تست مستقیم Canary
APP_URL=http://127.0.0.1:8082 bin/php tests/smoke-test.php   # PASS=n FAIL=0
bash canary/promotion-check.sh                          # error_rate=0.40% ، کد خروج ۰
bash canary/canary-set.sh 25 && bash canary/canary-set.sh 50 && bash canary/canary-set.sh 100
```
خروجی انتظاری: هر پله با `CANARY=<p>%` تأیید شود؛ `promotion-check.sh` کد خروج ۰ بدهد؛ در شکست `canary-set.sh 0` و بازگشت به Stable.

## 8. محدودیت‌ها و هشدارها (Limitations)
- درصد ۱۰۰ به‌معنای حذف کامل Stable نیست؛ فایل نهایی را بعداً به تک-upstream ساده بازنویسی کنید.
- کلید `remote_addr+UA` با NAT شرکت‌ها می‌تواند تخصیص را جابه‌جا کند؛ برای پایداری مطلق از کوکی پایدار استفاده کنید.
- متریک تأخیر p95 را از لاگ یا APM بیرون بکشید؛ این اسکریپت فقط نرخ 5xx را می‌سنجد.
- Canary همان دیتابیس را مصرف می‌کند؛ مهاجرت‌ها باید سازگار رو به عقب باشند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (پورت پیش‌نمایش 8082 فقط داخلی باز است)
- [ ] Smoke روی Canary پیش از هر پله PASS شده
- [ ] آستانه ارتقا و مسیر بازگشت (set 0) مستند و آزموده است

## 10. منابع و ارجاعات (References)
- php.net — CLI و متغیرهای محیطی: https://www.php.net/manual/en/features.commandline.php
- nginx.org — ngx_http_split_clients_module: https://nginx.org/en/docs/http/ngx_http_split_clients_module.html
- nginx.org — وزن‌دهی upstream: https://nginx.org/en/docs/http/ngx_http_upstream_module.html#server
