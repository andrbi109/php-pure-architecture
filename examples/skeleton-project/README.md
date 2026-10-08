# Pure Skeleton — پروژه‌ی نمونه‌ی PHP خالص

اسکلت آماده‌ی شروع: Front Controller + Router دستی + Autoloader دستی + Repository با PDO + Mini Test Runner.

## اجرا
```bash
# (داخل sandbox مخزن مهارت) PHP استاتیک:
bash scripts/setup-php-env.sh          # یک بار — bin/php می‌سازد

# اسکلت (از ریشه‌ی مخزن):
cd examples/skeleton-project
../..../bin/php -S 127.0.0.1:8000 -t public     # یا: bash scripts/serve.sh
curl -sS http://127.0.0.1:8000/
curl -sS http://127.0.0.1:8000/users

## تست
bin/php scripts/test-runner.php          # کشف tests/*Test.php و اجرای متدهای test*
```

## ساختار
```
public/index.php     Front Controller
src/autoload.php     Autoloader دستی (App\ + Pure\)
src/App/             Controller/Model/Repository/View (معماری MVC خالص)
src/Pure/            scaffoldهای کپی‌شده از مخزن مهارت
config/config.php    پیکربندی
tests/               SmokeTest + Unit/UserRepositoryTest (SQLite in-memory)
data/ storage/ var/  دیتابیس/فایل‌ها/لاگ — خارج از webroot
```

## یادداشت‌های sandbox
- اگر `pdo_sqlite` در بیلد استاتیک غایب است، صفحه‌ی /users با پیام شفاف دمو را نشان می‌دهد؛ برای DB واقعی: `bash scripts/setup-mariadb.sh` + `bash scripts/mariadb-start.sh` (سند محیط، گام ۲).
- همه‌ی خروجی‌های HTML با `e()` (htmlspecialchars ENT_QUOTES, 'UTF-8') امن شده‌اند.
