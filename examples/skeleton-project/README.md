# Pure Skeleton — پروژه‌ی نمونه‌ی PHP خالص

اسکلت آماده‌ی شروع: Front Controller + Router دستی + Autoloader دستی + Repository با PDO + Mini Test Runner.
سازنده: **Andrbi109** — [github.com/Andrbi109](https://github.com/Andrbi109) | بخشی از مهارت `php-pure-architecture` v1.3.0.

## اجرا
```bash
# (داخل sandbox مخزن مهارت) PHP استاتیک:
bash scripts/setup-php-env.sh          # یک بار — bin/php می‌سازد

# اسکلت (از ریشه‌ی مخزن):
cd examples/skeleton-project
../..../bin/php -S 127.0.0.1:8000 -t public     # یا: bash scripts/serve.sh (APP_DEBUG=1 خودکار)
curl -sS http://127.0.0.1:8000/
curl -sS http://127.0.0.1:8000/users

## تست
bin/php scripts/test-runner.php          # کشف بازگشتی tests/*Test.php و اجرای متدهای test*
bash ../../tests/integration-test.sh     # درگاه ۷: مسیر write با MariaDB واقعی (سطح مخزن)
```

## ساختار
```
public/index.php     Front Controller (404/405 از pipeline — رفع N4؛ APP_DEBUG از env — رفع N8)
src/autoload.php     Autoloader دستی (App\ + Pure\)
src/App/             Controller/Model/Repository/View (معماری MVC خالص)
src/Pure/            scaffoldهای کپی‌شده از مخزن مهارت (هم‌منبع با scaffolds — درگاه ۶ md5 چک می‌کند)
                     شامل Db/PDOFactory.php (رفع N2)
src/db-connection.php اتصال دیتابیس: کشف socket با کاندیدهای درست + MARIADB_SOCK (رفع M1)
.env.example         قرارداد متغیرهای محیطی (فاز ۳ نقد v1.2.0)
config/config.php    پیکربندی
tests/               SmokeTest + Unit/UserRepositoryTest (SQLite in-memory)
data/ storage/ var/  دیتابیس/فایل‌ها/لاگ — خارج از webroot
```

## پیکربندی محیط (رفع M1 — v1.3.0)
- اتصال دیتابیس در `src/db-connection.php` متمرکز است؛ socket MariaDB به این ترتیب کشف می‌شود:
  (۱) `MARIADB_SOCK` از محیط (قرارداد در `.env.example`)، (۲) `repo-root/opt/mariadb/mysql.sock` (چیدمان پیش‌فرض مخزن)، (۳) یک سطح بالاتر، (۴) چیدمان legacy داخل خود اسکلت.
- در v1.2.0 مسیر با یک «..» کم محاسبه می‌شد (`src/../opt` = skeleton-project/opt) و فقط با symlink نامرئی کار می‌کرد — یافته‌ی M1؛ اکنون درگاه ۷ سناریوی «wiring» را با همین فایل واقعی اجرا می‌کند.
- برای سفارشی‌سازی: `cp .env.example .env` و مقدارها را تنظیم کن؛ اسکلت با `getenv()` مستقیم می‌خواند (صفر وابستگی، بدون پارسر خارجی).

## یادداشت‌های sandbox
- اگر `pdo_sqlite` در بیلد استاتیک غایب است، صفحه‌ی /users با پیام شفاف دمو را نشان می‌دهد؛ برای DB واقعی: `bash scripts/setup-mariadb.sh` + `bash scripts/mariadb-start.sh` (provisioning idempotent کاربر/db — رفع N6) و بررسی socket با `file_exists` (رفع N1: Unix socket فایل معمولی نیست).
- همه‌ی خروجی‌های HTML با `e()` (htmlspecialchars ENT_QUOTES, 'UTF-8') امن شده‌اند.
- پیش‌فرض امن خطا (رفع N8): بدون `APP_DEBUG`، پاسخ 500 عمومی («internal error, id») است و جزئیات فقط در `var/log/error.log`.
- امنیت: `X-Powered-By` حذف می‌شود (رفع N5)؛ provider CSRF با generate-on-first-request (رفع N9).
