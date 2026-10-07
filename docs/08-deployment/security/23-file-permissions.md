# D-23 — File Permissions

## 1. هدف (Purpose)
اعمال مدل مجوزهای کمینه (Least Privilege) روی درخت پروژه: 644 برای فایل‌ها، 755 برای پوشه‌ها، 600 برای Secretها؛ مالکیت تفکیک‌شده؛ و ممنوع‌بودن دسترسی Write در `src/` و `public/` در زمان اجرا.

## 2. پیش‌نیازها (Prerequisites)
- دسترسی root/sudo برای `chown`
- کاربر سرویس `www-data` و کاربر دیپلوی `deploy`
- مطالعه سندهای 45-php-config-hardening.md و 46-web-server-hardening.md
- PHP هرگز با root اجرا نشود

## 3. مفهوم (Concept)
سه منطقه مجوز:
- **کد** (`src/`، `public/`، `config/`، `tests/`): فقط‌خواندنی برای سرویس؛ مالک آن `deploy`
- **Secret** (`config/secrets/`، `.env`): مجوز 600؛ فقط پروسه سرویس بخواند
- **Runtime** (`storage/`، `data/`): قابل‌نوشتن فقط برای `www-data`؛ همیشه خارج از `public/`
قاعده طلایی: اگر فایل در زمان اجرا نوشته نمی‌شود، هرگز قابل‌نوشتن نگذارید. `www-data` نباید مالک کد باشد؛ چون در صورت RCE مهاجم نمی‌تواند کد را بازنویسی کند و دامنه حمله فقط به Runtime محدود می‌ماند.

جدول مرجع مجوزها:

