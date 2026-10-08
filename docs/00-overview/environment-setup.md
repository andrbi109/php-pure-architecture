# 0-2 — راه‌اندازی محیط توسعه PHP در Sandbox (بدون Root)

## 1. هدف (Purpose)
این سند «دستور کار کامل» راه‌اندازی محیط توسعه PHP خالص در sandbox لینوکسی (Debian، glibc) بدون root است: نصب PHP استاتیک، MariaDB کاربر-فضایی، داربست پروژه، سرور واقعی، benchmark و اشتراک زنده — با اسکریپت‌های آماده در `scripts/`. ایجنت‌ها باید بتوانند از صفر تا «سرور در مرورگر کاربر» را با همین سند اجرا کنند.

## 2. پیش‌نیازها (Prerequisites)
- خواندن `SKILL.md` (Step 0) و `AGENTS.md` §5 (قواعد sandbox).
- ابزارهای موجود sandbox: `gcc`، `make`، `curl`، `git`، `python3`، `tar`، `bash`.
- هیچ root/sudo/Composer/Docker/systemd/apt لازم یا مجاز نیست.

## 3. مفهوم (Concept)
sandbox سه ویژگی تعیین‌کننده دارد:
1. **بدون root**: همه‌چیز در فضای کاربر (`$PROJECT_ROOT`) نصب می‌شود؛ باینری‌های SUID به‌روزند و privilege escalation ممنوع است.
2. **ماندگاری دوگانه**: فقط فایل‌های `$PROJECT_ROOT` ماندگارند؛ **پردازش‌ها اphemeral** هستند — هر نشست باید سرویس‌ها را دوباره استارت کند.
3. **هدرهای dev غایب**: بیلد کامل php-src غیرعملی است؛ راه‌حل سریع و پایدار، **باینری استاتیک ازپیش‌کامپایل‌شده** است (همه‌ی وابستگی‌ها به‌صورت static لینک شده‌اند).

نمودار زنجیره:
```
$PROJECT_ROOT
├── bin/php            ← گام ۱ (باینری استاتیک)  ── همه‌چیز از این باینری زاده می‌شود
├── opt/mariadb/       ← گام ۲ (tarball کاربر-فضا) + opt/mariadb-data (datadir ماندگار)
├── public/ src/ ...   ← گام ۳ (داربست پروژه)
├── opt/nginx/         ← گام ۶ (اختیاری؛ سرور واقعی)
└── var/log/           ← لاگ‌ها (ماندگار)
```

## 4. تحلیل گزینه‌ها (Trade-offs)

### بخش الف — پیش‌فرض‌ها و محدودیت‌های sandbox (خلاصه‌ی تصمیم‌ساز)
| واقعیت sandbox | پیامد | راه‌حل این مخزن |
|---|---|---|
| بدون root/sudo؛ `/etc`,`/usr` فقط‌خواندنی | apt/systemctl ناممکن | نصب کاربر-فضا در `$PROJECT_ROOT/{bin,opt}` |
| ابزارهای build موجود (gcc/make/...) | بیلد C ممکن | فقط برای nginx/wrk؛ PHP از باینری استاتیک |
| هدرهای dev غایب (libxml2/oniguruma/curl/zip/...) | بیلد کامل php-src غیرعملی | باینری استاتیک `gnu-bulk` با ۵۰+ اکستنشن |
| هدرهای موجود: sqlite3, openssl, libpng | بیلد حداقلی ممکن | فقط گام ۵ (استثنا) |
| پردازش‌ها ephemeral | سرویس هر نشست می‌میرد | اسکریپت‌های start در ابتدای هر نشست |
| `php` روی PATH نیست | `php -v` خطا می‌دهد | همیشه `bin/php` با مسیر مطلق یا export PATH |
| بدون Docker/systemd/apt | کانتینر/سرویس ناممکن | process manager دستی با PID file |
| بدون Composer | autoload/test بسته دستی | autoloader دستی + Mini Test Runner |

### تصمیمات پیش از شروع (بخش ب)
1. **نسخه‌ی PHP**: هر نسخه‌ای که `static-php-cli` شاخه `gnu-bulk` منتشر کرده (PHP 8.0 تا آخرین). پیش‌فرض: آخرین پایدار با حداقل 8.2. کشف با:
   ```bash
   curl -sSL https://dl.static-php.dev/static-php-cli/gnu-bulk/ \
     | grep -oE 'php-[0-9]+\.[0-9]+\.[0-9]+-cli-linux-x86_64\.tar\.gz' | sort -Vu | tail -20
   ```
