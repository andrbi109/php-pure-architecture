# نقد عمیق نسخه ۱.۱.۰ — راستی‌آزمایی اجرایی رفع F1–F27 و کاوش دوباره

**موضوع:** `php-pure-architecture` v1.1.0 (کامیت `8ffd3c2`، مخزن GitHub `andrbi109/php-pure-architecture`)
**نوع بررسی:** نصب و اجرا به‌عنوان Agent + راستی‌آزمایی نقشه‌ی رفع `reviews/fixes-applied-v1.1.0.md` + کشف یافته‌های جدید
**تاریخ:** ۲۰۲۶-۱۰-۰۸ · **متد:** clone واقعی، setup-php، setup-mariadb، هر ۶ درگاه کیفیت، اسکلت زنده با curl، probeهای مستقیم PHP، MariaDB 13.1 واقعی
**وضعیت کد مخزن:** دست‌نخورده — همه‌ی اصلاحات فقط در کپی‌های موقت `/tmp` انجام شده است.

---

## ۱. خلاصه‌ی اجرایی (Executive Summary)

نسخه ۱.۱.۰ پاسخی بسیار خوب به نقد v1.0.0 است: **۲۵ یافته از ۲۷ یافته را به‌صورت اجرایی و قابل‌تأیید رفع کرده است**، دو درگاه کیفیت جدید ساخته، ۸ تست رگرسیون برای باگ‌های خودِ نقد اضافه کرده، و پوشه‌ی `reviews/` را برای شفافیت commit کرده است. کیفیت پیام commit، نقشه‌ی رفع و COMPLIANCE به‌نحو چشمگیری صادقانه‌تر از نسخه قبل است و ادعای «۸ تست اسکلت: ۵ PASS + ۳ SKIP شفاف» دقیقاً با اجرای واقعی هم‌خوان است.

اما همین اجرای واقعی — این‌بار با **MariaDB واقعی** که در نقد قبلی انجام نشده بود و در نقد اول صراحتاً به‌عنوان نقطه‌کوری خودِ منتقد هم یادآوری شد — نشان داد که **مسیر دیتابیس اسکلت هنوز به‌صورت end-to-end کار نمی‌کند**، در سه لایه‌ی مستقل:

1. شرط `is_file($sock)` روی Unix socket همیشه `false` است (باید `file_exists` باشد)؛
2. کلاس `Pure\Db\PDOFactory` در زیرمجموعه‌ی vendored اسکلت کپی نشده است (اگر شرط اول هم درست بود، Fatal در `catch (\Throwable)` بلعیده می‌شد)؛
3. `UserRepository::save()` آرایه‌ی mapping خودش (`$data`) را می‌سازد و **دور می‌ریزد** و entity خام را به `insert()` می‌دهد؛ `dehydrate()` کلیدهای camelCase تولید می‌کند و INSERT روی همه‌ی گویش‌ها با `1054 Unknown column 'createdAt'` شکست می‌خورد (پاسخ زنده: HTTP 500).

نکته‌ی مهم: هر سه باگ **پیش‌موجود** هستند (در v1.0.0 هم دقیقاً همین‌ها وجود دارد) و رگرسیونِ v1.1.0 نیستند؛ اما چون درگاه‌های کیفیت هیچ مسیر write واقعی به دیتابیس را اجرا نمی‌کنند، از دید «۶/۶ درگاه سبز» نامرئی می‌مانند. این همان خانواده‌ی نقصی است که F19 بود (تستی که اجرا نمی‌شود)، این‌بار یک لایه پایین‌تر: **مسیری که هیچ‌گاه اجرا نمی‌شود و هیچ درگاهی هم آن را اجرا نمی‌کند.**

