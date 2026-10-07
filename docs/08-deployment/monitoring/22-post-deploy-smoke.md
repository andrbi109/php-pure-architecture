# D-22 — Smoke Test پس از Deploy

## 1. هدف (Purpose)
اجرای خودکار بررسی روی Endpointهای حیاتی بلافاصله پس از Switch نسخه، و Rollback خودکار در صورت شکست، تا خرابی نسخه جدید هرگز بیش از چند ثانیه برای کاربر قابل‌مشاهده نباشد.

## 2. پیش‌نیازها (Prerequisites)
- `tests/smoke-test.php` موجود در مخزن (اجرا با `bin/php`)
- Switch با symlink به `releases/` (سند D-13) و `scripts/web-start.sh` / `scripts/web-stop.sh`
- curl در سیستم (ابزار استاندارد OS — در PHP از HTTP Client خالص استفاده می‌کنیم)
- Health Endpoint سند D-18

## 3. مفهوم (Concept)
Smoke Test مجموعه‌ای کوچک و سریع (زیر 30 ثانیه) از بررسی‌های «حیاتی‌بودن» است، نه تست جامع رگرسیون:
1. `/health.php` → 200 و status=ok
2. صفحه اصلی `/` → 200
3. یک API GET کلیدی → 200
سیاست Rollback: شکست هر بررسی حیاتی یا Timeout → symlink به نسخه قبلی برمی‌گردد، Reload اجرا می‌شود و رویداد با کد خروج غیرصفر ثبت می‌گردد. نسخه قبلی حداقل تا یک چرخه Deploy بعدی نگه داشته می‌شود.

جدول سیاست شکست:

| بررسی | حیاتی | Retry | اقدام در شکست |
|---|---|---|---|
| /health.php | بله | 3 | خروج با کد 10 |
| GET / | بله | 2 | Rollback + Reload + کد 11 |
| GET /api/status | بله | 2 | Rollback + Reload + کد 11 |
| tests/smoke-test.php | خیر | 1 | هشدار فقط |

## 4. تحلیل گزینه‌ها (Trade-offs)

| سیاست Rollback | سرعت بازگشت | خطر |
|---|---|---|
| خودکار در اولین شکست | چند ثانیه | مثبت کاذب شبکه → flap |
| خودکار پس از ۲ شکست پیاپی | flap کمتر | تأخیر ۲ برابر |
| دستی با هشدار | بدون flap | تأخیر انسانی |
| عدم Rollback (فقط هشدار) | — | تجربه کاربری تخریب‌شده |

مقایسه با جایگزین: Canary/Blue-Green کنترل ریزتر می‌دهند ولی زیرساخت اضافه می‌خواهند؛ این مخزن الگوی «Switch + Smoke + Rollback خودکار» را با symlink ساده پیاده می‌کند که روی تک‌سرور بدون وابستگی کار می‌کند. تفاوت با `scripts/test-runner.php`: تست واحد کد را **قبل از** Deploy می‌سنجد؛ Smoke سرویس **زنده را بعد از** Switch می‌سنجد.

## 5. طراحی (Design)
- اسکریپت `scripts/smoke.sh` با `set -euo pipefail` و متغیر `PREFIX`
- گام‌ها: Health (حلقه تلاشی) → بررسی‌های حیاتی → در شکست: rollback + reload + exit غیرصفر
- خروجی قابل‌پارس: هر خط با prefix `[SMOKE]`؛ کد خروج 0 فقط در موفقیت
- تابع کمکی `http_ok` با `curl --max-time` تا بررسی هرگز آویزان نشود

