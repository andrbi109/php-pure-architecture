# D-27 — CD Pipeline

## 1. هدف (Purpose)
انتقال خودکار آرتیفکت تأییدشده‌ی CI (سند D-26) به Staging، اجرای تست Smoke، و پس از تأیید دستی، انتشار در Production — با ساختار نسخه‌گذاری‌شده و مسیر بازگشت مشخص. هیچ نسخه‌ای بدون Smoke موفق نباید به Production برسد.

## 2. پیش‌نیازها (Prerequisites)
- آرتیفکت CI: `dist/app-*.tar.gz` همراه فایل `.sha256` (سند D-26).
- سرورهای Staging و Production با PHP-FPM و Nginx (سندهای D-02..D-04).
- ساختار دایرکتوری: `/var/www/<env>/releases/<timestamp>` + symlink `current`.
- ابزار bash روی سرور: `tar`, `ln`, `mv`, `curl`؛ و `bin/php` داخل آرتیفکت.
- اسکریپت‌های `tests/smoke-test.php` و `scripts/post-deploy-check.php` (داخل آرتیفکت).

## 3. مفهوم (Concept)
الگوی «Release Directory + Symlink»: هر نسخه در `releases/<timestamp>` باز می‌شود و symlink `current` تنها نقطه‌ی سوئیچ است؛ سوییچ با `ln -sfn` + `mv -T` اتمی است. جریان:
1. Staging: unpack → گیت محیط → سوییچ → Smoke آنلاین → `healthz`.
2. Production: همان گام‌ها + تأیید دستی (Manual Approval) پیش از شروع.
3. پس از انتشار Production: گیت Hardening (سند D-25) و بررسی سلامت.

## 4. تحلیل گزینه‌ها (Trade-offs)
| روش | سرعت انتشار | بازگشت | پیچیدگی | مناسب برای |
|---|---|---|---|---|
| Symlink releases (این سند) | ثانیه | سوییچ به نسخه قبل | کم | همه‌جا |
| rsync درجا روی پوشه فعال | متوسط | ندارد | کم | نامناسب |
| Blue-Green کامل (سند D-28) | بسیار سریع | فوری با سوییچ upstream | متوسط | ترافیک بالا |
| ایمیج Docker (سندهای D-34/D-35) | سریع | اجرای نسخه قبلی ایمیج | متوسط | زیرساخت کانتینری |

مقایسه با جایگزین: کپی مستقیم rsync روی پوشه فعال بدون نسخه‌گذاری است؛ بازگشت ممکن نیست و در حین کپی، وضعیت ناسازگار (نیمی فایل جدید، نیمی قدیمی) دیده می‌شود — رد می‌شود.

## 5. طراحی (Design)
Stages به ترتیب: 1) دانلود آرتیفکت 2) unpack در `releases/<ts>` 3) گیت محیط با `scripts/verify-php-env.php` 4) سوییچ اتمی symlink 5) Smoke آنلاین با `APP_URL` 6) `healthz` 7) در Production: تأیید دستی قبل از Stage اول، سپس Hardening (D-25). هر Stage فقط با کد خروج ۰ به Stage بعد می‌رود.

## 6. پیاده‌سازی (Implementation)
### 6.1 ci/deploy.sh
```bash
#!/usr/bin/env bash
set -euo pipefail
ENV="${1:?staging|production}"
ART="${2:?dist/app-*.tar.gz}"
BASE="/var/www/${ENV}"
TS="$(date -u +%Y%m%d%H%M%S)"
REL="${BASE}/releases/${TS}"
mkdir -p "$REL"
tar -xzf "$ART" -C "$REL"
sha256sum -c "${ART}.sha256"   # اصالت آرتیفکت
"$REL/bin/php" "$REL/scripts/verify-php-env.php"          # گیت محیط
ln -sfn "$REL" "${BASE}/.current.tmp" && mv -T "${BASE}/.current.tmp" "${BASE}/current"
APP_URL="https://${ENV}.example.com" "$REL/bin/php" "$REL/tests/smoke-test.php"
if [ "$ENV" = "production" ]; then
  pkill -USR2 -f 'php-fpm: master process' || true        # پاک‌سازی opcache
fi
echo "DEPLOY OK: ${ENV} -> ${TS}"
```

### 6.2 cd-pipeline.yaml (مفهومی)
```yaml
name: cd
on:
  workflow_run:
    workflows: ["ci"]
    types: [completed]
    branches: [main]
jobs:
  staging:
    if: ${{ github.event.workflow_run.conclusion == 'success' }}
    runs-on: ubuntu-latest
    environment: staging
    steps:
      - uses: actions/checkout@v4
      - uses: actions/download-artifact@v4
        with: { name: app-dist }
      - run: bash ci/deploy.sh staging app-*.tar.gz
      - run: curl -fsS https://staging.example.com/healthz
  approval:
    needs: staging
    runs-on: ubuntu-latest
    environment: production          # قاعده Required reviewers = تأیید دستی
    steps:
      - run: echo "release approved by reviewer"
  production:
    needs: approval
    runs-on: ubuntu-latest
    environment: production
    steps:
      - uses: actions/checkout@v4
      - uses: actions/download-artifact@v4
        with: { name: app-dist }
      - run: bash ci/deploy.sh production app-*.tar.gz
      - run: cd /var/www/production/current && bin/php scripts/post-deploy-check.php   # سند D-25
      - run: curl -fsS https://app.example.com/healthz
```

### 6.3 بازگشت یک‌فرمانی
```bash
ln -sfn /var/www/production/releases/<PREV> /var/www/production/.sw \
  && mv -T /var/www/production/.sw /var/www/production/current
```

## 7. مثال استفاده (Usage)
```bash
bash ci/deploy.sh staging dist/app-abc123.tar.gz
# خروجی انتظاری:
#   (verify-php-env) پیام موفق محیط
#   [smoke] نتیجه: PASS=n FAIL=0
#   DEPLOY OK: staging -> 20250101120000
curl -fsS https://staging.example.com/healthz    # پاسخ 200 با status ok
```
در شکست Smoke، `set -e` اسکریپت را متوقف می‌کند؛ چون سوییچ ممکن است انجام شده باشد، بلافاصله دستور بازگشت بخش 6.3 را اجرا کنید.

## 8. محدودیت‌ها و هشدارها (Limitations)
- مهاجرت‌های دیتابیس باید سازگار رو به عقب (N-1) باشند وگرنه Rollback شکست می‌خورد.
- `pkill -USR2` فقط روی Production و برای پاک‌سازی opcache است؛ در Staging لازم نیست.
- YAML مفهومی است؛ تأیید دستی باید با قواعد محافظت‌شده‌ی environment پیاده شود نه پیام چت.
- نگهداری N نسخه اخیر (مثلاً ۵) و پاک‌سازی نسخه‌های قدیمی را در کران جداگانه بگذارید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (آرتیفکت checksumدار و بدون اسرار)
- [ ] Smoke پیش از سوییچ و پس از سوییچ اجرا شده است
- [ ] مسیر بازگشت یک‌فرمانی مستند و آزموده شده

## 10. منابع و ارجاعات (References)
- php.net — CLI و متغیرهای محیطی: https://www.php.net/manual/en/features.commandline.php
- php.net — opcache و پاک‌سازی آن: https://www.php.net/manual/en/book.opcache.php
- nginx.org — کنترل و بارگذاری مجدد پیکربندی: https://nginx.org/en/docs/control.html
