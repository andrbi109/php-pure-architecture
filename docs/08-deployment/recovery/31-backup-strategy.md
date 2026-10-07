# D-31 — Backup Strategy

## 1. هدف (Purpose)
داشتن چرخه پشتیبان‌گیری خودکار، رمزنگاری‌شده و دارای سیاست نگهداشت (Retention) برای دیتابیس و فایل‌ها، به‌گونه‌ای که در حادثه بتوان با RPO مشخص (هدف: حداکثر ۲۴ ساعت، ایده‌آل ۱۵ دقیقه با بکاپ افزاینده) بازگشت.

## 2. پیش‌نیازها (Prerequisites)
- MariaDB/MySQL روی سرور با کاربر مخصوص بکاپ (حداقل دسترسی SELECT/LOCK).
- مسیر `/var/backups/app` با مجوز محدود (فقط کاربر بکاپ).
- کلید بکاپ ۳۲ بایتی باینری در `/etc/app/backup.key` (خارج از مسیر بکاپ!).
- اسکلت `scaffolds/crypto.php` — کلاس `Pure\Security\Crypto` (sodium، سازنده کلید ۳۲ بایتی، `encrypt/decrypt`).
- ابزار bash: `mariadb-dump`, `tar`, `rsync`, `find`.

## 3. مفهوم (Concept)
سه لایه:
1. **دیتابیس**: dump سازگار (`--single-transaction`) — بدون قفل طولانی.
2. **فایل‌ها**: کد و پیکربندی نسخه فعال (بدون اسرار) در tar.gz.
3. **رمزنگاری**: بسته واحد با `Pure\Security\Crypto::encrypt` رمز می‌شود؛ آرشیو خام هرگز روی دیسک نمی‌ماند.

Retention سه‌سطحی (روزانه/هفتگی/ماهانه) + برداشت خارج‌ازمحل (Offsite) با rsync؛ اصل 3-2-1: سه نسخه، دو نوع رسانه، یک نسخه خارج از محل.

## 4. تحلیل گزینه‌ها (Trade-offs)
| روش | RPO | پیچیدگی | مصرف فضا | مناسب |
|---|---|---|---|---|
| dump کامل روزانه (این سند) | ≤۲۴ ساعت | کم | متوسط | شروع استاندارد |
| dump کامل + بکاپ افزاینده (binlog) | ≤۱۵ دقیقه | متوسط | کم | ترافیک/دیتای حساس |
| Snapshot دیسک | ≤۱ ساعت | کم | زیاد | زیرساخت مجازی |
| کپی دستی آد‌هوک | نامعلوم | کم | متوسط | نامناسب |

مقایسه با جایگزین: binlog افزاینده RPO بهتری می‌دهد اما مدیریت چرخش و Restore نقطه‌زمانی را اضافه می‌کند؛ برای شروع، کاملِ روزانه + رمزنگاری قابل‌دفاع‌ترین ساده‌ترین گزینه است.

## 5. طراحی (Design)
- `scripts/backup.sh`: ترتیب — dump DB → tar فایل‌ها → بسته واحد → رمزنگاری با `bin/php scripts/encrypt-backup.php` → حذف آرشیو خام → Retention → Offsite.
- `scripts/encrypt-backup.php` و `scripts/decrypt-backup.php`: پوسته‌ی خالص PHP روی `Pure\Security\Crypto`؛ کلید از `BACKUP_KEY_FILE`.
- کران شبانه ساعت ۲:۰۰؛ لاگ در `/var/log/app-backup.log`.
- هر بکاپ باید monthly یک‌بار در Staging Restore و با Smoke آزموده شود (سند D-32).

## 6. پیاده‌سازی (Implementation)
### 6.1 scripts/encrypt-backup.php
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/crypto.php';
use Pure\Security\Crypto;

$src = $argv[1] ?? ''; $dst = $argv[2] ?? '';
if ($src === '' || $dst === '' || !is_file($src)) {
    fwrite(STDERR, "استفاده: encrypt-backup.php <bundle.tar.gz> <out.enc>\n");
    exit(2);
}
$keyFile = getenv('BACKUP_KEY_FILE') ?: '/etc/app/backup.key';
$key = @file_get_contents($keyFile);
if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
    fwrite(STDERR, "کلید نامعتبر: {$keyFile} (باید ۳۲ بایت باینری باشد)\n");
    exit(1);
}
$crypto = new Crypto($key);
$blob = $crypto->encrypt((string) file_get_contents($src));   // base64(nonce+ciphertext)
file_put_contents($dst, $blob, LOCK_EX);
echo "ENCRYPTED: {$dst}\n";
```

### 6.2 scripts/backup.sh
```bash
#!/usr/bin/env bash
set -euo pipefail
STAMP="$(date -u +%Y%m%d-%H%M%S)"
DIR=/var/backups/app
APP=/var/www/app/current
mkdir -p "$DIR/daily" "$DIR/weekly" "$DIR/monthly" "$DIR/work-$STAMP"
WORK="$DIR/work-$STAMP"