2. **SAPI**: فقط CLI/سرور توسعه → بیلد `-cli-`؛ nginx+PHP-FPM → بیلد `-fpm-` (شامل `php` و `php-fpm`).
3. **دیتابیس**: `sqlite` (همیشه موجود، بدون تنظیم) | `mariadb` (tarball کاربر-فضا، پورت 13306) | `none`.
4. **اکستنشن‌ها**: بیلد `gnu-bulk` شامل ۵۰+ اکستنشن است و برای اغلب پروژه‌ها کافی است؛ اگر اکستنشن ضروری مفقود بود → اول `bulk`/`common` را امتحان کن، سپس گام ۵.

## 5. طراحی (Design) — نقشه‌ی مسیرها

```
مسیر اصلی (هر پروژه):        مسیرهای پیشرفته:
┌────────────────────┐      ┌─────────────────────────────┐
│ گام ۱: PHP استاتیک │      │ گام ۵: بیلد PHP از سورس     │
│ گام ۲: MariaDB     │      │ گام ۶: nginx + PHP-FPM      │
│ گام ۳: داربست      │      │ گام ۷: benchmark (wrk/hey)  │
│ گام ۴: استارت+تأیید│      │ گام ۸: تونل + agent-browser │
└────────────────────┘      └─────────────────────────────┘
```
اسکریپت‌های متناظر: `scripts/setup-php-env.sh` (۱)، `setup-mariadb.sh` (۲)، `serve.sh`+`test-runner.php` (۳-۴)، `mariadb-start.sh`/`mariadb-stop.sh` (۴)، `web-start.sh`/`web-stop.sh` (۶)، `tunnel.sh`+`screenshot.sh` (۸).

## 6. پیاده‌سازی (Implementation)

### بخش ج — مسیر اصلی: گام ۱ تا ۴

#### گام ۱ — نصب PHP (باینری استاتیک، glibc، بدون root)
```bash
# کشف نسخه‌ها (همیشه کشف، نه هاردکد):
curl -sSL https://dl.static-php.dev/static-php-cli/gnu-bulk/ \
  | grep -oE 'php-[0-9]+\.[0-9]+\.[0-9]+-cli-linux-x86_64\.tar\.gz' | sort -Vu | tail -20

# نصب با اسکریپت آماده (کشف خودکار نسخه از templates/env-config.json یا لیست):
bash scripts/setup-php-env.sh            # یا: bash scripts/setup-php-env.sh 8.4.23 cli
```
اسکریپت چه می‌کند: دانلود tarball در `/tmp` → استخراج → `install -m 0755 php bin/php` → تأیید.

تأیید دستی:
```bash
bin/php -v                                   # PHP 8.4.x (cli)
bin/php -m                                   # فهرست اکستنشن‌ها — extهای موردنیاز را چک کن
bin/php -r 'echo "ok ".PHP_VERSION."\n";'
bin/php scripts/verify-php-env.php           # خروجی JSON: نسخه + اکستنشن‌های env-config
```
اگر اکستنشن ضروری مفقود بود: اول بیلد `bulk` یا `common` را امتحان کن؛ در صورت نبودن → گام ۵ با آگاهی از محدودیت‌ها.

#### گام ۲ — نصب MariaDB (فقط اگر پروژه MariaDB/MySQL لازم دارد)
اگر پروژه از SQLite یا بدون دیتابیس است، این گام را رد کن. MariaDB فورک drop-in از MySQL است و tarball glibc آن بدون root و بدون systemd اجرا می‌شود.
```bash
# کشف نسخه پایدار از REST API و استخراج با python3:
curl -sSL "https://downloads.mariadb.org/rest-api/mariadb/all-releases/?maturity=stable&release_status=stable&limit=10" \
  | python3 -c 'import json,sys; print([r["release_number"] for r in json.load(sys.stdin)["releases"] if r.get("status")=="stable"][0])'

# نصب + ساخت datadir (ماندگار در opt/mariadb-data):
bash scripts/setup-mariadb.sh              # یا: bash scripts/setup-mariadb.sh 11.8.3
```
نکات کلیدی پیاده‌سازی (داخل اسکریپت‌ها):
- `mariadb-install-db --basedir=opt/mariadb --datadir=opt/mariadb-data --user=$USER --skip-test-db`
  حساب `<os-user>@localhost` با **socket auth بدون رمز** می‌سازد.
- `LD_LIBRARY_PATH=$PROJECT_ROOT/opt/mariadb/lib` باید در start/stop ست شود.
- datadir ماندگار است ولی **پردازش سرور در هر نشست دوباره استارت می‌شود**.

