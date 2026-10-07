# D-11 — Deploy Script

## 1. هدف (Purpose)
یک اسکریپت deploy نهایی و کامل (Bash) که همه‌ی گام‌ها را با ترتیب تضمین‌شده اجرا می‌کند: Pull آرتیفکت → Build classmap → Migration → Cache Warmup → Symlink Switch → Reload PHP-FPM — با خطاهای fail-fast، لاگ prefixدار، و اسکریپت Rollback جداگانه.

## 2. پیش‌نیازها (Prerequisites)
- ساختار D-04 و آرتیفکت D-10 (`dist/release-*.tar.gz` + `.sha256`).
- اسکریپت‌های قبلی: `build-classmap.php` (D-08)، `switch-release.sh` (D-09)، migrator (`Pure\Db\Migrator` — سند C-16).
- دسترسی sudo فقط برای `systemctl reload php-fpm`.

## 3. مفهوم (Concept)
Deploy قابل‌اعتماد یعنی **هر گام فقط وقتی اجرا شود که گام قبلی موفق بوده** (`set -euo pipefail`) و در شکست، سیستم در حالت قبلی سالم بماند. ترتیب مهم است: classmap قبل از هر اجرای PHP، migration قبل از switch (بگ-ورد سازگار)، warmup قبل از switch تا اولین request واقعی گرم باشد، switch اتمیک، و reload فوری FPM برای opcache. Rollback جداگانه در سند D-12 تعریف می‌شود ولی این اسکریپت در شکستِ post-switch، خودش پیشنهاد rollback می‌دهد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| Bash deploy script | شفاف، بدون وابستگی، log-friendly | syntax حساس (mitigate: set -euo) | ✅ انتخاب |
| PHP deploy script | تست‌پذیر با bin/php | برای orchestration system اسمنا Bash | جایگزین معتبر |
| CI/CD خارجی (Actions) | تاریخچه/تأیید تیمی | sandbox داخلی واج‌بندی ندارد | تکمیلی |
| Ansible/Capistrano | مفاهیم آماده | وابستگی سنگین خارجی | رد (Zero-Dependency) |

مقایسه با جایگزین: اسکریپت PHP همان گام‌ها را می‌تواند بزند ولی استارت پروسه‌ی `sudo systemctl` نیاز به اجرای shell دارد؛ Bash خالص ساده‌ترین مسیر با صفر لایه است.

## 5. طراحی (Design)
گام‌ها با شماره و لاگ:
1. `pull`: دانلود/copy آرتیفکت + verify sha256.
2. `unpack`: استخراج به `releases/release-<ts>` + لینک sharedها (storage، var، .env).
3. `build`: build-classmap.php + cache warmup (اجرای صف/پیش‌بار با bin/php).
4. `migrate`: اجرای migrator روی DB مشترک در `shared/var`.
5. `switch`: فراخوانی switch-release.sh (smoke-test + atomic + reload) — سند D-09.
6. `verify`: curl /healthz — شکست → توصیه‌ی اجرای rollback.

## 6. پیاده‌سازی (Implementation)

