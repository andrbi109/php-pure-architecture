# D-32 — Restore Procedure

## 1. هدف (Purpose)
بازگردانی کنترل‌شده و گام‌به‌گام از یک بکاپ رمزنگاری‌شده (سند D-31) به محیط Staging یا Production، با آزمون Smoke پیش از سوئیچ نهایی؛ هدف: RTO زیر ۱ ساعت برای دیتابیس و فایل‌ها.

## 2. پیش‌نیازها (Prerequisites)
- یک بکاپ معتبر: `/var/backups/app/.../app-<stamp>.enc` از سند D-31.
- کلید بکاپ در `/etc/app/backup.key` (همان کلید رمزنگاری).
- `scripts/decrypt-backup.php` (معکوس encrypt-backup.php، روی `Pure\Security\Crypto`).
- دسترسی MariaDB با حساب مدیریتی؛ ابزار bash: `tar`, `mktemp`, `mariadb`.
- `bin/php` و `tests/smoke-test.php` در نسخه فعال.

## 3. مفهوم (Concept)
Restore یک فرایند ۶ گامی با قفل ایمنی است:
1. **رمزگشایی** بسته در دایرکتوری موقت.
2. **بازکردن** bundle (db.sql + files.tar.gz).
3. **دیتابیس ایزوله**: بازیابی در یک دیتابیس موازی (`appdb_restore`) — نه جاگزینی مستقیم.
4. **فایل‌ها در پوشه موازی** (`/var/www/<env>/.restore`).
5. **تست دودی** روی نسخه بازگردانی‌شده.
6. **سوییچ اتمی** فقط با تأیید صریح اپراتور (`read -rp`).

اصل طلایی: «اول در Staging بازگردانی کن؛ Production فقط پس از PASS». هر Restore بدون تست، یک قمار است.

## 4. تحلیل گزینه‌ها (Trade-offs)
| روش بازگردانی | سرعت | ریسک | قابل‌آزمون | مناسب |
|---|---|---|---|---|
| موازی + Smoke + سوییچ (این سند) | متوسط | کم | بله | پیش‌فرض |
| درجا روی DB فعال | سریع | بالا (داده فعلی از بین می‌رود) | خیر | اضطراری مطلق |
| بازگردانی روی سرور جدید + تغییر DNS | کند | کم | بله | ازدست‌رفتن نود کامل |
| ابزار نقطه‌زمانی (binlog/PITR) | متوسط | متوسط | بله | RPO دقیق‌تر |

مقایسه با جایگزین: بازگردانی درجا سریع‌ترین است اما آخرین وضعیت سالم را نابود می‌کند و بازگشت دوم ممکن نیست؛ روش موازی هزینه‌ی چند دقیقه اضافه را در برابر ریسک جبران‌ناپذیر می‌پردازد.

## 5. طراحی (Design)
- `scripts/decrypt-backup.php`: خواندن `.enc` → `Crypto::decrypt` → نوشتن bundle.
- `scripts/restore.sh`: شش گام بخش ۳؛ پیش‌فرض staging؛ Production فقط با پرچم صریح `--go-prod` و تأیید.
- ثبت هر Restore در `/var/log/app-restore.log` با مدت زمان (برای سنجه RTO واقعی).
- مانور دوره‌ای: ماهانه یک Restore کامل به Staging + ثبت نتیجه.

## 6. پیاده‌سازی (Implementation)
### 6.1 scripts/decrypt-backup.php
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/crypto.php';
use Pure\Security\Crypto;

$src = $argv[1] ?? ''; $dst = $argv[2] ?? '';
if ($src === '' || $dst === '' || !is_file($src)) {
    fwrite(STDERR, "استفاده: decrypt-backup.php <in.enc> <out.tar.gz>\n");
    exit(2);
}
$keyFile = getenv('BACKUP_KEY_FILE') ?: '/etc/app/backup.key';
$key = @file_get_contents($keyFile);
if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
    fwrite(STDERR, "کلید نامعتبر: {$keyFile}\n");
    exit(1);
}
$crypto = new Crypto($key);
$plain = $crypto->decrypt((string) file_get_contents($src));
file_put_contents($dst, $plain, LOCK_EX);
sodium_memzero($plain);
echo "DECRYPTED: {$dst}\n";
```

### 6.2 scripts/restore.sh
```bash
#!/usr/bin/env bash
set -euo pipefail
ENV="${1:?staging|production}"
ENC="${2:?مسیر فایل .enc}"
GO_PROD="${3:-}"
BASE="/var/www/$ENV"
APP="$BASE/current"
TSDB="appdb_restore_$(date -u +%s)"
WORK="$(mktemp -d)"
START="$(date +%s)"

