# D-12 — Rollback Strategy

## 1. هدف (Purpose)
برگشت سریع (زیر یک دقیقه) به نسخه‌ی پایدار قبلی با symlink، سیاست نگهداری N release اخیر، حذف امن نسخه‌های قدیمی، و قواعد سازگاری DB بین نسخه‌ها.

## 2. پیش‌نیازها (Prerequisites)
- ساختار D-04/D-09: `releases/` با حداقل دو release سالم و `current` symlink.
- deploy script سند D-11 اجرا شده باشد (release تازه‌ی سالم موجود).
- health endpoint پاسخ‌گو (`/healthz`) برای راستی‌آزمایی پس از rollback.

## 3. مفهوم (Concept)
Rollback با symlink یعنی فقط بازنشاندن `current` به release قبلی + reload FPM — بدون build، بدون migrate، بدون دانلود. شرط درستی این کار: **migrationها forward-compatible** طراحی شده باشند (سند C-16): هر migration فقط ستون/جدول اضافه می‌کند و کد قدیم با ستون‌های جدید live می‌ماند. اگر migrationی destructive باشد (DROP/RENAME)، rollback کدی کافی نیست و باید restore-from-backup (سند C-58) در طرح ریسک باشد.

سیاست نگهداری: آخرین **N=5** release نگه داشته می‌شود؛ releaseهای قدیمی‌تر با اسکریپت prune حذف می‌شوند ولی فقط وقتی حداقل یک release بازگشتی سالم باقی است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| Symlink به release قبلی | < 60s، بدون rebuild | نیازمند forward-compatible migrations | ✅ انتخاب |
| Deploy مجدد نسخه‌ی قبلی از آرتیفکت | مستقل از releases/ | کند (گام‌های کامل build) | فallback |
| Restore از backup کامل | در برابر خرابی DB کامل | RTO طولانی، ازدست‌رفتن داده تازه | آخرین خط دفاع |
| Feature flag خاموشی (C-52) | بدون switch نسخه | فقط برای تغییرات flagable | مکمل |

مقایسه با جایگزین: باز-deploy نسخه‌ی قبلی از آرتیفکت safe است ولی هر گام D-11 را دوباره طی می‌کند؛ symlink فوری است پس مسیر اول، و باز-deploy فقط وقتی که releases خراب‌اند.

## 5. طراحی (Design)
سه عملیات:
1. `rollback.sh` — انتخاب خودکار release قبلی سالم؛ atomic switch؛ reload؛ verify.
2. `rollback <release>` — برگشت به release مشخص (برای چند step عقب).
3. `prune-releases.sh` — نگهداری آخرین N؛ حذف با محافظ «هرگز current را حذف نکن» و لاگ.

ملاحظات opcache: reload فوری FPM بعد از switch؛ در ابزارهای بدون reload، خود flag `opcache.reset_manual` کافی نیست چون validate_timestamps=0 (سند D-03).

## 6. پیاده‌سازی (Implementation)

```bash
#!/usr/bin/env bash
# scripts/rollback.sh — Rollback فوری با symlink (کد کامل)
set -euo pipefail
log() { echo "[$(date '+%F %T')] [rollback] $*"; }
BASE="${DEPLOY_BASE:-/var/www/app}"

CURRENT_LINK="$BASE/current"
[[ -L "$CURRENT_LINK" ]] || { log "ERROR: $CURRENT_LINK is not a symlink"; exit 1; }
CURRENT="$(basename "$(readlink "$CURRENT_LINK")")"

# انتخاب هدف: آرگومان یا release قبلی در ls -1t
if [[ $# -ge 1 ]]; then TARGET="$1"; else
  TARGET="$(ls -1t "$BASE/releases" | grep -vx "$CURRENT" | head -n1 || true)"
fi
[[ -n "$TARGET" && -d "$BASE/releases/$TARGET" ]] || { log "ERROR: no valid release to rollback"; exit 1; }

if [[ "$TARGET" == "$CURRENT" ]]; then log "already on $TARGET"; exit 0; fi

log "health-check offline for $TARGET"
"$BASE/releases/$TARGET/bin/php" "$BASE/releases/$TARGET/tests/smoke-test.php" >/dev/null \
  || { log "ERROR: target release failed smoke-test — abort"; exit 1; }

log "switching current: $CURRENT -> $TARGET"
ln -nfs "$BASE/releases/$TARGET" "$BASE/current.tmp"
mv -Tf "$BASE/current.tmp" "$BASE/current"
sudo systemctl reload php-fpm || log "WARN: fpm reload failed"

sleep 1
CODE="$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1/healthz || echo 000)"
[[ "$CODE" == "200" ]] || { log "ERROR: healthz=$CODE — inspect logs!"; exit 1; }
log "rollback complete: $TARGET is live (previous: $CURRENT)"
```

```bash
#!/usr/bin/env bash
# scripts/prune-releases.sh — نگهداری آخرین N release
set -euo pipefail
log() { echo "[$(date '+%F %T')] [prune] $*"; }
BASE="${DEPLOY_BASE:-/var/www/app}"
KEEP="${RELEASE_KEEP:-5}"
CURRENT="$(basename "$(readlink "$BASE/current")")"
LIST="$(ls -1t "$BASE/releases" | tail -n +$((KEEP + 1)) | grep -vx "$CURRENT" || true)"
for r in $LIST; do
  log "removing $r"
  rm -rf "$BASE/releases/$r"
done
log "kept: $(ls -1t "$BASE/releases" | wc -l) releases (policy N=$KEEP, current=$CURRENT protected)"
```

## 7. مثال استفاده (Usage)
```bash
bash scripts/rollback.sh
# [..] [rollback] switching current: release-20250101120000 -> release-20250101100000
# [..] [rollback] rollback complete: release-20250101100000 is live (previous: release-...)

bash scripts/prune-releases.sh
# [..] [prune] removing release-20241231100000
# [..] [prune] kept: 5 releases (policy N=5, current=release-... protected)

curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/healthz   # انتظاری: 200
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- rollback داده را برنمی‌گرداند؛ اگر release جدید داده‌ای نوشته که کد قدیم نمی‌فهمد، نیاز به forward-compatible schema (مثلاً ستون nullable) دارید.
- فقط یک step عقب به‌صورت خودکار انتخاب می‌شود؛ برای عقب‌تر، release صریح بدهید.
- prune در حین درخواست‌های در‌جریان به release قدیمی می‌تواند شکست بدهد؛ prune را فقط در ترافیک پایین یا بلافاصله بعد از deploy موفق اجرا کنید.
- `current` همیشه محافظت می‌شود ولی کاربر root می‌تواند هر چیزی را حذف کند — prune با کاربر deploy اجرا شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (coreutils + curl؛ php.net/nginx.org فقط مرجع)
- [ ] سازگار با PHP 8.x (smoke-test هر release با bin/php خودش)
- [ ] اجراشدنی با bin/php (health-check offline پیش از هر switch)
- [ ] امن (sudo فقط reload، محافظت از current، smoke-test قبل از switch)
- [ ] rollback زیر 60 ثانیه در سناریوی استاندارد
- [ ] سیاست N release + prune محافظت‌شده مستند و کدنویسی‌شده
- [ ] قاعده‌ی forward-compatible migrations صراحتاً ذکر شد

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/opcache.configuration.php
- nginx.org: https://nginx.org/en/docs/http/ngx_http_core_module.html#try_files
- سند C-16 (Migration Runner)، سند C-58 (Backup/Restore)، سند D-09/D-11.