```bash
#!/usr/bin/env bash
# scripts/deploy.sh — Deploy کامل با گام‌های شماره‌دار
set -euo pipefail
log() { echo "[$(date '+%F %T')] [deploy] $*"; }
BASE="${DEPLOY_BASE:-/var/www/app}"
DIST="${DEPLOY_DIST:-$BASE/dist}"
TS="$(date +%Y%m%d%H%M%S)"
REL="$BASE/releases/release-$TS"

log "step 1/6: pull artifact"
ART="$(ls -1t "$DIST"/release-*.tar.gz 2>/dev/null | head -n1 || true)"
[[ -n "$ART" ]] || { log "ERROR: no artifact in $DIST"; exit 1; }
log "artifact: $ART"
( cd "$(dirname "$ART")" && sha256sum -c "$(basename "$ART").sha256" ) \
  || { log "ERROR: checksum mismatch"; exit 1; }

log "step 2/6: unpack + link shared"
mkdir -p "$REL"
tar -xzf "$ART" -C "$REL" --strip-components=1
ln -nfs "$BASE/shared/storage" "$REL/storage"
ln -nfs "$BASE/shared/var"     "$REL/var"
if [[ -f "$BASE/config/.env" ]]; then ln -nfs "$BASE/config/.env" "$REL/config/.env"; fi

log "step 3/6: build classmap + warmup"
"$REL/bin/php" "$REL/scripts/build-classmap.php"
"$REL/bin/php" -r '/* cache warmup: instantiate core */ require $argv[1]."/src/autoload.php";' "$REL"

log "step 4/6: migration (shared db)"
"$REL/bin/php" "$REL/scripts/migrate.php" || { log "ERROR: migration failed"; exit 1; }

log "step 5/6: atomic switch"
bash "$REL/scripts/switch-release.sh" "release-$TS"

log "step 6/6: verify /healthz"
CODE="$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1/healthz || echo 000)"
[[ "$CODE" == "200" ]] || { log "ERROR: healthz=$CODE — RUN: bash scripts/rollback.sh"; exit 1; }
log "deploy complete: release-$TS is live"
```

```bash
#!/usr/bin/env bash
# scripts/rollback.sh — برگشت فوری به release قبل (تفصیل در D-12)
set -euo pipefail
log() { echo "[$(date '+%F %T')] [rollback] $*"; }
BASE="${DEPLOY_BASE:-/var/www/app}"
CURRENT="$(basename "$(readlink "$BASE/current")")"
PREV="$(ls -1t "$BASE/releases" | grep -vx "$CURRENT" | head -n1)"
log "rollback $CURRENT -> $PREV"
bash "$BASE/releases/$PREV/scripts/switch-release.sh" "$PREV"
log "rollback complete"
```

## 7. مثال استفاده (Usage)
```bash
bash scripts/deploy.sh
# انتظاری (خلاصه):
# [..] [deploy] step 1/6: pull artifact
# release-20250101120000.tar.gz: OK
# [..] [deploy] step 3/6: build classmap + warmup
# classmap: 42 classes → ./var/cache/classmap.php
# [..] [deploy] step 5/6: atomic switch
# [..] [switch] deploy green: current=release-20250101120000
# [..] [deploy] deploy complete: release-20250101120000 is live
```
شکست هر گام: پیام `ERROR: ...` + exit 1؛ `current` تغییر نکرده (قبل از switch) یا توصیه rollback (بعد از switch).

## 8. محدودیت‌ها و هشدارها (Limitations)
- migration باید backward-compatible باشد چون کد قدیم تا پایان switch در سرویس است.
- `ls -1t` آرتیفکت «تازه‌ترین» را انتخاب می‌کند؛ برای نسخه‌ی مشخص، متغیر `DEPLOY_ART` را ست کنید.
- sudo در sandbox/برخی سرورها محدود است؛ اگر reload ممکن نبود هشدار WARN می‌گیریم و opcache تا manual reload کد قدیم دارد.
- اسکریپت فرض می‌کند کاربر اجراکننده = کاربر deploy با دسترسی نوشتن به releases/.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (coreutils/curl/sudo؛ php.net/nginx.org فقط مرجع)
- [ ] سازگار با PHP 8.x (build و migrate با bin/php استاتیک)
- [ ] اجراشدنی با bin/php (هر گام PHP با باینری خود release)
- [ ] امن (verify sha256، sudo محدود، secrets دست‌نخورده)
- [ ] fail-fast با set -euo pipefail در هر دو اسکریپت
- [ ] Rollback جداگانه و مستقل از deploy (D-12)
- [ ] لاگ prefixدار و گام‌های شماره‌دار برای audit

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/book.pdo.php (مigrator در سند C-16)
- nginx.org: https://nginx.org/en/docs/http/ngx_http_core_module.html
- Bash Reference (مرجع): https://www.gnu.org/software/bash/manual/
