# نقشه‌ی رفع نقد عمیق v1.2.0 — نسخه 1.3.0

> تاریخ: 2026-10-08 · بازه‌ی کامیت‌ها: ۸ اکتبر ۲۰۲۶ (نشست شبِ همان روز کاری — پس از کامیت v1.2.0 ساعت ۱۹:۴۷ تهران)
> نقد مبنای رفع: [critique-v1.2.0.md](critique-v1.2.0.md) (یافته‌های M1 تا M6 + فازهای نقشه‌ی راه)
> متد راستی‌آزمایی: اجرای واقعی در sandbox — همه‌ی ۷ درگاه کیفیت، MariaDB 13.1.2 کاربر-فضا، سرور زنده‌ی اسکلت با curl (شامل POST با DB واقعی)، probeهای مستقیم PHP، self-test درگاه ۵.
> نویسنده: **Andrbi109** — [github.com/Andrbi109](https://github.com/Andrbi109)

## ۱) ماتریس راستی‌آزمایی M1–M6

| ID | ادعای نقد | اصلاح | شواهد اجرایی این نسخه |
|---|---|---|---|
| M1 | مسیر سوکت اسکلت به `skeleton-project/opt/…` می‌رسد ولی دیمن در ریشه‌ی مخزن است؛ پل فقط symlink کامیت‌نشده بود — «POST → 201» از clone تازه قابل بازتولید نبود | اتصال DB از `routes.php` به فایل جدید `src/db-connection.php` منتقل شد؛ کشف socket با کاندیدهای ترتیب‌دار: (۱) env `MARIADB_SOCK`، (۲) `repo-root/opt/mariadb/mysql.sock` (چیدمان پیش‌فرض)، (۳) یک سطح بالاتر، (۴) چیدمان legacy؛ رفع N1 (`file_exists`) حفظ شد؛ `.env.example` قرارداد را شفاف کرد؛ bootstrap و درگاه ۶ هم فایل جدید را پوشش دادند | **بدون هیچ symlink** (بررسی `ls examples/skeleton-project/` — پوشه‌ی opt وجود ندارد): سرور زنده → `POST /api/users` → **201 `{"id":8,"created":true}`** و `GET /users` → 200 با رندر از MariaDB واقعی؛ درگاه ۷ سناریوی wiring (بخش ۳٫۵): بارگذاری `buildUserRepository()` **واقعی اسکلت** + `resolveMariadbSocket()` → کشف socket ریشه‌ی مخزن → save/find/delete موفق (id=7) |
| M2 | توهم باقی‌مانده: `Jwt::issue(...)` در S-10 روی کلاس واقعی وندرشده (`Pure\Auth\Jwt` فقط `encode/decode` نمونه‌ای دارد) | `10-oauth2.md` بلوک سرور به API واقعی بازنویسی شد: `(new Jwt($this->jwtSecret))->encode([...], ttlSeconds: 900, issuer: 'auth-server', audience: $clientId)` (نام‌آرگومان‌ها دقیقاً امضای scaffold) | الگوی `Jwt::issue(` در کل مخزن صفر شد (درگاه ۵ + رگرسیون smoke بخش ۲۷)؛ درگاه ۵ بازتابی: صفر تخلف روی ۳۴۵ فراخوانی |
| M3 | S-03 با عنوان «خلاصه‌ی scaffolds/jwt.php» کلاسی با همان FQCN ولی API واگرا تعریف می‌کرد (سایه‌ی FQCN) | کلاس آموزشی به `JwtLesson` تغییر نام داد؛ عنوان صادقانه‌ی «پیاده‌سازی آموزشی مستقل» + یادداشت ⚠️ شفافیت درباره‌ی اشتباه v1.1.0 + مثال decode متقابل (توکن کلاس آموزشی با scaffold واقعی هم decode می‌شود — فرمت یکی است، API دو کلاس متفاوت) | smoke بخش ۲۷: عنوان claim در خطوط «کد امن» صفر؛ `JwtLesson` موجود؛ چک سایه‌ی FQCN درگاه ۵ (۲۵ بررسی سایه) صفر تخلف — یعنی هیچ سندی دیگر کلاس scaffold واقعی را با API واگرا سایه نمی‌اندازد |
| M4 | درگاه بازتابی فقط فراخوانی‌های qualified را می‌بیند؛ short-name بعد از `use` در نور دیده نمی‌شود (حفره‌ای که M2 از آن عبور کرد) | لایه‌ی ۳ درگاه ۵: نقشه‌ی `useMap` برای هر سند (short → FQCN، پشتیبانی از `as`)؛ فراخوانی‌های `Short::m()` و `new Short(...)` بعد از resolve، بازتابی می‌شوند | اجرا: **۱۸۱ فراخوانی short-name resolve و بازتابی شد** (قبلاً صفر)؛ صفر تخلف؛ self-test فیکسچر «phantom short-name» (`Jwt::refresh` بعد از use) دقیقاً با `whitelist_unknown_method` کشف شد |
| M5 | `var/log/` در clone تازه وجود ندارد و ErrorHandler دایرکتوری نمی‌سازد؛ id همبستگی خطا روی هیچ دیسکی نوشته نمی‌شد | `ErrorHandler::logLine()` پیش از نوشتن دایرکتوری را می‌سازد (`@mkdir($dir, 0775, true)`) — در scaffold و کپی اسکلت به‌صورت هم‌منبع (md5 برابر — درگاه ۶ چک می‌کند) | سرور زنده: POST ایمیل تکراری → 500؛ `var/log/error.log` **به‌طور خودکار ساخته شد** (دایرکتوری + فایل) با خط حاوی id همبستگی `[79c9890a]` و استک کامل — قبلاً هیچ فایلی نوشته نمی‌شد |
| M6 | تاریخ CHANGELOG خارج از بازه‌ی کامیت‌ها بود؛ ناهم‌خوانی متادیتای زمانی | همه‌ی متادیتای زمانی به بازه‌ی کامیت‌ها (۳ تا ۸ اکتبر ۲۰۲۶) هم‌تراز شد: ۳ تاریخ نسخه در CHANGELOG، `Date` در هر ۱۲ ADR (به تاریخ واقعی کامیت ADRها یعنی ۲۰۲۶-۱۰-۰۷)، سربرگ ۳ آرتیفکت reviews؛ + نکته‌ی تاریخ‌گذاری در CHANGELOG | رگرسیون M6 در smoke: هیچ تاریخ ناهم‌خوانی در ADR/CHANGELOG/reviews نیست (۱۹ فایل بررسی شد)؛ درگاه ۶ چهار نسخه‌ی 1.3.0 را تأیید کرد |

## ۲) sweep «M2-class» — توهم‌های هم‌الگوی M2 که درگاه قدیمی نمی‌دید

با درس «یافته‌ها در مرز پوشش درگاه‌ها خوشه می‌شوند»، الگوی M2 (فراخوانی short-name / FQCN غلط) روی کل مخزن sweep شد؛ ۸ سند دیگر اصلاح شد:

| سند | توهم | اصلاح به API واقعی |
|---|---|---|
| S-38 (38-business-logic) | `FileMutex::withLock('…')` استاتیک | `(new FileMutex(__DIR__ . '/storage/mutex'))->withLock('stock:' . $sku, fn () => ...)` — withLock متد نمونه‌ای است |
| T-24 (24-property-based) | `Pure\Crypto\Crypto` | `Pure\Security\Crypto` — FQCN واقعی scaffold (فضای نام Security) |
| T-07 (07-functional-test) | قرارداد «فرضی» API (`Router::add/dispatch`، `Pipeline`، `withHeader`، `getStatusCode/getBody`) | قرارداد واقعی scaffolds: `Router::get()/match()` سه‌حالته، `MiddlewarePipeline` با قرارداد `handle(Request, callable $next)`، `Response::text()/status()/body()`، Request readonly بدون withHeader + dispatch مرجع نوشته شد |
| D-05 (05-config-per-env) | کلاس موهومی `EnvDetector::detect()/parseEnvFile()` | `getenv('APP_ENV')` + `Config::loadEnv($envFile)` — API واقعی Config |
| R-46 (46-query-builder-recipe) | `Pure\Infra\Logger` | `Pure\Logging\Logger` — FQCN واقعی scaffold |
| R-47 (47-migration-system) | `Migrator::status()` استاتیک | متد نمونه‌ای روی نمونه‌ی `Migrator` + کامنت اصلاحی در قالب خروجی |
| S-10 (10-oauth2) | `Jwt::issue(...)` (خود M2) | `(new Jwt($secret))->encode(...)` |
| S-03 (03-jwt) | سایه‌ی FQCN (خود M3) | کلاس `JwtLesson` + عنوان صادقانه |

## ۳) ارتقای درگاه‌ها (فاز ۲ نقشه‌ی راه نقد)

### درگاه ۵ → چهارلایه (`tests/docs-api-check.php`)
1. **blocklist** (لایه‌ی ۱، پیشین): ۱۰ الگوی موهومی شناخته‌شده — الگوی جدید `Jwt::issue/verify` از M2/M3 اضافه شد.
2. **whitelist بازتابی** (لایه‌ی ۲، v1.2.0): ۳۴۵ فراخوانی روی ۵۶ کلاس واقعی scaffolds.
3. **resolve کردن use-imports** (لایه‌ی ۳، جدید — رفع M4): ۱۸۱ فراخوانی short-name resolve شد؛ حفره‌ی M2 بسته شد.
4. **چک سایه‌ی FQCN** (لایه‌ی ۴، جدید — رفع M3): کلاس تعریف‌شده در سند با FQCN برابر scaffold واقعی ولی مجموعه‌متدهای جدا (اشتراک صفر) → violation `fqcn_shadow_divergent`؛ ۲۵ بررسی سایه در اجرا، صفر تخلف.
5. **`--self-test`**: سه فیکسچر (phantom short-name / سایه‌ی واگرا / استفاده‌ی سالم) در دایرکتوری موقت ساخته و کشف دقیق هر سه راستی‌آزمایی می‌شود — خود درگاه هم مشمول «تستی که اجرا نمی‌شود، تست نیست» شد.

### درگاه ۷ → سناریوی wiring (رفع M1 در لایه‌ی CI)
`tests/integration-test.php` حالا `buildUserRepository()` واقعی اسکلت را از `db-connection.php` بارگذاری می‌کند و چرخه‌ی save→find→delete را با همان کدی که HTTP سرو می‌شود اجرا می‌کند. اجرا روی MariaDB 13.1.2: PASS — یعنی هیچ symlink نامرئی یا مسیر نسبی غلطی دیگر نمی‌تواند سبزِ کاذب بسازد؛ نتیجه: **۷/۷ PASS** (۶ سناریوی v1.2.0 + wiring).

## ۴) اصلاح دو گارد قدیمی حین اجرا (شفافیت — الگوی N8+)

درگاه‌ها با کد جدید اجرا شدند و سه گارد حین اجرا FAIL دادند (دو گارد قدیمی با سؤال اشتباه + خودْتخلفی گارد M6) — هر سه اصلاح شد و عمداً اینجا مستند می‌شود:

1. **گارد N1** بخش ۱۹ smoke هنوز از `routes.php` می‌پرسید که «file_exists($sock) دارد؟» — در حالی که رفع M1 منطق را به `db-connection.php` برده است. گارد به فایل واقعی میزبان منطق ریدایرکت شد (+ گارد جدید: `is_file($sock)` در هیچ‌یک از دو فایل نباشد). درس: وقتی منطق جابه‌جا می‌شود، گاردهایش هم باید جابه‌جا شوند — وگرنه یا فتال کاذب می‌دهند یا سبزِ بی‌معنا.
2. **گارد M3** بخش ۲۷ smoke کل متن S-03 را برای عبارت «خلاصه‌ی scaffolds/jwt.php» می‌گشت — یادداشت شفافیتِ خودِ رفع M3 (که آن عنوان را به‌عنوان نقل‌قول تاریخی می‌آورد) را تخلف می‌گرفت. گارد دقیق شد: فقط خطوط ادعا (`✅ **کد امن — …**`) را می‌پرسد؛ نقل‌قول تاریخی داخل یادداشت مجاز است. درس: گارد باید «ادعا» را بپرسد نه «هر ذکر» — همان درس F20.
3. **گارد M6 در اجرای اول این رفع، خودِ probe-log تازه را تخلف گرفت**: بخش ۴ لاگ، فرمان grep را با لایتِرال تاریخِ درزکرده نقل می‌کرد و درگاه M6 (که reviews/*.md را می‌کَند) آن را FAIL کرد. متن لاگ به عبارت توصیفی («تاریخِ درزکرده‌ی ۱۷ دسامبر») بازنویسی شد. درس: هر آرتیفکتی که وارد reviews/ می‌شود باید خودش هم مشمول درگاه‌ها باشد — مستندِ نقد هم از مستند exempt نیست.

## ۵) وضعیت درگاه‌ها پس از رفع (اجرای واقعی این نسخه)

| درگاه | نتیجه |
|---|---|
| ۱) verify-php-env | exit 0 — PHP 8.4.23 (استاتیک، static-php-cli) |
| ۲) smoke-test | **PASS=31 FAIL=0** (۲۶ سناریوی v1.2.0 + ۵ بخش جدید M) |
| ۳) security-audit | exit 0 — ۹۰ فایل PHP، صفر تخلف (۷ تابع ممنوع + strict_types) |
| ۴) dependency-scan | exit 0 — ۹۰ فایل PHP، صفر تخلف (فقط Pure/App/Tests) |
| ۵) docs-api-check | exit 0 — ۳۳۴ سند، ۶۷۸ بلوک، ۳۴۵ فراخوانی بازتابی، **۱۸۱ use-resolved**، **۲۵ shadow-check**، صفر تخلف |
| ۵self) docs-api-check --self-test | exit 0 — هر سه فیکسچر دقیق کشف/عبور شدند |
| ۶) consistency-test | exit 0 — شمارش‌ها ↔ واقعیت (۸ ردیف reviews)، ۳۴۱ لینک INDEX، نسخه‌ها 1.3.0 |
| ۷) integration (MariaDB واقعی) | **PASS=7 FAIL=0** — شامل سناریوی wiring با کد واقعی اسکلت |

### بازتولیدپذیری از clone تازه (درخواست صریح نقد M1)
چک‌لیست اکنون در COMPLIANCE به‌عنوان ردیف صریح آمده: clone تازه → `setup-php-env.sh` → `setup-mariadb.sh` → `mariadb-start.sh` (provisioning خودکار) → `serve.sh` → `GET /users` با رندر واقعی → `POST /api/users` → **201** — بدون هیچ دستور دستی و بدون هیچ symlink. این نشست همین توالی را روی workspace فعلی (بدون `examples/skeleton-project/opt`) اجرا و تأیید کرد.

## ۶) پوشش نقد — جمع‌بندی

| وضعیت | شمار |
|---|---|
| یافته‌های M1 تا M6 | ۶/۶ رفع اجرایی |
| sweep هم‌الگو (M2-class) | ۸ سند |
| ارتقای درگاه‌ها | درگاه ۵ چهارلایه + self-test؛ درگاه ۷ + wiring |
| regression test جدید | ۶ بخش در smoke (M1/M5/M2-M3-M4/M6/wiring/دو گارد اصلاحی) |
| صداقت فرایند | سه موردِ گارد که حین اجرا FAIL دادند، با شواهد در بخش ۴ مستند شدند (الگوی N8+) |