اسکریپت‌های start/stop:
```bash
bash scripts/mariadb-start.sh   # پورت پیش‌فرض 13306، socket در opt/mariadb/mysql.sock؛ readiness با SELECT 1 واقعی (نه ping توخالی — رفع N6) + provisioning idempotent کاربر (unix_socket) و دیتابیس skeleton
bash scripts/mariadb-stop.sh    # shutdown تمیز با mariadb-admin، fallback kill با PID، پاک‌سازی socket
```

اتصال از PHP (socket auth، بدون رمز):
```php
<?php declare(strict_types=1);
// host=localhost یعنی «از socket برو» — نه TCP
$sock = __DIR__ . '/../opt/mariadb/mysql.sock';
$db = new mysqli('localhost', get_current_user(), '', null, 3306, $sock);
var_dump($db->query('SELECT VERSION()')->fetch_row());
// یا با PDO (سند C-12):
// $pdo = Pure\Db\PDOFactory::mariadbViaSocket(['socket' => $sock, 'database' => 'app']);
```

#### گام ۳ — داربست پروژه
```bash
bin/php scripts/bootstrap-project.php --target=../my-app --arch=mvc --name=MyApp   # یا کپی دستی examples/skeleton-project
```
ساختار استاندارد (`templates/project-structure.txt`): `public/ src/ tests/ scripts/ data/`
- **Autoloader دستی**: `src/autoloader.php` با `spl_autoload_register` (نگاشت namespace به مسیر — `scaffolds/autoloader.php`).
- **Front Controller**: `public/index.php` (تنها نقطه‌ی ورود — سند C-01).
- **سرور توسعه**: `scripts/serve.sh` → `bin/php -S 127.0.0.1:8000 -t public`.
- **تست**: `scripts/test-runner.php` (Mini Test Runner خودکفا — سند T-01) + یک تست نمونه `tests/SmokeTest.php`.
- **پیکربندی**: `config/config.php` (بدون composer.json؛ بدون vendor).
- ⚠️ بیلد استاتیک معمولاً `sqlite3` دارد ولی `pdo_sqlite` نه؛ برای SQLite از `new SQLite3(...)` استفاده کن (سند C-12).
- اسکلت آماده: `examples/skeleton-project` قابل کپی مستقیم.

#### گام ۴ — استارت سرویس‌ها و تأیید نهایی
پردازش‌ها ماندگار نیستند؛ در **هر نشست** که نیاز است دوباره اجرا کن:
```bash
bash scripts/mariadb-start.sh     # در صورت استفاده
bash scripts/serve.sh             # سرور توسعه روی 8000

bin/php -v                        # نسخه
bin/php scripts/test-runner.php   # تست‌ها
curl -sS http://127.0.0.1:8000/   # پاسخ Front Controller
opt/mariadb/bin/mariadb -S opt/mariadb/mysql.sock -u "$(id -un)" -e 'SELECT VERSION();'  # در صورت استفاده
```

### بخش د — مسیرهای پیشرفته: گام ۵ تا ۸

#### گام ۵ — بیلد PHP از سورس php-src (فقط استثنا)
**شرایط**: نسخه‌ای که static-php-cli منتشر نکرده، اکستنشن خاص خارج از بیلد استاتیک، اعمال patch، یا فلگ‌های خاص (debug، ZTS، ASAN).
منابع: `https://www.php.net/distributions/php-<VER>.tar.xz` یا `https://github.com/php/php-src`.
```bash
# بیلد حداقلی (sqlite3 و openssl و gd/libpng ممکن‌اند؛ بقیه محدود):
./configure --prefix=$PROJECT_ROOT/opt/php-custom --disable-all \
  --enable-cli --enable-json --enable-filter --enable-tokenizer --enable-mbstring \
  --without-onig --enable-pcntl --enable-posix --with-openssl=/usr --with-pdo-sqlite --with-sqlite3 \
&& make -j"$(nproc)" && make install
```
**محدودیت‌های واقعی این بیلد**: `ext/dom`، `ext/simplexml`، `ext/xml`، `ext/xsl` (libxml2)، `ext/mbstring` کامل (oniguruma)، `ext/curl`، `ext/zip`، `ext/gd` با JPEG، `ext/intl` — غایب خواهند بود.
**راه‌حل در صورت نیاز به وابستگی مفقود**: بیلد کتابخانه‌ی C از سورس در `$PROJECT_ROOT/opt/libs` و پاس دادن `PKG_CONFIG_PATH` به configure. زمان‌بر است؛ در اغلب موارد باینری استاتیک گام ۱ همان نتیجه را بدون این زحمت می‌دهد. **پیشنهاد: برای اغلب پروژه‌ها گام ۱ کافی است.**