## 6. پیاده‌سازی (Implementation)
`scripts/smoke.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail
PREFIX="/var/www/app"
CUR="$PREFIX/current"
BASE_URL="${BASE_URL:-http://127.0.0.1:8080}"

http_ok() { # $1=path $2=retries → چاپ کد HTTP؛ شکست → return 1
    local path="$1" tries="$2" code=""
    for i in $(seq 1 "$tries"); do
        code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 \
            "${BASE_URL}${path}" || true)"
        if [ "$code" = "200" ]; then echo "$code"; return 0; fi
        sleep 1
    done
    return 1
}

rollback() { # بازگشت به نسخه قبلی + Reload
    local prev
    prev="$(ls -1t "$PREFIX/releases" | sed -n '2p')"
    if [ -n "$prev" ]; then
        ln -sfn "$PREFIX/releases/$prev" "$CUR"
        "$PREFIX/scripts/web-stop.sh" && "$PREFIX/scripts/web-start.sh"
        echo "[SMOKE][ROLLBACK] کامل شد؛ نسخه فعال: $prev"
    else
        echo "[SMOKE][ROLLBACK][WARN] نسخه قبلی یافت نشد — بررسی دستی!"
    fi
}

echo "[SMOKE] شروع بررسی نسخه $(readlink "$CUR")"

# گام ۱: Health — حیاتی
if ! code="$(http_ok /health.php 3)"; then
    echo "[SMOKE][FAIL] Health پاسخگو نیست"
    "$PREFIX/bin/php" "$PREFIX/tests/smoke-test.php" || true
    exit 10
fi
echo "[SMOKE][OK] health=$code"

# گام ۲: بررسی‌های حیاتی روی سرویس زنده
for path in "/" "/api/status"; do
    if ! code="$(http_ok "$path" 2)"; then
        echo "[SMOKE][FAIL] $path پاسخ 200 نداد"
        echo "[SMOKE][ROLLBACK] بازگشت به نسخه قبلی"
        rollback
        exit 11
    fi
    echo "[SMOKE][OK] $path=$code"
done

# گام ۳: تست داخلی مخزن (غیر حیاتی — فقط هشدار)
if [ -f "$PREFIX/tests/smoke-test.php" ]; then
    "$PREFIX/bin/php" "$PREFIX/tests/smoke-test.php" || \
        echo "[SMOKE][WARN] smoke-test.php شکست خورد؛ بررسی دستی لازم"
fi

echo "[SMOKE] همه بررسی‌های حیاتی موفق — نسخه پایدار است"
exit 0
```

## 7. مثال استفاده (Usage)

```bash
BASE_URL=http://127.0.0.1:8080 bash scripts/smoke.sh
# خروجی انتظاری (موفق):
# [SMOKE] شروع بررسی نسخه releases/20240601-091500
# [SMOKE][OK] health=200
# [SMOKE][OK] /=200
# [SMOKE][OK] /api/status=200
# [SMOKE] همه بررسی‌های حیاتی موفق — نسخه پایدار است
echo $?
# 0

# در شکست (کد خروج 11):
# [SMOKE][FAIL] /api/status پاسخ 200 نداد
# [SMOKE][ROLLBACK] کامل شد؛ نسخه فعال: 20240531-183000
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Smoke جای تست رگرسیون کامل (`scripts/test-runner.php`) را نمی‌گیرد
- Rollback خودکار Migration را برنمی‌گرداند؛ به همین دلیل Migrationها expand-only و عقب‌سازگار هستند (سند D-13)
- Retryهای Smoke نباید خودشان بار اضافی تولید کنند؛ فاصله تلاش حداقل 1s
- بررسی‌ها سبک می‌مانند؛ Smoke هرگز Migration/Seed اجرا نمی‌کند
- `BASE_URL` پیش‌فرض فقط برای حلقه محلی است؛ در تولید آدرس عمومی یا VIP تنظیم شود

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (set -euo pipefail؛ Timeout روی همه curl؛ بدون اجرای دستور دلبخواهی)
- [ ] Rollback خودکار پس از شکست حیاتی انجام و با کد خروج گزارش می‌شود

## 10. منابع و ارجاعات (References)
- php.net/manual/en/features.commandline.php
- nginx.org/en/docs/http/ngx_http_upstream_module.html
- مخزن: tests/smoke-test.php، scripts/test-runner.php، سندهای D-13 و D-18
