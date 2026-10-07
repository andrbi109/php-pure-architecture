# D-13 — Migration در Deploy

## 1. هدف (Purpose)
تضمین اجرای خودکار و امن Migrationهای پایگاه‌داده **پیش از تعویض نسخه (Switch)** به‌گونه‌ای که نسخه جدید کد با اسکیمای جدید کار کند و نسخه قدیم کد نیز در طول ترنزیشن با اسکیمای جدید سالم بماند (Backward Compatibility).

## 2. پیش‌نیازها (Prerequisites)
- مطالعه `scaffolds/migrator.php` و آشنایی با `Pure\Db\Migrator`
- قفل توزیع‌شده با `scaffolds/mutex.php` (`Pure\Infra\FileMutex`)
- Backup معتبر پیش از Migration (سند D-14)
- اجرای PHP از مسیر `bin/php` (ADR-0002) و رعایت ADR-0005 (SQLite3/PDO)

## 3. مفهوم (Concept)
در Deploy بدون Downtime ترتیب گام‌ها باید «Migration قبل از Switch» باشد: ابتدا اسکیما با قواعد Expand/Contract به‌روز می‌شود، سپس کد جدید Switch می‌شود. چون Migrationها Backward Compatible هستند، نسخه قدیم کد در فاز Expand با اسکیمای جدید همچنان کار می‌کند.

جدول قواعد Expand/Contract:

| فاز | عملیات مجاز | عملیات ممنوع | نمونه |
|---|---|---|---|
| Expand | ADD COLUMN nullable، CREATE TABLE، ADD INDEX | DROP، RENAME، تغییر TYPE | `ALTER TABLE users ADD COLUMN phone TEXT NULL` |
| Deploy کد | نوشتن در ستون جدید با مقدار پیش‌فرض | خواندن اجباری ستون جدید بدون fallback | کد دو نسخه‌ای |
| Backfill | پر کردن ستون جدید به‌صورت دسته‌ای | بک‌فیل داخل Migration اصلی | UPDATE دسته‌ای خارج از Deploy |
| Contract | DROP COLUMN قدیمی، DROP INDEX | اجرا پیش از حذف کامل کد وابسته | `ALTER TABLE users DROP COLUMN legacy` |

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | Downtime |
|---|---|---|---|
| Migration قبل از Switch (این سند) | بدون قطع سرویس، Rollback امن | نیازمند دو فاز Contract | صفر |
| Migration هم‌زمان با Switch | ساده‌ترین | کد قدیم با اسکیمای جدید می‌شکند | بالا |
| Maintenance Mode + Migration یک‌فازی | ساده | توقف کامل سرویس | دقیقه‌ها |

مقایسه با جایگزین: ابزارهای خارجی (Doctrine/Liquibase) مدیریت نسخه اسکیما را متمرکز می‌کنند اما وابستگی Composer ایجاد می‌کنند؛ `Pure\Db\Migrator` همان سه تضمین (ثبت نسخه در جدول migrations، ترتیب اجرا، idempotency) را بدون وابستگی فراهم می‌کند.

## 5. طراحی (Design)
گام‌های Deploy:
1. آماده‌سازی نسخه جدید در `releases/`
2. اجرای `bin/php bin/migrate.php` (فاز Expand) — پیش از هر Switch
3. Smoke سریع روی نسخه فعلی (باید با اسکیمای جدید کار کند)
4. Switch symlink و Reload (سند D-15)
5. Contract فقط پس از پایداری نسخه جدید (Release بعدی)

قفل `FileMutex` جلوی اجرای موازی دو Deploy روی یک پایگاه‌داده را می‌گیرد و شکست Migration با `set -e` هرگز به Switch نمی‌رسد.

## 6. پیاده‌سازی (Implementation)
`bin/migrate.php`:

```php
<?php
declare(strict_types=1);
// bin/migrate.php — اجرای Migration قبل از Switch (فاز Expand)
require __DIR__ . '/../src/autoload.php';

use Pure\Db\Migrator;
use Pure\Infra\FileMutex;

$mutex = new FileMutex(sys_get_temp_dir() . '/deploy-migrate.lock', 120);
if (!$mutex->acquire()) {
    fwrite(STDERR, "[MIGRATE] Deploy دیگری در حال اجراست\n");
    exit(1);
}
try {
    $migrator = new Migrator(
        'sqlite:' . __DIR__ . '/../data/app.sqlite',
        __DIR__ . '/../migrations'
    );
    foreach ($migrator->migrate() as $m) {   // اجرای ترتیبی + ثبت در جدول migrations
        echo "[OK] {$m}\n";
    }
    echo "[MIGRATE] اسکیما آماده Switch است\n";
} catch (Throwable $e) {
    fwrite(STDERR, '[FAIL] ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    $mutex->release();
}
exit(0);
```

نمونه Migration سازگار با عقب — `migrations/20240601_0100_expand_users_phone.php`:

```php
<?php
declare(strict_types=1);
return new class {
    public function up(\PDO $pdo): void {
        // Expand: فقط افزودن ستون nullable — با نسخه قدیم کد سازگار می‌ماند
        $pdo->exec("ALTER TABLE users ADD COLUMN phone TEXT NULL DEFAULT NULL");
    }
    public function down(\PDO $pdo): void {
        $pdo->exec("ALTER TABLE users DROP COLUMN phone"); // فقط در فاز Contract
    }
};
```

اسکریپت Deploy با گام Migration — `scripts/deploy-migrate.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail
PREFIX="/var/www/app"
echo "[1/4] Migration (Expand) قبل از Switch"
"$PREFIX/bin/php" "$PREFIX/current/bin/migrate.php"
echo "[2/4] Smoke روی نسخه فعلی (سازگاری با اسکیمای جدید)"
"$PREFIX/bin/php" "$PREFIX/current/tests/smoke-test.php"
echo "[3/4] Switch نسخه"
ln -sfn "$PREFIX/releases/$(cat "$PREFIX/current/.release-name")" "$PREFIX/current.ready"
mv -Tf "$PREFIX/current.ready" "$PREFIX/current"
echo "[4/4] Reload وب‌سرور"
"$PREFIX/scripts/web-stop.sh" && "$PREFIX/scripts/web-start.sh"
echo "[DEPLOY] کامل شد"
```

## 7. مثال استفاده (Usage)

```bash
bin/php bin/migrate.php
# خروجی انتظاری:
# [OK] 20240601_0100_expand_users_phone
# [MIGRATE] اسکیما آماده Switch است

bin/php bin/migrate.php   # اجرای مجدد — idempotent
# خروجی انتظاری: [MIGRATE] اسکیما آماده Switch است
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- DROP/RENAME در فاز Expand ممنوع است؛ به Release بعدی موکول شود
- SQLite ALTER TABLE محدودیت دارد (بدون DROP COLUMN در نسخه‌های قدیم)؛ روی MariaDB ابتدا `scripts/mariadb-start.sh`
- Backfill سنگین باید دسته‌ای و خارج از پنجره Deploy اجرا شود
- شکست Migration به معنای توقف کامل Deploy است؛ هرگز با `|| true` پوشش داده نشود

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (قفل Mutex + توقف در خطا + اجرای پیش از Switch)
- [ ] همه Migrationهای جدید Backward Compatible و idempotent هستند

## 10. منابع و ارجاعات (References)
- php.net/manual/en/class.pdo.php
- php.net/manual/en/function.symlink.php
- مخزن: scaffolds/migrator.php، scaffolds/mutex.php، سند D-14 و D-15