#### گام ۶ — nginx + PHP-FPM (سرور واقعی چندنخی)
`php -S` تک‌نخی است و درخواست‌ها را سریال می‌زند؛ برای benchmark واقعی، production-like testing، TLS/HTTPS، HTTP/2، rewrite پیشرفته یا کش static assets مناسب نیست.
```bash
# 1) بیلد fpm: bash scripts/setup-php-env.sh <ver> fpm   (شامل php و php-fpm)
# 2) بیلد nginx سبک (بدون نیاز به PCRE/zlib سیستمی):
git clone --depth=1 https://github.com/nginx/nginx.git /tmp/nginx && cd /tmp/nginx
./auto/configure --prefix=$PROJECT_ROOT/opt/nginx --with-http_ssl_module --with-http_v2_module \
  --without-http_rewrite_module --without-http_gzip_module
make -j"$(nproc)" && make install
# (اگر rewrite/gzip لازم است: PCRE/zlib را از سورس در opt/libs بیلد کن و فلگ‌ها را حذف کن)
# 3) استارت (پیکربندی حداقلی را خودش می‌سازد):
bash scripts/web-start.sh 8080
bash scripts/web-stop.sh
```
پیکربندی PHP-FPM: Unix socket، `pm=dynamic`، `pm.max_children=8`، لاگ خطای جدا، `php_admin_flag[log_errors]=on` (اسکریپت، در نبود فایل، نسخه‌ی حداقلی می‌سازد؛ نسخه‌ی کامل در سند D-03).
پیکربندی nginx: `try_files $uri /index.php?$query_string`؛ `fastcgi_pass unix:.../opt/php-fpm.sock`؛ `SCRIPT_FILENAME $document_root$fastcgi_script_name` (سند D-02).
**تست چندنخی**:
```bash
curl -s http://127.0.0.1:8080/ & curl -s http://127.0.0.1:8080/ & wait   # باید همزمان پاسخ دهند، نه سریال
```

#### گام ۷ — ابزارهای benchmark
سه نوع: end-to-end اپلیکیشن (سرور واقعی + load generator)، میکرو (بدون HTTP)، profiling (trace کال‌گراف).
```bash
# wrk — load generator (بیلد کاربر-فضا):
git clone --depth=1 https://github.com/wg/wrk.git opt/wrk && cd opt/wrk && make -j"$(nproc)"
opt/wrk/wrk -t2 -c50 -d10s --latency http://127.0.0.1:8080/
# جایگزین سبک‌تر: باینری ازپیش‌ساخته‌ی hey، یا xargs -P با curl
```
benchmark میکرو: اسکریپت ساده با `hrtime(true)` (دقت نانوثانیه — سند P-28/P-29).
**هشدارهای مهم**: اعداد absolute در sandbox معنی ندارند (منابع اشتراکی) — فقط مقایسه‌ی نسبی معتبر است؛ همیشه warmup کن (۱۰-۲۰ درخواست اول discard)؛ مدت کافی (چند ثانیه)؛ OPcache را تثبیت کن (`-d opcache.enable_cli=1` برای CLI).

#### گام ۸ — اشتراک زنده در مرورگر کاربر + بازبینی بصری ایجنت
sandbox پورت ورودی عمومی ندارد؛ راه‌حل **تونل خروجی** است.
```bash
# cloudflared — باینری تک‌فایل ~۴۰MB از GitHub releases:
bash scripts/tunnel.sh 8000     # استارت + استخراج URL + انتظار reachable + چاپ URL و PID
bash scripts/tunnel.sh stop
```
URL از لاگ استخراج می‌شود: `grep -oE 'https://[a-z0-9-]+\.trycloudflare\.com'`؛ انتظار برای کد 200/302/404.
**VSCode tunnel** (جایگزین سنگین‌تر ~۲۰۰MB): `code tunnel --accept-server-license-terms` → URL `vscode.dev` با port forwarding خودکار؛ فقط وقتی editor کامل هم لازم است.
**agent-browser** (برای ایجنت، نه کاربر — Chromium headless از قبل نصب‌شده):
```bash
bash scripts/screenshot.sh http://127.0.0.1:8000 /tmp/page.png --full
# دستورات خام: open <url> | snapshot -i | click @e1 | fill @e2 "text" | screenshot --full | close
```
| ابزار | مخاطب | خروجی | سایز | چه زمانی |
|---|---|---|---|---|
| cloudflared | کاربر در مرورگر خودش | URL عمومی HTTPS موقت | ۴۰MB | «ببین خودت» |
| VSCode tunnel | کاربر در editor خودش | URL vscode.dev + port forwarding | ۲۰۰MB | کار + دیدن |
| agent-browser | ایجنت | snapshot/screenshot | نصب از قبل | تست E2E و بازبینی بصری |
محدودیت‌ها: URL تونل موقت و random؛ تونل فقط HTTP/HTTPS؛ پردازش تونل در هر نشست دوباره استارت؛ screenshot فقط محتوای رندرشده را نشان می‌دهد. سه ابزار متمم‌اند نه جایگزین.