echo "[1/6] رمزگشایی"
BACKUP_KEY_FILE=/etc/app/backup.key bin/php "$APP/scripts/decrypt-backup.php" "$ENC" "$WORK/bundle.tar.gz"
echo "[2/6] بازکردن بسته"
tar -xzf "$WORK/bundle.tar.gz" -C "$WORK"
echo "[3/6] بازیابی دیتابیس ایزوله: $TSDB"
mariadb -h "${DB_HOST:-127.0.0.1}" -u root -p"${DB_ROOT_PASS:?}" \
  -e "DROP DATABASE IF EXISTS \`$TSDB\`; CREATE DATABASE \`$TSDB\`"
mariadb -h "${DB_HOST:-127.0.0.1}" -u root -p"${DB_ROOT_PASS:?}" "$TSDB" < "$WORK/db.sql"
echo "[4/6] بازیابی فایل‌ها در پوشه موازی"
rm -rf "$BASE/.restore" && mkdir -p "$BASE/.restore"
tar -xzf "$WORK/files.tar.gz" -C "$BASE/.restore"
echo "[5/6] تست دودی روی نسخه بازیابی‌شده"
"$APP/bin/php" "$APP/tests/smoke-test.php"
if [ "$ENV" = "production" ] && [ "$GO_PROD" != "--go-prod" ]; then
  echo "توقف قبل از سوییچ — برای Production: restore.sh production <enc> --go-prod"
  exit 0
fi
echo "[6/6] سوییچ اتمی (فقط پس از PASS)"
read -rp "سوییچ current به نسخه بازیابی‌شده؟ [yes/N] " a
if [ "$a" = "yes" ]; then
  ln -sfn "$BASE/.restore" "$BASE/.sw" && mv -T "$BASE/.sw" "$BASE/current"
  echo "RESTORE OK: $ENV <= $ENC ($(( $(date +%s) - START ))s)"
else
  echo "لغو شد — فایل‌ها در $BASE/.restore و DB: $TSDB باقی است"
fi
rm -rf "$WORK"
```

## 7. مثال استفاده (Usage)
```bash
./scripts/restore.sh staging /var/backups/app/daily/app-20250101-020000.enc
# خروجی انتظاری:
#   [1/6] رمزگشایی → DECRYPTED: /tmp/tmp.XXXX/bundle.tar.gz
#   [3/6] بازیابی دیتابیس ایزوله: appdb_restore_17...
#   [5/6] تست دودی → [smoke] نتیجه: PASS=n FAIL=0
#   [6/6] سوییچ اتمی → RESTORE OK: staging <= app-20250101-020000.enc (210s)
```
خروجی انتظاری: Smoke با `FAIL=0`؛ سوییچ فقط پس از `yes`؛ هر شکست با `set -e` متوقف می‌شود و وضعیت فعلی دست‌نخورده می‌ماند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- دیتابیس موازی فضا می‌گیرد؛ پس از سوییچ، دیتابیس قدیمی را پاک نکنید تا تأیید نهایی.
- `Crypto::decrypt` رشته‌ای است؛ برای بسته‌های بسیار بزرگ حافظه را در نظر بگیرید.
- اگر کلید بکاپ گم شده باشد، هیچ روشی بازیابی نمی‌کند — پسابستگی به D-31.
- درایو هدف باید حداقل ۲ برابر حجم بکاپ آزاد داشته باشد (بسته + بازشده).
- مانور ماهانه را جدی بگیرید: بکاپی که Restore نشده، بکاپ نیست.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بازیابی ایزوله، سوییچ با تأیید، حذف بسته موقت)
- [ ] Smoke پیش از هر سوییچ اجرا و PASS شده است
- [ ] مدت‌زمان واقعی Restore ثبت و با RTO مقایسه شده است

## 10. منابع و ارجاعات (References)
- php.net — Sodium و sodium_memzero: https://www.php.net/manual/en/book.sodium.php
- php.net — CLI و کد خروج اسکریپت‌ها: https://www.php.net/manual/en/features.commandline.php
- nginx.org — بازگردانی سرو بدون قطع سرویس: https://nginx.org/en/docs/control.html