در مجموع: **۲۶ اصلاح تأیید شد، ۱ اصلاح جزئی است (F21)، و ۹ یافته‌ی جدید (N1–N9) کشف شد** که سه مورد آن شدت بالا و دو مورد متوسط است. امتیاز کلی مخزن از حدود ۶٫۵/۱۰ در v1.0.0 به حدود **۸٫۲/۱۰** در v1.1.0 رسیده است؛ مسیر رسیدن به ۹+ با سه اصلاح خطی (حدود ۱۰ خط کد) و یک درگاه انتگراسیون دیتابیس باز است.

---

## ۲. تجربه‌ی نصب و اجرا (به‌عنوان Agent)

### ۲.۱ محیط

| گام | نتیجه | جزئیات |
|---|---|---|
| `bash scripts/setup-php-env.sh` | ✅ یک‌بار، بدون خطا | PHP 8.4.23 استاتیک، ۶۲ اکستنشن، در `bin/php` |
| `bash scripts/setup-mariadb.sh` | ✅ نصب | MariaDB 13.1.2 در فضای کاربر، datadir آماده |
| `bash scripts/mariadb-start.sh` | ⚠️ نیمه‌کاره | دیمن بالا می‌آید؛ اما «تأیید» و پیام راهنما گمراه‌کننده است (→ N6) |
| `bin/php scripts/verify-php-env.php` | ✅ exit 0 | درگاه ۱ |

خطای کاربر من (اجرای `verify-php-env.php` با bash و صدازدن `php` بدون مسیر مطلق) یادآور خوبی بود که هشدار خود مخزن — «همیشه با مسیر مطلق `bin/php` صدا بزن» — در SKILL.md صادقانه درج شده و اجرا را هم نجات داد.

### ۲.۲ هر شش درگاه کیفیت (ادعا در fixes-applied ↔ واقعیت اجرا)

| درگاه | ادعای مخزن | نتیجه‌ی اجرای من | هم‌خوان؟ |
|---|---|---|---|
| ۱) verify-php-env | exit 0 | exit 0 | ✅ |
| ۲) smoke-test | 18/18 | `PASS=18 FAIL=0`، exit 0 | ✅ |
| ۳) security-audit | صفر تخلف | صفر تخلف، exit 0 | ✅ |
| ۴) dependency-scan | صفر تخلف | صفر تخلف، exit 0 | ✅ |
| ۵) docs-api-check (جدید) | صفر الگوی موهومی | صفر تخلف؛ خروجی حتی فهرست دقیق الگوهای F1 را نشان می‌دهد | ✅ |
| ۶) consistency-test (جدید) | شمارش ↔ واقعیت، نسخه‌ها 1.1.0 | صفر مشکل؛ چهار سند نسخه 1.1.0 | ✅ |

### ۲.۳ اسکلت زنده (HTTP واقعی با curl)

| درخواست | نتیجه | ارزیابی |
|---|---|---|
| `GET /` | 200 | ✅ |
| `GET /users` (بدون DB) | 200 با پیام شفاف «دیتابیس در دسترس نیست» | ✅ graceful درست |
| `GET /nope` | 404 JSON | ✅ — اما بدون هدرهای امنیتی (→ N4) |
| `HEAD /` | **404** | ⚠️ Router فقط GET دارد؛ HEAD نگاشت نمی‌شود (→ N4) |
| `POST /api/users` بدون session | 503 `db_unavailable` | ✅ طبق طراحی CSRF (OWASP: بدون ambient credential عبور مجاز) |
| `POST /api/users` **با DB واقعی** | **500** و **لو رفتن متن SQLSTATE در بدنه** | ❌ باگ save() (→ N3، N8) |
| هدرهای امنیتی روی 200 | ۵ هدر (CSP، nosniff، frame-options، referrer، permissions)؛ HSTS شرطی https | ✅ منطق ۶/۶ درست است |
| `X-Powered-By: PHP/8.4.23` | هنوز ارسال می‌شود | ⚠️ (→ N5) |

### ۲.۴ TestRunner اسکلت (F19)

اجرا: `bin/php scripts/test-runner.php` در اسکلت →