## 7. مثال استفاده (Usage) — بازنصب پس از ریست sandbox (بخش هـ)
اگر sandbox ریست شد و مسیر پروژه هم پاک شد، کل زنجیره با همین ترتیب:
```
گام ۱ (setup-php-env.sh) → گام ۲ (setup-mariadb.sh، در صورت نیاز) → گام ۳ (bootstrap/کپی اسکلت) → گام ۴ (mariadb-start.sh + serve.sh)
```
نسخه‌ها را از دستورات کشف انتخاب کن. اگر فقط پردازش‌ها قطع شده‌اند و فایل‌ها باقی‌اند، کافی است:
- گام ۴ (`mariadb-start.sh`، `serve.sh`)،
- در صورت استفاده از nginx → `web-start.sh`،
- در صورت اشتراک زنده → `tunnel.sh`.

نمونه‌ی کامل یک نشست:
```bash
export PROJECT_ROOT=$PWD
test -x bin/php || bash scripts/setup-php-env.sh
bash scripts/mariadb-start.sh
bash scripts/serve.sh &
sleep 1 && curl -sS http://127.0.0.1:8000/
bin/php scripts/test-runner.php
```

## 8. محدودیت‌ها و هشدارها (Limitations) — بخش و
- بیلد استاتیک معمولاً `sqlite3` دارد ولی `pdo_sqlite` نه → از `new SQLite3(...)` استفاده کن یا MariaDB راه‌اندازی کن.
- `php -S` تک‌نخی و مخصوص توسعه است؛ benchmark یا production-like → گام ۶.
- پردازش‌های MariaDB/PHP-FPM/nginx/cloudflared در هر نشست دوباره استارت می‌شوند؛ datadir و فایل‌ها ماندگارند.
- URL تونل موقت و random است؛ برای production مناسب نیست.
- Docker، systemd، apt بدون root در دسترس نیستند.
- Composer، Packagist و کتابخانه‌ی شخص ثالث در هیچ مرحله‌ای استفاده نمی‌شوند — حتی در راه‌اندازی محیط.
- اگر دقیقاً MySQL (نه MariaDB) لازم بود: tarball «Generic Linux» اوراکل از
  `dev.mysql.com/get/Downloads/MySQL-<MAJOR>.0/mysql-<VER>-linux-glibc2.x-x86_64-minimal.tar.xz`؛ الگوی راه‌اندازی مشابه MariaDB است.
- برای نسخه‌ی خاص PHP که در `gnu-bulk` نیست → گام ۵، با آگاهی از محدودیت‌های اکستنشن.
- تلاش برای privilege escalation ممنوع و بی‌ثمر است (SUID به‌روز).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] `bin/php -v` ≥ 8.2 و `bin/php scripts/verify-php-env.php` سبز
- [ ] دیتابیس انتخابی بالا آمده و از PHP قابل اتصال است
- [ ] `curl http://127.0.0.1:<port>/` پاسخ می‌دهد
- [ ] `bin/php scripts/test-runner.php` سبز
- [ ] یادآوری‌های نشست: start سرویس‌ها در هر session تکرار می‌شود
- [ ] بدون root و بدون Composer — همه‌چیز زیر `$PROJECT_ROOT`

## 10. منابع و ارجاعات (References)
- static-php-cli: https://github.com/static-php/static-php-cli — باینری‌ها: https://dl.static-php.dev/static-php-cli/gnu-bulk/
- MariaDB REST API: https://downloads.mariadb.org/rest-api/mariadb/all-releases/ — آینه: https://archive.mariadb.org
- cloudflared: https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/do-more-with-tunnels/trycloudflare/
- nginx: https://nginx.org/en/docs/ — wrk: https://github.com/wg/wrk
- php-src: https://github.com/php/php-src — php.net/distributions
