# D-04 — Directory Structure

## 1. هدف (Purpose)
تعریف ساختار دایرکتوری استاندارد deploy به‌گونه‌ای که فقط `public/` قابل‌دسترسی از وب باشد، `src/` و `config/` هرگز از HTTP سرو نشوند، و پرمیشن‌های فایل/دایرکتوری حداقلِ لازم را داشته باشند.

## 2. پیش‌نیازها (Prerequisites)
- وب‌سرور پیکربندی‌شده (سند D-02).
- کاربر سیستم `www-data` برای FPM و کاربر deploy جدا برای انتشار.
- اسکریپت `scripts/bootstrap-project.php` برای bootstrap ساختار در dev.

## 3. مفهوم (Concept)
اصل «webroot کوچک»: دایرکتوری که وب‌سرور root می‌کند فقط باید فایل‌های قابل‌سرو (`index.php`، assets) داشته باشد. همه‌ی کد، پیکربندی و state اجرایی بیرون webroot می‌مانند. در deploy با release directory (سند D-09)، این ساختار داخل هر release تکرار می‌شود و `storage/` به‌صورت symlink مشترک بین releaseها نگه داشته می‌شود تا داده‌های کاربر بین نسخه‌ها زنده بمانند.

```
/var/www/app/
├── releases/        # release-20250101120000/ ... (D-09)
├── current -> releases/release-20250101120000   (symlink اتمی)
└── shared/
    ├── storage/     # uploads، queue، cache فایل‌محور
    └── var/         # sessions، logs
```

داخل هر release: `public/` (webroot)، `src/`، `config/`، `scripts/`، `tests/`، `bin/php`.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| webroot = ریشه پروژه | سریع برای prototayp | src/ و config/ از وب سرو می‌شوند | رد — نقض امنیت |
| webroot = public/ + بقیه بیرون | جدایی صریح code/web | نیاز به try_files/RewriteRule | ✅ انتخاب |
| Phar تک‌فایل (D-10) | انتشار اتمی کامل | دیباگ سخت‌تر، opcache مسیر-محور | گزینه تکمیلی |
| storage داخل release | سادگی | داده بین releaseها گم می‌شود | رد — shared symlink |

مقایسه با جایگزین: ساختار بدون `shared/` ساده‌تر است ولی هر deploy باید فایل‌های کاربر را rsync کند؛ با `shared/` فقط symlink زدن کافی است و rollback هم داده‌ها را دست‌نخورده نگه می‌دارد.

## 5. طراحی (Design)
قواعد پرمیشن:
- دایرکتوری‌ها: `0755` (مالک deploy نوشتن، بقیه فقط خواندن/عبور).
- فایل‌های کد: `0644`.
- `storage/` و `var/`: `0770` با گروه `www-data` تا FPM بنویسد ولی وب دیگران نه.
- `.env`: `0640` مالک deploy، گروه www-data (سند D-06).
- `public/` تنها دایرکتوری با خوانش عمومی برای وب‌سرور؛ بقیه از deny rules هم محافظت می‌شوند (دفاع در عمق).

## 6. پیاده‌سازی (Implementation)

```bash
#!/usr/bin/env bash
# scripts/init-dirs.sh — ساخت درخت دایرکتوری و اعمال permissions
set -euo pipefail
log() { echo "[$(date '+%F %T')] [init-dirs] $*"; }
BASE="${DEPLOY_BASE:-/var/www/app}"
log "creating tree under $BASE"
mkdir -p "$BASE"/{releases,shared/storage,shared/var/sessions,shared/var/logs}
sudo chown -R deploy:deploy "$BASE/releases"
sudo chown -R deploy:www-data "$BASE/shared"
sudo chmod -R 2770 "$BASE/shared"      # setgid: فایل‌های جدید هم گروه www-data
log "tree ready"
```

```bash
#!/usr/bin/env bash
# scripts/fix-permissions.sh — پس از هر release (از deploy D-11 فراخوانی می‌شود)
set -euo pipefail
REL="${1:?usage: fix-permissions.sh <release-dir>}"
log() { echo "[$(date '+%F %T')] [fix-perms] $*"; }
find "$REL" -type d -not -path '*/storage*' -exec chmod 755 {} +
find "$REL" -type f -exec chmod 644 {} +
chmod 640 "$REL/.env" 2>/dev/null || true
chown -R deploy:www-data "$REL/storage" "$REL/var" 2>/dev/null || true
chmod 770 "$REL/storage" "$REL/var" 2>/dev/null || true
log "permissions applied to $REL"
```

ساختار داخل release (تولیدشده با bootstrap):
```
release-20250101120000/
├── public/index.php      # تنها نقطه‌ی ورود HTTP
├── src/                  # کد اپ — بیرون webroot
├── config/{dev,prod}.php # پیکربندی (D-05)
├── storage -> ../../shared/storage
├── var     -> ../../shared/var
├── bin/php                # باینری استاتیک
└── scripts/ tests/
```

## 7. مثال استفاده (Usage)
```bash
bash scripts/init-dirs.sh
# [2025-01-01 10:00:00] [init-dirs] creating tree under /var/www/app
# [2025-01-01 10:00:00] [init-dirs] tree ready

ls -la /var/www/app/shared/storage
# انتظاری: drwxrws--- deploy www-data  (setgid + گروه www-data)
curl -s -o /dev/null -w '%{http_code}\n' https://app.example.com/src/App/Controllers/HomeController.php
# انتظاری: 403  (deny rule از D-02)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `open_basedir` در FPM (سند D-03) باید مسیرهای واقعی این درخت را پوشش دهد.
- setgid روی storage اجباری نیست ولی جلوی ناسازگاری گروه فایل‌های جدید را می‌گیرد.
- اگر وب‌سرور و deploy کاربر یکسان باشند، جداسازی پرمیشن بی‌معنا می‌شود؛ دو کاربر نگه دارید.
- symlinkهای storage از داخل webroot قابل‌حل هستند اگر webroot اشتباهاً ریشه باشد — webroot فقط `public/`.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط coreutils)
- [ ] سازگار با PHP 8.x (نمونه‌های مسیر با PHP 8.2+ تست شده)
- [ ] اجراشدنی با bin/php (bootstrap-project.php همان درخت را در dev می‌سازد)
- [ ] امن (webroot=minimal، 0640 برای .env، deny src/ و config/)
- [ ] جدول permissions در طراحی مستند شد
- [ ] shared/ برای بقای داده بین releaseها

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/function.chmod.php
- nginx.org: https://nginx.org/en/docs/http/ngx_http_core_module.html#root
- Apache httpd (مرجع): https://httpd.apache.org/docs/2.4/mod/core.html#options
