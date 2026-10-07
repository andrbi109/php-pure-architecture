# D-09 — Zero-Downtime Deploy

## 1. هدف (Purpose)
انتشار نسخه‌ی جدید بدون قطع حتی یک request، با Symlink Switching اتمی روی ساختار `releases/` + `current`، و شناخت دقیق دو استراتژی جایگزین (Blue-Green و Rolling) برای مقیاس‌های بزرگ‌تر.

## 2. پیش‌نیازها (Prerequisites)
- ساختار D-04: `/var/www/app/{releases,shared,current}`.
- Nginx با `$realpath_root` (سند D-02) تا مسیر real هر release درست حل شود.
- reload سریع PHP-FPM بعد از switch (گام D-11) به‌خاطر opcache با `validate_timestamps=0`.

## 3. مفهوم (Concept)
هر release در دایرکتوری تاریخ‌زده مستقل قرار می‌گیرد؛ وب‌سرور فقط به symlink ثابت `current` نگاه می‌کند. Switch یعنی بازسازی symlink در یک atomic step:

```
ln -nfs releases/release-B current.tmp && mv -Tf current.tmp current
```

`mv -Tf` روی همان filesystem **اتمیک** است؛ وب‌سرور بین دو درخواست یا release قدیم یا جدید را می‌بیند، هرگز حالت ترکیبی. درخواست‌های در‌جریان روی نسخه‌ی قدیم کامل می‌شوند (FPM per-request، بدون connection reuse بین releaseها). داده‌ها در `shared/` می‌مانند پس rollback بی‌درد است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| Symlink Switching (1 سرور) | اتمیک، rollback فوری، ساده | لحظه‌ی switch نسخه‌ها مخلوط‌شدنی در صف | ✅ انتخاب |
| Blue-Green (2 farm + LB) | switch کامل در سطح LB، تست قبل از ترافیک | 2× زیرساخت، پیچیدگی LB | مقیاس چندسرور |
| Rolling (n−1 همزمان) | بدون 2× سخت‌افزار | window مخلوط طولانی‌تر، health-check per node | خوشه‌های بزرگ |
| In-place update | ساده‌ترین | downtime در فایل‌های ناهماهنگ | رد مطلق |

مقایسه با جایگزین: Blue-Green همان ایده‌ی symlink را در سطح «سرور» می‌زند (LB flip)؛ Rolling یعنی Blue-Green node-by-node. برای تک‌سرور PHP خالص، symlink switching همان تضمین اتمی را با صفر زیرساخت اضافه می‌دهد.

## 5. طراحی (Design)
گام‌های release: (۱) rsync artifact به `releases/release-<ts>/`؛ (۲) لینک sharedها (`storage`, `var`, `.env`)؛ (۳) build: classmap (D-08) + cache warmup؛ (۴) health-check پیش از switch با php-cli مستقیم؛ (۵) atomic switch؛ (۶) reload FPM؛ (۷) smoke test روی پورت واقعی. در صورت شکست هر گام، بدون switch خارج می‌شویم — نسخه‌ی زنده دست‌نخورده.

## 6. پیاده‌سازی (Implementation)

```bash
#!/usr/bin/env bash
# scripts/switch-release.sh — Switch اتمی + reload FPM
set -euo pipefail
log() { echo "[$(date '+%F %T')] [switch] $*"; }
BASE="${DEPLOY_BASE:-/var/www/app}"
REL="${1:?usage: switch-release.sh <release-name>}"
[[ -d "$BASE/releases/$REL" ]] || { log "ERROR: release $REL not found"; exit 1; }

log "health-check (offline) for $REL"
"$BASE/releases/$REL/bin/php" "$BASE/releases/$REL/tests/smoke-test.php" >/dev/null \
  || { log "ERROR: smoke-test failed — NOT switching"; exit 1; }

OLD="$(readlink "$BASE/current" || true)"
log "switching current: ${OLD:-<none>} -> $REL"
ln -nfs "$BASE/releases/$REL" "$BASE/current.tmp"
mv -Tf "$BASE/current.tmp" "$BASE/current"       # اتمیک

log "reloading php-fpm (opcache reset)"
sudo systemctl reload php-fpm || log "WARN: fpm reload failed — manual check!"

sleep 1
CODE="$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1/healthz || echo 000)"
if [[ "$CODE" != "200" ]]; then
  log "ERROR: post-switch healthz=$CODE — rollback advised (see D-12)"
  exit 1
fi
log "deploy green: current=$REL"
```

جزئیات مهم Nginx برای سازگاری با symlink:
```nginx
fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
fastcgi_param DOCUMENT_ROOT   $realpath_root;
```

## 7. مثال استفاده (Usage)
```bash
bash scripts/switch-release.sh release-20250101120000
# [..] [switch] health-check (offline) for release-20250101120000
# [..] [switch] switching current: releases/release-2024... -> release-20250101120000
# [..] [switch] reloading php-fpm (opcache reset)
# [..] [switch] deploy green: current=release-20250101120000
```
خروجی انتظاری نادرست: `ERROR: smoke-test failed — NOT switching` و exit 1 — بدون هیچ تغییری در `current`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- درخواست‌های هم‌زمان با switch ممکن است نیمی با کد جدید و نیمی با کد قدیم پاسخ شوند؛ migrationهای backward-compatible اجباری (سند C-16).
- `mv -Tf` روی cross-filesystem اتمیک نیست؛ releases و current باید در همان volume باشند.
- opcache پس از switch تا reload با کد قدیم خدمت می‌کند؛ reload FPM جزء لاینفک است.
- پنجره‌ی کوتاهی که Nginx `$realpath_root` را دوباره resolve می‌کند بدون خطاست چون symlink همیشه معتبر است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (coreutils + curl؛ php.net/nginx.org فقط مرجع)
- [ ] سازگار با PHP 8.x (smoke-test با bin/php استاتیک)
- [ ] اجراشدنی با bin/php (health-check offline با باینری خود release)
- [ ] امن (sudo فقط برای reload، بدون رانینگ root برای اپ)
- [ ] Switch اتمیک با `mv -Tf` روی همان FS
- [ ] عدم switch در شکست هر گام؛ rollback مسیر رسمی دارد (D-12)

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/opcache.configuration.php
- nginx.org: https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html#fastcgi_param
- GNU coreutils mv (مرجع): https://www.gnu.org/software/coreutils/manual/