| مسیر | مالک | مجوز | قابل‌نوشتن در اجرا؟ |
|---|---|---|---|
| src/، public/، tests/ | deploy:deploy | 755 / 644 | خیر |
| config/*.php | deploy:deploy | 644 | خیر |
| config/secrets/* ، .env | deploy:deploy | 600 | خیر |
| bin/php ، scripts/*.sh | deploy:deploy | 755 | خیر |
| storage/ ، data/ | www-data:www-data | 750 / 640 | بله (فقط همین‌ها) |

## 4. تحلیل گزینه‌ها (Trade-offs)

| مدل | امنیت | پیچیدگی عملیاتی |
|---|---|---|
| همه‌چیز برای www-data قابل‌نوشتن (`chmod -R 777`) | ضعیف — RCE یعنی بازنویسی کد | ساده |
| کد فقط‌خواندنی + Runtime جداشده (این سند) | قوی — دامنه خرابی محدود | متوسط؛ Deploy باید chown تکرار کند |
| chroot / mount فقط‌خواندنی | بسیار قوی | بالا؛ بیشتر در کانتینر معنا دارد |

مقایسه با جایگزین: ACLهای فاین‌گرین (`setfacl`) انعطاف بیشتری می‌دهند ولی خوانایی و قابل‌حمل‌بودن بین سرورها را کم می‌کنند؛ مدل ساده UID/GID + chmod استاندارد روی همه توزیع‌های Unix یکسان کار می‌کند و در Audit قابل‌توضیح است.

## 5. طراحی (Design)
اسکریپت `scripts/permissions.sh` (bash، `set -euo pipefail`، متغیر `PREFIX`):
1. مالکیت `deploy` روی کل درخت
2. `chmod 755/644` استاندارد؛ `600` روی Secretها و `.env`؛ بازگرداندن 755 روی اجراپذیرها
3. `chown www-data` روی `storage/` و `data/` با مجوز 750/640
4. Verification: تلاش نوشتن در `src/` با کاربر سرویس باید شکست بخورد

## 6. پیاده‌سازی (Implementation)
`scripts/permissions.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail
PREFIX="/var/www/app"
DEPLOY_USER="${DEPLOY_USER:-deploy}"
RUN_USER="${RUN_USER:-www-data}"

# ۱) مالکیت پایه: کد متعلق به deploy است
chown -R "$DEPLOY_USER":"$DEPLOY_USER" "$PREFIX"

# ۲) مجوزهای استاندارد: پوشه 755 / فایل 644
find "$PREFIX" -type d -exec chmod 755 {} +
find "$PREFIX" -type f -exec chmod 644 {} +

# ۳) Secretها: 600 — فقط مالک؛ اجراپذیرها 755 بمانند
[ -d "$PREFIX/config/secrets" ] && find "$PREFIX/config/secrets" -type f -exec chmod 600 {} +
[ -f "$PREFIX/.env" ] && chmod 600 "$PREFIX/.env"
chmod 755 "$PREFIX/bin/php" "$PREFIX"/scripts/*.sh

# ۴) Runtime: فقط سرویس می‌نویسد
chown -R "$RUN_USER":"$RUN_USER" "$PREFIX/storage" "$PREFIX/data"
find "$PREFIX/storage" -type d -exec chmod 750 {} +
find "$PREFIX/storage" -type f -exec chmod 640 {} +
find "$PREFIX/data" -type f -exec chmod 640 {} +

# ۵) Verification: نوشتن در src و public باید برای سرویس ناممکن باشد
probe_write() { # $1=مسیر → موفق=0
    sudo -u "$RUN_USER" sh -c "echo probe > '$1/.write-probe'" 2>/dev/null
}
if probe_write "$PREFIX/src" || probe_write "$PREFIX/public"; then
    rm -f "$PREFIX/src/.write-probe" "$PREFIX/public/.write-probe"
    echo "[PERM][FAIL] src/ یا public/ قابل‌نوشتن است!"
    exit 1
fi
if ! probe_write "$PREFIX/storage"; then
    echo "[PERM][FAIL] storage/ قابل‌نوشتن نیست — سرویس کار نمی‌کند"
    exit 1
fi
rm -f "$PREFIX/storage/.write-probe"
echo "[PERM] مجوزها اعمال و تأیید شد"
```

تأیید PHP — `bin/perm-verify.php` (اجرا با bin/php):

```php
<?php
declare(strict_types=1);
// bin/perm-verify.php — بررسی مجوزها در زمان Deploy
$secret = __DIR__ . '/../config/secrets/app.key';
if (file_exists($secret) && (fileperms($secret) & 0777) !== 0600) {
    fwrite(STDERR, "[FAIL] Secret باید 600 باشد\n");
    exit(1);
}
foreach ([__DIR__ . '/../src', __DIR__ . '/../public'] as $ro) {
    if (!is_readable($ro) || is_writable($ro)) {
        fwrite(STDERR, "[FAIL] src/public باید فقط‌خواندنی باشند: {$ro}\n");
        exit(1);
    }
}
if (!is_writable(__DIR__ . '/../storage')) { fwrite(STDERR, "[FAIL] storage قابل‌نوشتن نیست\n"); exit(1); }
echo "[PERM] PHP verification OK\n";
exit(0);
```

سد nginx روی Runtime (سند D-24):

```nginx
location ~* ^/storage/ { deny all; }   # هیچ فایل runtime اجرا یا خوانده نشود
```

## 7. مثال استفاده (Usage)

```bash
sudo bash scripts/permissions.sh
# خروجی انتظاری: [PERM] مجوزها اعمال و تأیید شد
bin/php bin/perm-verify.php
# خروجی انتظاری: [PERM] PHP verification OK
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- ترتیب گام‌ها مهم است؛ گام ۳ مجوز اجرایی bin/php را پس از 644 عمومی اصلاح می‌کند
- در توزیع‌های بدون sudo، `sudo -u` را با `setpriv` یا `su -s` جایگزین کنید
- SELinux/AppArmor ممکن است context اضافی بخواهند؛ مدل مجوز فقط روی Unix معنا دارد
- این اسکریپت باید پس از هر Deploy دوباره اجرا شود (مالکیت جدید نسخه)

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Secret 600؛ src و public غیرقابل‌نوشتن؛ بدون اجرا با root)
- [ ] Verification خودکار شکست Deploy را با کد خروج غیرصفر گزارش می‌کند

## 10. منابع و ارجاعات (References)
- php.net/manual/en/function.fileperms.php
- php.net/manual/en/function.is-writable.php
- nginx.org/en/docs/http/ngx_http_core_module.html
- مخزن: سندهای D-20 و D-24