```
Tests: 8 | Passed: 5 | Failed: 0 | Skipped: 3
~ UserRepositoryTest::testInsertAndFindRoundtripWithEnumCasting — pdo_sqlite در بیلد استاتیک غایب است
```

**F19 واقعاً و به‌درستی رفع شده:** بازگشتی است (`tests/Unit/UserRepositoryTest.php` کشف می‌شود)، SKIP وضعیت مجزا و دلیل صادقانه دارد، و گزارش «Tests/Passed/Failed/Skipped» است. همین گزارش شفاف، صادقانگیِ کل زنجیره را بالاتر می‌برد — چون اگر تست‌های DB-related skip نمی‌شدند، باگ N3 در همین نقطه خودش را نشان می‌داد.

### ۲.۵ bootstrap-project (F2)

`bin/php scripts/bootstrap-project.php --target=/tmp/my-app --arch=mvc --name=MyApp`:

- ✅ دایرکتوری‌های معماری واقعاً ساخته می‌شوند (`Controllers/Models/Repositories/Support/views`) — F2 رفع شده.
- ✅ یادداشت صادقانه درباره‌ی `--name` درج شده و فایل `config/.project-name` واقعاً `MyApp` را دارد.
- ✅ namespace به `MyApp\` بازنویسی می‌شود و TestRunner پروژه‌ی bootstrapped شده هم اجرا می‌شود (۸ تست: ۵/۳).
- ✅ `PDOFactory.php` در پروژه‌ی bootstrapped **دوازده کلاس Db را کامل کپی می‌کند** — متضادِ اسکلت نمونه که کپی نکرده (→ N2؛ ناسازگاری دو وسیله‌ی تحویل).

---

## ۳. ماتریس راستی‌آزمایی F1–F27

هر ردیف با اجرا یا بازرسی مستقیم کد تأیید شده است، نه با خواندن ادعا.

| ID | ادعای مخزن | وضعیت واقعی | شواهد اجرایی من |
|---|---|---|---|
| F1 | sweep سندها + درگاه ۵ | ✅ **تأیید** | grep دستی هر ۹ امضای موهومی در recipes/core = صفر؛ درگاه ۵ exit 0 (→ اما N7 درباره‌ی سقف پوشش درگاه) |
| F2 | mkdir معماری + یادداشت --name | ✅ **تأیید** | اجرای واقعی bootstrap؛ دایرکتوری‌ها ساخته شد |
| F3 | هشدار LazyPDO در C-12 | ✅ **تأیید** | جدول مقایسه‌ی سند، ردیف «با type-hint \\PDO سازگار نیست» |
| F4 | EntityHydrator تک‌تعریف | ✅ **تأیید** | `grep -rln "class EntityHydrator" scaffolds/` → فقط hydrator.php |
| F5 | توصیف frontmatter صادقانه | ✅ **تأیید** | «production-oriented … security baseline» در SKILL.md و manifest |
| F6 | شماره‌گذاری ۱۶+۱ | ✅ **تأیید** | درگاه ۶ exit 0 |
| F7 | flushPrefix با کلید در payload | ✅ **تأیید** | smoke: «FileCache flushPrefix انتخابی (رفع F7)» PASS |
| F8 | autowire نام‌محور + default | ✅ **تأیید** | smoke: «Container autowire با default بدون‌تایپ» PASS |
| F9 | حذف declare دوباره + چک audit | ✅ **تأیید** | اسکن مکانیکی scaffolds: صفر تکراری |
| F10 | e_url درست | ✅ **تأیید** | بازرسی کد helpers + smoke |
| F11 | سایه‌متغیر/property | ✅ **تأیید** | بازرسی router/error-handler |
| F12 | CsrfMiddleware + اتصال اسکلت | ✅ **تأیید** | smoke: 419 توکن غلط / 200 توکن درست / GET عبور / null-provider عبور (OWASP)؛ اسکلت زنده: POST بدون session → طراحی‌درست |
| F13 | redirect دستی + allowlist هر hop؛ STARTTLS الزامی | ✅ **تأیید** | smoke: file:// مسدود؛ کد: `stream_socket_enable_crypto` + throw اگر EHLO بدون STARTTLS؛ hop-by-hop re-check |
| F14 | recovery ARGON2ID + verify($period) | ✅ **تأیید** | smoke PASS |
| F15 | whitelist سخت QueryBuilder | ✅ **تأیید** | smoke PASS |
| F16 | قفل-اول RateLimiter | ✅ **تأیید** | smoke PASS |
| F17 | ۶ هدر، HSTS شرطی | ✅ **تأیید** | زنده: ۵ هدر روی HTTP، HSTS فقط https — منطق درست |
| F18 | حذف sid_length منسوخ | ✅ **تأیید** | grep صفر؛ کامنت توضیحی در session.php |
| F19 | TestRunner بازگشتی + SKIP مجزا | ✅ **تأیید** | اجرا: 8 تست، 5/3 شفاف با دلیل |
| F20 | حذف vendor dead-check + ۲ درگاه | ✅ **تأیید** | درگاه ۴ exit 0؛ درگاه‌های ۵ و ۶ واقعاً کار می‌کنند |
| F21 | UserStatus فایل مستقل + DDL دوزبانه + createTable('mysql') | ⚠️ **جزئی** | فایل موجود و autoload می‌شود؛ DDL مذکرون‌شده روی MariaDB 13.1 واقعی `CREATE TABLE OK` داد؛ **اما شاخه‌ی MariaDB به‌دلیل N1/N2 هرگز اجرا نمی‌شود و save() با N3 می‌شکند** |
| F22 | تست معماری namespace | ✅ **تأیید** | smoke PASS |
| F23 | ۸ تست رگرسیون | ✅ **تأیید** | smoke از ۵ به ۱۸ رسید؛ هر ۸ مورد به رفع‌ها ارجاع نام‌دار دارند |
| F24 | serve.sh fallback | ✅ **تأیید** | اجرا: پیام fallback درست + راهنمای DOCROOT |
| F25 | لینک INDEX + مرتب‌سازی MATRIX | ✅ **تأیید** | درگاه ۶ exit 0 |
| F26 | پاک‌سازی زائد | ✅ **تأیید** | diff با v1.0.0: `docs/04-core-components/data/missing` حذف شده |
| F27 | آرتیفکت نقد در reviews/ | ✅ **تأیید** | سه فایل critique/probe-log/fixes-applied در مخزن |

**جمع:** ۲۶ تأیید کامل، ۱ جزئی (F21)، صفر ادعای دروغ. نقشه‌ی رفع در تمام ۲۷ ردیف دقیق و هم‌خوان با واقعیت است — این خودش الگوی خوبی برای پاسخ به نقد است.

---

## ۴. یافته‌های جدید (N1–N9) با شواهد اجرا

### N1 — شدت بالا: شرط `is_file($sock)` مسیر MariaDB اسکلت را کور کرده است

`skeleton-project/src/routes.php:26`:

```php
if (is_file($sock) && class_exists(PDO::class)) {
```

**شواهد:** `bin/php -r "var_dump(is_file('…/mysql.sock'), file_exists('…/mysql.sock'));"` → `bool(false)` / `bool(true)` / `filetype = "socket"`. یک Unix socket فایل معمولی نیست؛ `is_file` همیشه false برمی‌گرداند. نتیجه: شاخه‌ی MariaDB — همان شاخه‌ای که رفع F21 برایش DDL مذکرون‌شده نوشته — **در هر نصب تازه، هرگز اجرا نمی‌شود.** اصلاح: یک کلمه (`file_exists`). این باگ در v1.0.0 هم بوده و در نقد قبلی از چشم من نیز گذشته است؛ اجرای واقعی با MariaDB آن را آشکار کرد.

### N2 — شدت بالا: `PDOFactory` در زیرمجموعه‌ی vendored اسکلت وجود ندارد

اسکلت فقط ۱۲ فایل Pure را داخل خودش کپی کرده و `Pure/Db/` اسکلت فقط `EntityHydrator.php` و `EntityRepository.php` را دارد؛ اما `routes.php` خط ۱۰ `use Pure\Db\PDOFactory;` و در شاخه‌ی MariaDB `PDOFactory::mariadbViaSocket(...)` صدا می‌زند. اگر شاخه رسید (با اصلاح N1)، `Error: Class "Pure\Db\PDOFactory" not found` رخ می‌دهد که `catch (\Throwable) { return null; }` آن را بی‌صدا می‌بلعد — پیام به کاربر همان «دیتابیس در دسترس نیست» است و علت واقعی در لاگ هم نیست. **ناسازگاری درونی:** `bootstrap-project.php` (خط ۹۳) همین کلاس را کپی می‌کند؛ اسکلت نمونه چنین نکرده است. اصلاح: افزودن یک خط به فهرست vendored اسکلت.

### N3 — شدت بالا: `save()` همه‌ی INSERTها را روی همه‌ی گویش‌ها می‌شکند

`UserRepository::save()`:

```php
$data = [ 'name' => $user->name, … 'created_at' => $user->createdAt->format('Y-m-d H:i:s') ];
if ($user->id > 0) { $this->update($user->id, $data); return $user->id; }
return (int) $this->insert($user);   // ← $data دور ریخته شد؛ entity خام پاس داده می‌شود
```

`EntityRepository::insert()` → `dehydrate()` → `(array) $entity` → کلیدهای camelCase (`createdAt`) → SQL:

```
SQLSTATE[42S22]: Column not found: 1054 Unknown column 'createdAt' in 'INSERT INTO'
```

**شواهد اجرا:** پس از ساخت دستی جدول روی MariaDB 13.1 (`createTable('mysql')` → موفق)، `save()` → PDOException؛ پاسخ زنده‌ی HTTP: **500**. این باگ مسیر sqlite را هم می‌شکند (شکست مستقل از گویش است) و در v1.0.0 هم بود. دو نکته‌ی آموزشی: (۱) mapping درست دقیقاً همان‌جا که لازم بود نوشته شده و در خط بعد دور ریخته می‌شود — نشانه‌ی نبودِ یک تست انتگراسیون write؛ (۲) نقد قبلی من هم این را ندیده بود چون MariaDB را اجرا نکرده بودم — درس تکراری: «مسیر write بدون دیتابیس واقعی، مسیر تست‌نشده است.»

### N4 — شدت متوسط: 404/405 و HEAD از خط پایه‌ی امنیتی می‌گذرند

`index.php` برای `match === null` و `method_not_allowed` پاسخ را **بیرون از pipeline** می‌سازد و می‌فرستد. شواهد زنده:

- `GET /nope` → 404 بدون CSP/nosniff/frame-options (در حالی که 200 همان‌ها را دارد).
- `HEAD /` → **404** (Router فقط GET ثبت کرده؛ HEAD باید به GET fallback کند یا صریحاً ثبت شود).

در برنامه‌های واقعی، 404 پرترافیک‌ترین پاسخ خطاست و دقیقاً همان‌جایی است که اسکنرها و کاربران می‌بینند. اصلاح: عبور دادن 404/405 از pipeline یا افزودن هدرها در خود Response، و پشتیبانی HEAD در Router.

### N5 — شدت کم‌متوسط: `X-Powered-By: PHP/8.4.23` هنوز لو می‌رود

پاسخ زنده: `X-Powered-By: PHP/8.4.23`. چون مخزن «خط پایه‌ی امنیتی ۶/۶ هدر» را می‌فروشد، حذف این هدر (`header_remove('X-Powered-By')` در SecurityHeadersMiddleware) با روایت سازگارتر است و هزینه‌ای ندارد.

### N6 — شدت متوسط: زنجیره‌ی راه‌اندازی MariaDB برای کاربر تازه به مقصد نمی‌رسد

سه زیربخش، همه با اجرا تأیید شد:

1. **Ping توخالی:** `mariadb-admin ping` حتی روی `Access denied` کد 0 می‌دهد (اجرای مستقیم: `exit=0` در حالی که stderr می‌گفت «Access denied for user 'z'»). پس شرط readiness در `mariadb-start.sh` عملاً هیچ چیز را اثبات نمی‌کند و پیام «موفقیت» گمراه‌کننده است.
2. **هیچ provisioning کاربری نیست:** `CREATE USER`/`CREATE DATABASE` در هیچ اسکریپت و هیچ سند محیطی نیست؛ `mysql.user` فقط root دارد. راهنمای خود اسکریپت (`mariadb -u $(id -un)`) و کد اسکلت (`username => get_current_user()`) هر دو برای کاربر تازه با `1045 Access denied` می‌میرند. من برای ادامه‌ی آزمایش ناچار شدم دستی `CREATE USER 'z'@'localhost' IDENTIFIED VIA unix_socket; CREATE DATABASE skeleton; GRANT …` اجرا کنم.
3. **نتیجه:** مسیر MariaDB نه‌تنها در کد اسکلت بلکه در مستندات محیط هم «مونت‌نشده» است؛ رفع F21 در سطح DDL درست است اما در چرخه‌ی نصب→اجرا به کاربر واقعی نمی‌رسد.

اصلاح پیشنهادی: در `mariadb-start.sh` پس از readiness، دو دستور CREATE USER/CREATE DATABASE idempotent اجرا شود و readiness با `mariadb -e 'SELECT 1'` سنجیده شود نه ping.

### N7 — شدت کم: درگاه ۵ blocklist است، نه whitelist

`docs-api-check.php` نُه الگوی regexِ «شناخته‌شده‌ی موهومی» را می‌کَند. این برای جلوگیری از بازگشت F1 عالی است، اما توهم‌های جدید (`Request->post('x')`، `PDOFactory::oracle()`، امضای با پارامتر اشتباه) را نمی‌گیرد؛ و فقط `docs/` و `references/` را اسکن می‌کند (ADR، templates، README بیرون از پوشش‌اند). ارتقای مرحله‌ی بعد: استخراج فراخوانی‌های متد از بلوک‌های php و راستی‌آزمایی با بازتاب (token/reflection) روی کلاس‌های واقعی scaffolds — «هر فراخوانی باید در کد واقعی تعریف داشته باشد».

### N8 — شدت کم: پیش‌فرضِ 500 در اسکلت با debug=true و درز متن SQL

پاسخ زنده‌ی POST با DB: بدنه‌ی 500 شامل `SQLSTATE[42S22]: … @ /tmp/skel/src/Pure/Db/EntityRepository.php:45`. کامنت اسکلت درست می‌گوید «در production: false»، اما اسکلت «الگوی مرجع» است؛ الگوی مرجع بهتر است پیش‌فرضِ امن (debug از env، بدنه‌ی عمومی، جزئیات فقط در لاگ) را نشان دهد تا هر پروژه‌ی تولیدی از روی آن، به‌صورت پیش‌فرض امن به دنیا بیاید.

### N9 — شدت اطلاعاتی: لبه‌ی CSRF با provider null

طراحی فعلی درست و هم‌خوان با OWASP است (بدون ambient credential، POST عبور می‌کند و smoke هم همین را pin کرده). اما لبه‌ی «session فعال است ولی هنوز توکنی در آن نیست» (مثلاً session fixation پیش از اولین GET) عبور می‌دهد؛ یک کامنت دفاعی یا «generate-on-first-request» در Provider نمونه‌ی اسکلت، این لبه را می‌بندد.

---

## ۵. تحلیل ریشه‌ای: درگاه‌ها سبزند، اما مسیر write هنوز مونت‌نشده است

الگوی مشترک بین v1.0.0 (F19، F21) و v1.1.0 (N1، N2، N3) یک چیز است و ارزش گذاشتن در قلب نقشه‌ی راه بعدی را دارد:

> **هر مسیری که در هیچ درگاهی اجرا نمی‌شود، مستقل از کیفیت کدش، «تأییدنشده» است — و تجربه نشان داده بخشی از این مسیرها واقعاً خراب است.**

۶ درگاه فعلی همگی اشباعِ سطح واحد (unit) و سطح سند هستند؛ هیچ درگاهی سطح انتگراسیون ندارد (اتصال به DB واقعی، INSERT/SELECT چرخه‌ی کامل، hydrate enum از ردیف واقعی). دو اصلاح ارزان برای بستن این کلاس از نقص برای همیشه:

1. **درگاه انتگراسیون SQLite-در-حافظه:** بیلد استاتیک `pdo_sqlite` ندارد، ولی `sqlite3` فایل‌محور از مسیر PHP استاندارد در دسترس نیست؟ حتی اگر PDO نبود، می‌توان با `setup-php-env.sh` یک بیلد جایگزین با pdo_sqlite دانلود کرد یا درگاه را با MariaDB راه‌اندازید (اسکریپت mariadb-start موجود است) — یک `tests/integration-test.php` که: MariaDB را استارت می‌کند، کاربر/db را idempotent می‌سازد، `save()` و `all()` و `findActive()` و hydrate enum را روی داده‌ی واقعی اجرا می‌کند، و روی هر 500 خطا exit 1 می‌دهد. با همین درگاه، N1/N2/N3 هر سه در CI آشکار می‌شدند.
2. **قانون COMPLIANCE صادقانه‌تر:** ردیف «تست اسکلت» الان دقیق است (۵ PASS + ۳ SKIP شفاف)، اما یک ردیف «مسیر write با DB واقعی: اجرا شد/نشد» به خواننده می‌گوید کدام قابلیت واقعاً end-to-end تأیید شده است. صداقت مخزن الان سطح خوبی است؛ این ردیف آن را از «صادق درباره‌ی تست‌ها» به «صادق درباره‌ی قابلیت‌ها» ارتقا می‌دهد.

---

## ۶. آنچه در v1.1.0 واقعاً خوب شد (و باید الگو بماند)

- **نقشه‌ی رفع ۲۷/۲۷ دقیق:** در هیچ ردیفی از `fixes-applied-v1.1.0.md` ادعایی نیافتم که با واقعیت کد یا اجرا نخواند. این الگوی پاسخ به نقد است.
- **رگرسیون-محوری:** ۸ تست جدید دقیقاً به IDهای نقد ارجاع دارند («رفع F7»، «رفع F15»…)؛ هر باگِ آینده‌ای که بخواهد برگردد، باید با اسم نقدی‌اش از درگاه ۲ رد شود.
- **صادقانگی SKIP:** به‌جای پنهان‌کردن، سه تست DB-related با دلیل مشخص skip می‌شوند و گزارش «Tests/Passed/Failed/Skipped» است.
- **درگاه‌های فراتر از نقد:** درگاه ۵ و ۶ فقط برای «رفع نقص» نیستند؛ guardrails دائمی مستندات و نسخه‌اند.
- **شفافیت آرتیفکت:** commit کردن خودِ نقد و probe-logها در `reviews/` جسارت و اعتمادسازی است؛ مخازنی که نقد را حذف می‌کنند معمولاً ضعیف‌تر تکرار می‌شوند.

---

## ۷. نقشه‌ی راه به‌روزشده (فقط سه لایه، کوتاه)

### فاز ۱ — پایدارسازی (حدود ۱ روز؛ هر مورد خطی است)

| # | اصلاح | حجم | Severity |
|---|---|---|---|
| N1 | `is_file($sock)` → `file_exists($sock)` در `skeleton-project/src/routes.php` | ۱ کلمه | بالا |
| N2 | افزودن `'pdo-factory.php' => 'Pure/Db/PDOFactory.php'` به فهرست vendored اسکلت (هم‌تراز bootstrap) | ۱ خط | بالا |
| N3 | `save()`: یا `insert()` آرایه بپذیرد و `insert($data)` صدا شود، یا در `UserRepository` متد `dehydrate` را override کنید تا mapping شما را برگرداند | ~۵ خط | بالا |
| N4 | عبور 404/405 از pipeline + fallback HEAD→GET در Router | ~۱۵ خط | متوسط |
| N6 | provisioning idempotent کاربر/db در `mariadb-start.sh` + readiness با `mariadb -e 'SELECT 1'` به‌جای ping | ~۱۰ خط bash | متوسط |
| N5 | `header_remove('X-Powered-By')` در SecurityHeadersMiddleware | ۱ خط | کم |
| N8 | پیش‌فرض امن ErrorHandler در اسکلت (debug از env) | ~۵ خط | کم |

### فاز ۲ — درگاه انتگراسیون (۱–۲ روز)

- `tests/integration-test.php`: MariaDB sandbox → provisioning → چرخه‌ی کامل save/list/findActive/hydrate-enum → exit code واقعی؛ در COMPLIANCE یک ردیفِ صادقانه‌ی «مسیر write با DB واقعی».
- ارتقای درگاه ۵ از blocklist به whitelist بازتابی روی API واقعی scaffolds (N7).

### فاز ۳ — پالایش (اختیاری)

- کامنت/تقویت لبه‌ی provider-null در CSRF (N9).
- یکسان‌سازی دو وسیله‌ی تحویل (bootstrap ↔ skeleton) با یک تست هم‌خوانی «هر use ای که routes.php دارد باید در vendored list باشد».

---

## ۸. کارنامه‌ی نهایی

| محور | v1.0.0 | v1.1.0 | حرکت |
|---|---|---|---|
| توهم API در مستندات | بحرانی (F1) | رفع‌شده + درگاه محافظ | ⬆⬆ |
| تست‌پذیری | فریبنده (F19) | بازگشتی، SKIP شفاف، ۱۸ تست رگرسیون | ⬆⬆ |
| امنیت scaffoldها | ۶ نکته (F12–F18) | همگی رفع، ۶/۶ هدر، STARTTLS، ARGON2ID، whitelist | ⬆⬆ |
| اجرای end-to-end اسکلت | مسیر DB مونت‌نشده | مسیر DB هنوز مونت‌نشده (N1/N2/N3) | ➡ |
| صادقانگی ادعاها | ناهم‌خوانی‌های چندگانه | نقشه‌ی رفع و COMPLIANCE دقیق | ⬆⬆ |
| شفافیت فرایند | بدون آرتیفکت نقد | reviews/ + probe-log | ⬆ |

**امتیاز: ۸٫۲/۱۰.** سه اصلاح خطی فاز ۱ + درگاه انتگراسیون فاز ۲، مخزن را در جایگاهی می‌نشاند که ادعای «production-oriented با خط پایه‌ی امنیتی» نه‌تنها در سند بلکه در اجرای واقعی هم قابل‌اتکا باشد. پیشنهاد من برای گام بعدی دقیقاً همان است که خود مخزن در فلسفه‌اش اعلام می‌کند: «هر فراخوانی باید در کد واقعی تعریف داشته باشد؛ هر قابلیتی باید در درگاهی اجرا شود» — این‌بار شامل مسیر write اسکلت.

---

*این نقد مکمل `reviews/critique-v1.0.0.md` است و همه‌ی شواهد آن با اجرای واقعی در همین نشست تولید شده‌اند (گیت‌ها، curl، TestRunner، MariaDB 13.1، probeهای مستقیم). کد مخزن در هیچ نقطه‌ی این بررسی تغییر نکرده است.*
