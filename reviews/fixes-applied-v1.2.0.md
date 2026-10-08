# نقشه‌ی رفع نقد عمیق v1.1.0 — نسخه 1.2.0

> تاریخ: 2026-10-08 · بازه‌ی کامیت‌ها: ۸ اکتبر ۲۰۲۶ (نشست عصرِ همان روز کاری — پس از کامیت v1.1.0 ساعت ۱۱:۲۵ تهران)
> نقد مبنای رفع: [critique-v1.1.0.md](critique-v1.1.0.md) (یافته‌های N1 تا N9 + فازهای نقشه‌ی راه)
> متد راستی‌آزمایی: اجرای واقعی در sandbox — همه‌ی ۷ درگاه کیفیت، MariaDB 11.8.3 کاربر-فضا، سرور زنده‌ی اسکلت با curl، probeهای مستقیم PHP.
> نویسنده: **Andrbi109** — [github.com/Andrbi109](https://github.com/Andrbi109)

## ۱) ماتریس راستی‌آزمایی N1–N9

| ID | ادعای نقد | اصلاح | شواهد اجرایی این نسخه |
|---|---|---|---|
| N1 | `is_file($sock)` مسیر MariaDB اسکلت را کور کرده | `file_exists($sock)` در `examples/skeleton-project/src/routes.php` + کامنت آموزشی | probe رفتاری در smoke (بخش «probe رفتاری N1»): socket واقعی AF_UNIX با ext/sockets ساخته شد → `is_file=false`، `file_exists=true`؛ درگاه ۷ روی MariaDB 11.8.3 زنده اجرا شد (قبلاً شاخه هرگز اجرا نمی‌شد) |
| N2 | `PDOFactory` در زیرمجموعه‌ی vendored اسکلت نیست | افزودن `src/Pure/Db/PDOFactory.php` (کپی بایت‌به‌بایت `scaffolds/pdo-factory.php` — md5 یکسان) | درگاه ۷: `Pure\Db\PDOFactory::mariadbViaSocket(...)` از اسکلت اتصال ساخت (`MariaDB 11.8.3-MariaDB`)؛ درگاه ۶: چک md5 اسکلت ↔ scaffolds (بخش ۴ جدید) |
| N3 | `save()` آرایه‌ی mapping را دور می‌ریزد و INSERT با camelCase می‌شکند | override `dehydrate()` در UserRepository؛ save() همیشه از mapping واحد می‌گذرد (insert با dehydrate پیش‌فرضِ کلاس پایه، update با `$this->dehydrate($user)`) | درگاه ۷: INSERT واقعی id=1..6 موفق؛ find با hydrate enum؛ مسیر update موفق؛ تست HTTP زنده: `POST /api/users` → `{"id":7,"created":true}` با 201 (قبلاً 500 با «Unknown column 'createdAt'»)؛ smoke بخش ۲۱ (کلیدها snake_case) |
| N4 | 404/405 بیرون از pipeline بدون هدر امنیتی؛ HEAD → 404 | 404/405 از pipeline عبور می‌کنند + هدر `Allow` از `Router::allowedMethodsFor()`؛ HEAD→GET fallback در `Router::match()`؛ `Response::send()` بدنه‌ی HEAD را نمی‌فرستد (php -S خودش نمی‌تراشد) | curl زنده: `HEAD /` → **200** (قبلاً 404)؛ `GET /nope` → 404 **با** CSP/nosniff/frame-options/referrer/permissions؛ `PUT /users/1` → 405 با `Allow: GET, HEAD`؛ smoke بخش ۲۲ |
| N5 | `X-Powered-By: PHP/8.4.23` لو می‌رود | `header_remove('X-Powered-By')` در SecurityHeadersMiddleware (با گارد `headers_sent()` برای تمیزی CLI) | curl زنده: هدر در همه‌ی پاسخ‌ها (200/404/405) حذف شده؛ smoke بخش ۲۲ |
| N6 | readiness با ping توخالی؛ هیچ provisioning کاربر/db | `mariadb-start.sh`: readiness با `mariadb -e 'SELECT 1'` (اول root، بعد کاربر جاری)؛ provisioning idempotent `CREATE USER IF NOT EXISTS ... IDENTIFIED VIA unix_socket` + `CREATE DATABASE IF NOT EXISTS skeleton` + GRANT؛ اعتبارسنجی شناسه با regex (ضد تزریق از env) | اجرای واقعی: `bash scripts/mariadb-start.sh` → «provisioning: user 'z'@'localhost' (unix_socket) + db 'skeleton'»؛ اتصال اسکلت بدون هیچ دستور دستی؛ smoke بخش ۲۳ |
| N7 | درگاه ۵ blocklist است، نه whitelist؛ دامنه محدود | لایه‌ی جدید «whitelist بازتابی»: استخراج همه‌ی `Pure\...::m()` و `new Pure\...` از بلوک‌های php سندها + Reflection روی ۵۶ کلاس واقعی scaffolds؛ دامنه به ADR/ + examples/ + md ریشه گسترش یافت؛ متد instance که استاتیک صدا زده شود هم تخلف؛ کلاس‌های تعریف‌شده در خود سند مجاز (مجوز تعریف‌محور MCP.md) | اجرا: ۶۷۸ بلوک، **۱۶۲ فراخوانی بازتابی**، صفر تخلف؛ در sweep اول ۵۴ تخلف کشف و **۳۲ مورد توهم واقعی** در ۱۱ سند اصلاح شد (جدول ۲) |
| N8 | پیش‌فرض 500 اسکلت debug=true و درز متن SQL | `ErrorHandler::register(debug: (bool) getenv('APP_DEBUG'), ...)`؛ serve.sh توسعه‌ای `APP_DEBUG=1` | curl زنده بدون APP_DEBUG: `POST` تکراری → **500 با بدنه‌ی `[500] internal error, id: ff467dca`** (بدون SQLSTATE/مسیر)؛ با APP_DEBUG=1 (فقط dev): جزئیات کامل برای دیباگ |
| N8+ | (کشف جدید در اجرای زنده‌ی رفع N8) خودِ مسیر پیام عمومی فتال بود: `self::lastErrorId` بدون `$` = ثابت نامعلوم | `self::$lastErrorId` در `scaffolds/error-handler.php` + کپی اسکلت | قبل: `<b>Fatal error</b>: Uncaught Error: Undefined constant ... ErrorHandler.php:47`؛ بعد: `[500] internal error, id: ff467dca` — درسی درست همان‌جایی که نقد می‌گفت: «مسیری که اجرا نمی‌شود تأییدنشده است» |
| N9 | لبه‌ی «session فعال ولی بی‌توکن» در CSRF | provider اسکلت با generate-on-first-request: اگر session فعال است و توکن ندارد، `bin2hex(random_bytes(32))` همان‌جا تولید می‌شود؛ docblock CsrfMiddleware قرارداد را مستند کرد | کامنت + کد در `public/index.php`؛ smoke بخش ۲۲ (قرارداد در کد پین شده)؛ رفتار OWASP برای «بدون session» دست‌نخورده (تست ۱۵ هنوز سبز است) |

## ۲) sweep توهم API — نتیجه‌ی اجرای درگاه ۵ بازتابی (رفع N7)

۵۴ تخلف اولیه → **۳۲ توهم واقعی اصلاح شد** (۲۲ مورد باقی، تعریف کامل در خود سند دارند — مجوز تعریف‌محور):

| سند | توهم | اصلاح به API واقعی |
|---|---|---|
| S-03 (03-jwt) / S-10 (10-oauth2) | `Jwt::issue()/verify()` | `new Jwt($secret)` + `encode()/decode()` (instance) |
| S-10 | `HttpClient::postForm()` | `new HttpClient(timeoutSeconds: 5)` + `post($url, ['body'=>..., 'headers'=>...])` |
| S-10 | `post($url, $raw, $headers)` (امضای سه‌آرگومانی) | `post($url, ['body' => ..., 'headers' => [...]])` |
| S-49 | `Logger::instance()->info` / `Session::regenerate()` | `new Logger(path)` / `(new Session())->regenerate()` |
| S-52 | `Logger::instance()->notice()` — notice هم وجود ندارد | `new Logger(...)->warning(...)` |
| S-44 | `Config::instance()->get()/loadEnv()` | `$_ENV[...]` / `(new Config())->loadEnv(...)` |
| C-01 | `Config::load(dir)` استاتیک + آرگومان دایرکتوری | `(new Config())->load(file.php)` |
| R-02 (02-mvc-webapp) | `Session::start()/flash()/set()/takeFlash()`، `Csrf::check()/token()`، `View::render()` استاتیک، `Router::dispatch()` | تزریق instanceها در bootstrap: `(new Session())->start()`، `new Csrf($secret, $session)`، `new View($dir)`، `$csrf->validate()`، `$session->flash()`، `$view->render(..., 'layout.php')`، `$router->match()` + match سه‌حالته دستی |
| R-06 (06-sse) / R-09 (09-csv-import) | `Logger::info()/error()` استاتیک | `(new Logger(path, 0))->info/error(...)` |
| R-07/R-08 (webhook receiver/sender) | `FileQueue::pop/ack/nack/push/later` (استاتیک با نام صف) و `Ulid::generate()` | `new FileQueue($dir)` + `push/reserve/complete/fail` + `Ulid::ulid()`؛ backoff با `fail($job, 6)` + usleep (FileQueue زمان‌بندی‌شده ندارد — محدودیت مستند) |
| A-02 (mvc.md) | `Csrf::hiddenField()` در کامنت | متد instance مستند شد |
| S-41 | middleware با `process()` و `$res->header(name, value)` — API موهومی | همان پیاده‌سازی واقعی scaffold: `handle(Request, callable)` + `withHeader()` + `header_remove('X-Powered-By')` |

## ۳) فازهای ۲ و ۳ نقشه‌ی راه نقد — اجرا شدند

| فاز | آیتم | وضعیت | شواهد |
|---|---|---|---|
| فاز ۲ | درگاه انتگراسیون DB واقعی (`tests/integration-test.php` + wrapper `tests/integration-test.sh`) | ✅ | 6/6 PASS روی MariaDB 11.8.3: save→find→hydrate enum→update→findActive→delete؛ SKIP صادقانه وقتی DB نیست (exit 0 بدون ادعای سبز)؛ PHP عمداً فرایند شروع نمی‌کند (توابع process ممنوع RULES) — orchestration با bash |
| فاز ۲ | ارتقای درگاه ۵ به whitelist بازتابی | ✅ | بخش ۲ همین سند |
| فاز ۲ | ردیف صادقانه‌ی «مسیر write با DB واقعی» در COMPLIANCE | ✅ | COMPLIANCE §۳ ردیف جدید + توضیح صداقت در سطح قابلیت |
| فاز ۳ | هم‌خوانی اسکلت ↔ scaffolds (md5 + رفرنس‌ها) در درگاه ۶ | ✅ | ۱۳ فایل vendored چک md5 می‌شوند؛ «هر use در اسکلت باید تعریف vendored داشته باشد» (پیشگیری از الگوی N2) |
| فاز ۳ | کامنت/تقویت لبه‌ی provider-null CSRF | ✅ | N9 (ردیف جدول ۱) |
| فاز ۳ | هم‌ترازسازی دو وسیله‌ی تحویل (bootstrap ↔ skeleton) | ✅ | `PDOFactory` حالا در هر دو؛ درگاه ۶ واگرایی آینده را می‌گیرد |

## ۴) رگرسیون‌های smoke-test (بخش‌های ۱۹ تا ۲۴ — ۹ تست جدید)

| تست | می‌پیند |
|---|---|
| file_exists در routes.php + probe رفتاری socket AF_UNIX واقعی | N1 |
| PDOFactory وندرشده‌ی اسکلت (exists + md5 هم‌منبع) | N2 |
| dehydrate mapping snake_case + مسیر save از mapping واحد | N3 |
| HEAD→GET fallback + allowedMethodsFor | N4 |
| header_remove X-Powered-By + HEAD strip + 404/405 در pipeline + APP_DEBUG + generate-on-first-request | N4/N5/N8/N9 |
| mariadb-start.sh: SELECT 1 (بدون mariadb-admin در کد اجرایی) + CREATE USER/DATABASE | N6 |
| docs-api-check با ReflectionClass + انواع تخلف whitelist | N7 |
| وجود درگاه ۷ و wrapper | فاز ۲ |

نتیجه‌ی اجرا: **PASS=26 FAIL=0**.

## ۵) شمارش‌ها و نسخه‌ها

- `tests/`: ۵ → **۷ فایل** (integration-test.php + integration-test.sh — شمارش RULES فقط php را می‌شمارد: ۶). RULES.json: `repo_tests: 6`، `reviews: 5`، `verification_commands.integration` اضافه شد.
- `reviews/`: ۳ → **۵ فایل** (critique-v1.1.0.md + fixes-applied-v1.2.0.md).
- نسخه‌ی مهارت در RULES.json / manifest.json / SKILL.md / CHANGELOG.md: **1.2.0** (درگاه ۶ هم‌خوانی را چک می‌کند).
- scaffolds: ۴۲ (بدون تغییر — اصلاحات داخل فایل‌های موجود).

## ۶) نتایج درگاه‌های کیفیت پس از رفع (اجرای واقعی این نسخه)

| درگاه | نتیجه |
|---|---|
| ۱) verify-php-env | ✅ exit 0 — pdo_sqlite=false، sqlite3=true |
| ۲) smoke-test | ✅ 26/26 PASS |
| ۳) security-audit | ✅ صفر تخلف |
| ۴) dependency-scan | ✅ صفر تخلف |
| ۵) docs-api-check | ✅ صفر تخلف — ۶۷۸ بلوک، ۱۶۲ فراخوانی whitelist، ۵۶ کلاس واقعی |
| ۶) consistency-test | ✅ شمارش‌ها + لینک‌ها (۳۳۷) + نسخه‌ها 1.2.0 + md5 اسکلت ↔ scaffolds |
| ۷) integration-test | ✅ 6/6 PASS — مسیر write روی MariaDB 11.8.3 end-to-end |
| اسکلت test-runner | ✅ ۸ تست: ۵ PASS + ۳ SKIP (شفاف) |
| سرور زنده | ✅ HEAD=200، 404 با هدرها، 405 با Allow، بدون X-Powered-By، 500 عمومی امن، POST زنده=201 |
