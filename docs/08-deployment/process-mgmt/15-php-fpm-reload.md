# D-15 — PHP-FPM Reload

## 1. هدف (Purpose)
اجرای Reload بدون قطع سرویس برای PHP-FPM پس از هر Deploy، با درک دقیق سیگنال‌های پردازش Master، انتخاب مسیر درست بین `systemctl` و سیگنال `USR2`، و قاعده مشخص برای استفاده از `opcache_reset`.

## 2. پیش‌نیازها (Prerequisites)
- PHP-FPM نصب و شناسایی Master از pidfile یا `pgrep`
- اسکریپت‌های `scripts/web-start.sh` و `scripts/web-stop.sh` به‌عنوان fallback
- nginx در جلوی FPM (پیکربندی کامل در سند D-24)
- دسترسی root/sudo برای ارسال سیگنال

## 3. مفهوم (Concept)
Reload یعنی «بارگذاری مجدد پیکربندی و کد بدون قطع اتصالات فعال». دو مسیر رایج:
- `systemctl reload php-fpm` مفهومی معادل ارسال `USR2` به Master است (در واحدهای systemd استاندارد).
- بدون systemd، مستقیماً `kill -USR2 <master_pid>` ارسال می‌کنیم.
FPM پس از Reload، Workerهای قدیمی را Graceful جمع می‌کند (پاسخ‌های در جریان تا اتمام ادامه می‌یابند) و Workerهای جدید با opcache تازه بالا می‌آیند؛ بنابراین `opcache_reset()` فقط در موارد خاص لازم است (Workerهای long-running خارج از FPM یا تغییر preload) — چون خود Reload حافظه opcache را بازسازی می‌کند.

جدول سیگنال‌های PHP-FPM:

| سیگنال | اثر | کاربرد در Deploy |
|---|---|---|
| USR2 | Reload باینری + پیکربندی (re-exec Master) | مسیر اصلی پس از Deploy |
| USR1 | بازگشایی فایل‌های Log | پس از Log Rotation (سند D-20) |
| QUIT | Graceful shutdown و انتظار برای اتمام درخواست‌ها | توقف برنامه‌ریزی‌شده |
| TERM | توقف Graceful سریع‌تر Workerها | توقف سرویس عادی |
| INT | توقف فوری Master | اضطراری |

## 4. تحلیل گزینه‌ها (Trade-offs)

| روش | مزیت | عیب |
|---|---|---|
| systemctl reload (USR2) | استاندارد، لاگ‌محور، هم‌گام با بوت سیستم | نیازمند systemd و دسترسی root |
| kill -USR2 مستقیم | بدون وابستگی؛ در کانتینر هم کار می‌کند | مدیریت PID دستی |
| stop/start کامل (web-stop.sh → web-start.sh) | ساده‌ترین و قطعی‌ترین | قطع سرویس چند ثانیه‌ای |
| opcache_reset() در کد | بدون سیگنال | در FPM بی‌معناست (هر Request تازه اجرا می‌شود)؛ فقط برای پردازش مداوم |

مقایسه با جایگزین: ری‌استارت کامل کد را قطعی مطمئن می‌کند اما اتصالات فعال (SSE، آپلود طولانی) را می‌شکند؛ Reload سیگنالی ترافیک جاری را حفظ می‌کند و انتخاب پیش‌فرض ماست.

## 5. طراحی (Design)
ترتیب امن Reload:
1. Publish نسخه جدید (Switch — سندهای D-13 و D-22)
2. شناسایی Master PID از pidfile با fallback به `pgrep -o`
3. ارسال `USR2` و انتظار برای پاسخ‌گویی مجدد (بررسی Health با Timeout)
4. در صورت Timeout: fallback با `scripts/web-stop.sh` + `scripts/web-start.sh`
5. ثبت رویداد در لاگ Deploy

## 6. پیاده‌سازی (Implementation)
`scripts/fpm-reload.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail
PREFIX="/var/www/app"
PIDFILE="${PREFIX}/run/php-fpm.pid"
HEALTH_URL="${HEALTH_URL:-http://127.0.0.1:8080/health.php}"
TIMEOUT="${TIMEOUT:-15}"

# مسیر ۱: systemd (اگر سرویس فعال بود)
if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet php-fpm 2>/dev/null; then
    echo "[FPM] systemctl reload php-fpm"
    systemctl reload php-fpm
    exit 0
fi

# مسیر ۲: USR2 بدون systemd
MASTER="$(cat "$PIDFILE" 2>/dev/null || pgrep -o -f 'php-fpm: master process' | head -n1)"
[ -n "${MASTER:-}" ] || { echo "[FPM] Master یافت نشد"; exit 1; }
echo "[FPM] ارسال USR2 به Master=$MASTER"
kill -USR2 "$MASTER"

for i in $(seq 1 "$TIMEOUT"); do
    if curl -fsS --max-time 3 "$HEALTH_URL" >/dev/null 2>&1; then
        echo "[FPM] Reload کامل شد (پاسخ‌گویی برقرار است)"
        exit 0
    fi
    sleep 1
done
echo "[FPM] Timeout؛ fallback به stop/start"
"$PREFIX/scripts/web-stop.sh"
"$PREFIX/scripts/web-start.sh"
echo "[FPM] بازگشت به سرویس"
```

پیکربندی مفهومی Pool (FPM):

```ini
; /etc/php/8.2/fpm/pool.d/www.conf — مفهومی
[www]
pm = dynamic
pm.max_children = 20
pm.start_servers = 5
pm.min_spare_servers = 3
pm.max_spare_servers = 10
pm.max_requests = 500            ; بازیابی دوره‌ای Workerها (ضد نشتی حافظه)
slowlog = /var/log/php-fpm/slow.log
request_slowlog_timeout = 2s
pid = /var/www/app/run/php-fpm.pid
emergency_restart_threshold = 10
emergency_restart_interval = 1m
```

قاعده `opcache_reset` (فقط موارد لازم):

```php
<?php
declare(strict_types=1);
// فقط برای Workerهای long-running CLI پس از Deploy؛ در FPM معمولاً لازم نیست.
if (function_exists('opcache_reset') && PHP_SAPI === 'cli') {
    opcache_reset();
    echo "[OPCACHE] cache پردازش طولانی‌عمر بازنشانی شد\n";
}
```

## 7. مثال استفاده (Usage)

```bash
bash scripts/fpm-reload.sh
# خروجی انتظاری:
# [FPM] ارسال USR2 به Master=1234
# [FPM] Reload کامل شد (پاسخ‌گویی برقرار است)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `USR2` باینری PHP را هم re-exec می‌کند؛ در حین Upgrade PHP با احتیاط و پس از تست اجرا شود
- در کانتینر بدون init، سیگنال باید به PID 1 (مدیر پردازش) داده شود نه مستقیم به Master
- `opcache_reset()` هرگز در حین ترافیک روی خود FPM اجرا نشود؛ درخواست‌های هم‌زمان را مختل می‌کند
- Health URL باید سبک باشد و وابستگی سنگین DB نداشته باشد (سند D-18)

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (fallback تعریف‌شده + Timeout + بدون اجرای دستورات دلبخواهی)
- [ ] Reload بدون قطع اتصالات فعال انجام می‌شود

## 10. منابع و ارجاعات (References)
- php.net/manual/en/install.fpm.php
- php.net/manual/en/function.opcache-reset.php
- nginx.org/en/docs/http/ngx_http_fastcgi_module.html
- مخزن: scripts/web-start.sh، scripts/web-stop.sh، سند D-20
