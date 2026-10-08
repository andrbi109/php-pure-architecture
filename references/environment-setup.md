# خلاصه‌ی راه‌اندازی محیط (Environment Setup — Quick Reference)

نسخه‌ی فشرده‌ی `docs/00-overview/environment-setup.md` برای استفاده در نشست: گام‌های اصلی با فرمان‌های آماده از `scripts/`. بدون root، بدون Composer — همه‌چیز زیر `$PROJECT_ROOT` و با `bin/php`.

## گام‌های ۱ تا ۴ — مسیر اصلی (هر پروژه)

| گام | فرمان | چه می‌کند |
|---|---|---|
| ۱ — PHP استاتیک | `bash scripts/setup-php-env.sh` (یا: `<ver> cli`) | کشف آخرین نسخه‌ی `gnu-bulk` → دانلود tarball در /tmp → `bin/php` (install -m 0755) → تأیید |
| ۲ — MariaDB (اختیاری) | `bash scripts/setup-mariadb.sh` (یا: `<ver>`) | tarball کاربر-فضا در `opt/mariadb` + datadir ماندگار `opt/mariadb-data` + حساب socket auth بدون رمز |
| ۳ — داربست پروژه | `bin/php scripts/bootstrap-project.php --target=../my-app --arch=mvc --name=MyApp` | ساخت `public/ src/ tests/ scripts/ data/` با autoloader دستی، Front Controller و تست نمونه (یا کپی `examples/skeleton-project`) |
| ۴ — استارت + تأیید | `bash scripts/mariadb-start.sh` و `bash scripts/serve.sh` | سرور MariaDB روی **پورت 13306** (socket در `opt/mariadb/mysql.sock`) و سرور توسعه روی **127.0.0.1:8000** (`bin/php -S … -t public`) |

تأیید گام ۴ (در هر نشست):

| فرمان | انتظار |
|---|---|
| `bin/php -v` | PHP ≥ 8.2 (cli) |
| `bin/php scripts/verify-php-env.php` | خروجی JSON سبز: نسخه + اکستنشن‌های مورد انتظار |
| `bin/php scripts/test-runner.php` | همه‌ی تست‌ها سبز (Mini Test Runner — ADR-0009) |
| `curl -sS http://127.0.0.1:8000/` | پاسخ Front Controller |
| `opt/mariadb/bin/mariadb -S opt/mariadb/mysql.sock -u "$(id -un)" -e 'SELECT VERSION();'` | نسخه MariaDB (اگر گام ۲) |

## گام ۶ — سرور واقعی: nginx + PHP-FPM (production-like و benchmark)

`php -S` تک‌نخی است (ADR-0010)؛ برای concurrency، TLS، HTTP/2 و benchmark:

```bash
bash scripts/setup-php-env.sh <ver> fpm      # بیلد fpm: php + php-fpm
# بیلد nginx از سورس در opt/nginx (gcc موجود است)
bash scripts/web-start.sh 8080               # استارت FPM (unix socket) + nginx
bash scripts/web-stop.sh                     # توقف تمیز
curl -s http://127.0.0.1:8080/ & curl -s http://127.0.0.1:8080/ & wait   # تست هم‌زمانی
```

- benchmark فقط روی این پشته و فقط **مقایسه‌ی نسبی** معتبر است: `opt/wrk/wrk -t2 -c50 -d10s --latency http://127.0.0.1:8080/`.
- warmup ۱۰-۲۰ درخواست اول discard؛ OPcache در CLI فقط با `-d opcache.enable_cli=1`.

## گام ۸ — اشتراک زنده و بازبینی بصری

```bash
bash scripts/tunnel.sh 8000        # cloudflared → استخراج URL از لاگ + چک reachability
bash scripts/tunnel.sh stop        # بستن تونل در پایان کار (اجباری)
bash scripts/screenshot.sh http://127.0.0.1:8000 /tmp/page.png --full   # agent-browser
```

- cloudflared: برای کاربر (~۴۰MB، URL موقت `*.trycloudflare.com`، بدون auth).
- agent-browser: برای ایجنت (open/click/fill/snapshot/close — مستقیم روی localhost، بدون تونل).
- VSCode tunnel: فقط وقتی editor کامل لازم است (~۲۰۰MB).

## یادآوری ماندگاری پردازش‌ها (مهم‌ترین تله‌ی sandbox)

- فایل‌های `$PROJECT_ROOT` ماندگارند؛ **پردازش‌ها ephemeral** — MariaDB، `php -S`، php-fpm، nginx و cloudflared در **هر نشست** دوباره استارت می‌شوند.
- پس از ریست کامل sandbox: زنجیره‌ی گام ۱ → ۲ → ۳ → ۴ را تکرار کنید (`setup-php-env.sh` → `setup-mariadb.sh` → bootstrap → `mariadb-start.sh` + `serve.sh`).
- اگر فقط پردازش‌ها قطع شده‌اند: گام ۴ (+ `web-start.sh` و `tunnel.sh` در صورت استفاده).
- datadir ماندگار است؛ داده‌ی MariaDB بین نشست‌ها حفظ می‌شود، پروسه‌ی سرور نه.

## تله‌های رایج

- `php` روی PATH نیست — همیشه `bin/php` با مسیر مطلق.
- بیلد استاتیک `sqlite3` دارد ولی `pdo_sqlite` ندارد — برای SQLite از `new SQLite3(...)` (ADR-0005).
- Composer/systemd/apt/Docker در دسترس نیستند — به‌جایش اسکریپت‌های همین مخزن.
- URL تونل موقت و random است — لینک‌های قدیمی را به‌کار نبرید.

## ارجاع کامل

- سند مرجع با جزئیات گام ۵ (بیلد php-src از سورس) و گام ۷ (benchmark): `docs/00-overview/environment-setup.md`.
- قواعد الزام‌آور محیط: `RULES.json` (بخش `sandbox`) و `AGENTS.md` §5.
- تصمیم‌های مرتبط: ADR-0002 (باینری استاتیک)، ADR-0005 (دیتابیس)، ADR-0010 (سرورها)، ADR-0011 (تونل).