# ۱) دیتابیس — سازگار با تراکنش‌ها
mariadb-dump --single-transaction --routines \
  -h "${DB_HOST:-127.0.0.1}" -u "${DB_USER:-backup}" -p"${DB_PASS:?}" \
  "${DB_NAME:?appdb}" > "$WORK/db.sql"

# ۲) فایل‌های کد و پیکربندی نسخه فعال (بدون .env و کلیدها)
tar -czf "$WORK/files.tar.gz" -C "$APP" src config public scripts scaffolds bin tests

# ۳) بسته واحد → رمزنگاری → حذف نسخه خام
tar -czf "$DIR/.tmp-$STAMP.tar.gz" -C "$WORK" db.sql files.tar.gz
rm -rf "$WORK"
BACKUP_KEY_FILE=/etc/app/backup.key \
  bin/php "$APP/scripts/encrypt-backup.php" "$DIR/.tmp-$STAMP.tar.gz" "$DIR/daily/app-$STAMP.enc"
rm -f "$DIR/.tmp-$STAMP.tar.gz"

# ۴) Retention سه‌سطحی
[ "$(date -u +%u)" = "7" ]  && cp "$DIR/daily/app-$STAMP.enc" "$DIR/weekly/"   || true
[ "$(date -u +%d)" = "01" ] && cp "$DIR/daily/app-$STAMP.enc" "$DIR/monthly/"  || true
find "$DIR/daily"   -name 'app-*.enc' -mtime +7   -delete
find "$DIR/weekly"  -name 'app-*.enc' -mtime +28  -delete
find "$DIR/monthly" -name 'app-*.enc' -mtime +365 -delete

# ۵) برداشت خارج‌ازمحل
[ -n "${OFFSITE_HOST:-}" ] && rsync -az --delete "$DIR/daily/" "$OFFSITE_HOST:$OFFSITE_PATH/daily/" || true
echo "BACKUP OK: $DIR/daily/app-$STAMP.enc"
```

### 6.3 کران
```bash
0 2 * * * cd /var/www/app/current && ./scripts/backup.sh >> /var/log/app-backup.log 2>&1
```

## 7. مثال استفاده (Usage)
```bash
BACKUP_KEY_FILE=/etc/app/backup.key ./scripts/backup.sh
# خروجی انتظاری:
#   ENCRYPTED: /var/backups/app/daily/app-20250101-020000.enc
#   BACKUP OK: /var/backups/app/daily/app-20250101-020000.enc
ls -lh /var/backups/app/daily/ | tail -3
```
خروجی انتظاری: فقط فایل‌های `.enc` در دایرکتوری‌ها؛ هیچ `.tar.gz` یا `.sql` باقی نمانده باشد؛ کد خروج ۰.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `Crypto::encrypt` رشته‌ای است: کل آرشیو در حافظه می‌آید؛ برای بسته‌های >۵۰۰MB تقسیم یا استریم کنید.
- کلید بکاپ هرگز کنار بکاپ ذخیره نشود؛ گم‌شدن کلید یعنی بازگشت‌ناپذیری کامل.
- `mariadb-dump` حجم و قفل کوتاه دارد؛ برای دیتابیس‌های خیلی بزرگ از ابزار dump موازی استفاده کنید.
- Offsite باید کلید را هم (در مکان جدا) داشته باشد؛ وگرنه بکاپ دوردست بی‌فایده است.
- Retention قانونِ قانونی سازمان (مثلاً نگهداشت مالی) را بازنویسی نکند — هم‌تراز شوید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (کلید خارج از مسیر بکاپ، آرشیو خام حذف می‌شود)
- [ ] Retention روزانه/هفتگی/ماهانه فعال و آزموده است
- [ ] یک Restore آزمایشی ماهانه در Staging موفق بوده است

## 10. منابع و ارجاعات (References)
- php.net — Sodium (secretbox و کلیدها): https://www.php.net/manual/en/book.sodium.php
- php.net — file_get_contents / file_put_contents: https://www.php.net/manual/en/function.file-put-contents.php
- nginx.org — برای سرو وب‌سرور؛ مرجع دیپلوی: https://nginx.org/en/docs/
