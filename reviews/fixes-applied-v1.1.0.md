# نقشه‌ی رفع نقد v1.0.0 → نسخه 1.1.0 (Fixes Applied)

هر یافته‌ی نقد (F1 تا F27) با رفع اجرایی آن در همین مخزن. شواهد اجرا: [probe-log-v1.0.0.md](probe-log-v1.0.0.md) · متن کامل نقد: [critique-v1.0.0.md](critique-v1.0.0.md)

| شناسه | شدت | رفع اعمال‌شده | فایل(های) تغییریافته |
|---|---|---|---|
| **F1** | بحرانی | sweep کامل recipeها و سندها: امضاها به APIهای واقعی (`PDOFactory::fromConfig()`، `rules()/validate()/fails()`، `queryStr/queryInt`، `fromGlobals()`, `otpauthUrl/code/verify`) اصلاح شد + درگاه جدید `tests/docs-api-check.php` تا این مسیر دیگر باز نشود | ۲۳ سند در docs/ + درگاه ۵ |
| **F2** | بالا | حلقه‌ی mkdir بوت‌استرپ روی `array_keys($archDirs[$arch])` + یادداشت صادقانه درباره‌ی مختصات `--name` | scripts/bootstrap-project.php |
| **F3** | متوسط | هشدار صریح «LazyPDO با کامپوننت‌های تایپ‌دار PDO سازگار نیست» در سند C-12 (مسیر مستندشده به‌جای رفرکت بزرگ interface) | docs/04-core-components/data/12-pdo-connection-factory.md |
| **F4** | متوسط | حذف تعریف دوم EntityHydrator از repository.php — فقط hydrator.php منبع است؛ اسکلت فایل EntityHydrator.php گرفت | scaffolds/repository.php + اسکلت |
| **F5** | پایین | توصیف frontmatter به «production-oriented + security baseline» اصلاح شد (صداقت ادعا) | SKILL.md، manifest.json |
| **F6** | پایین | عددگذاری هم‌خوان شد: «۱۶ سبک + ۱ کاتالوگ = ۱۷ سند» در MATRIX/INDEX/selection guide؛ ماتریس دقیقاً A-01..A-16 | ARCHITECTURE-MATRIX.md، INDEX.md، references/ |
| **F7** | بالا | flushPrefix حالا کلید اصلی داخل payload را فیلتر می‌کند (sha1 پیشوندی نیست) + regression test | scaffolds/cache.php، smoke-test |
| **F8** | بالا | autowire نگاشت نام‌محور با ReflectionParameter — مقدار پیش‌فرض و Union حل می‌شوند + regression test | scaffolds/container.php، smoke-test |
| **F9** | متوسط | حذف declare دوم در ۸ فایل + چک `duplicate_declare` به security-audit | ۸ فایل + tests/security-audit.php |
| **F10** | متوسط | e_url سه‌نقطه‌ی مرده حذف؛ escape درست attribute با حفظ ساختار URL | examples/…/helpers.php |
| **F11** | پایین | سایه‌متغیر `$m2` → `$matches`؛ `$lastErrorId` به بالای کلاس منتقل شد | scaffolds/router.php، error-handler.php + اسکلت |
| **F12** | بالا | `CsrfMiddleware` آماده در pipeline + اتصال به front controller اسکلت؛ `store()` یک‌بار json() parse + try/catch → 400 | scaffolds/pipeline.php، اسکلت index.php/UserController |
| **F13** | بالا | HttpClient: redirect دستی با re-check allowlist در هر hop + مسدودسازی scheme (file/phar/…) + PROTOCOLS محدود؛ Mailer: STARTTLS با `stream_socket_enable_crypto` — با credential پیش‌فرض الزامی | scaffolds/http-client.php، mailer.php |
| **F14** | بالا | recovery codes با `password_hash(ARGON2ID)` + `verifyRecoveryCode()`؛ `verify()` پارامتر `$period` گرفت + regression test | scaffolds/totp.php، smoke-test، سندهای S-06/R-20 |
| **F15** | متوسط | `assertCol` به whitelist سخت `[A-Za-z0-9_*]` + مسیر صریح `assertExpression` با مسدودسازی DML/کامنت؛ whereRaw/join/table هم enforce + regression test | scaffolds/query-builder.php، smoke-test |
| **F16** | متوسط | FileRateLimiter: قفل قبل از خواندن (read-modify-write در بخش بحرانی) + remaining/retryAfter/clear زیر قفل اشتراکی + regression test | scaffolds/rate-limiter.php، smoke-test |
| **F17** | متوسط | SecurityHeadersMiddleware: ۶ هدر از ۶ — CSP پیش‌فرض محتاط + HSTS فقط روی https | scaffolds/pipeline.php، smoke-test |
| **F18** | پایین | `sid_length` حذف (deprecated در 8.4) با یادداشت | scaffolds/session.php |
| **F19** | بحرانی | TestRunner بازگشتی (RecursiveDirectoryIterator) + وضعیت مجزای SKIP با `SkipTestException` + شمارش Skipped در گزارش؛ ادعای COMPLIANCE اصلاح شد | scaffolds/test-runner.php، اسکلت، COMPLIANCE.md |
| **F20** | متوسط | dead check پوشه‌ی vendor حذف/اصلاح + دو درگاه جدید: docs-api-check و consistency-test (شمارش‌های RULES ↔ واقعیت + لینک INDEX + هم‌خوانی نسخه) | scripts/scan-dependencies.php، tests/ |
| **F21** | بالا | `UserStatus` به فایل خودش (`src/App/Models/UserStatus.php`)؛ DDL دوزبانه (sqlite/mysql) و `createTable('mysql')` در شاخه‌ی MariaDB صدا زده می‌شود | اسکلت: User.php، UserRepository.php، routes.php |
| **F22** | متوسط | تست معماری namespace (فقط Pure/App/Tests) به smoke-test اضافه شد | tests/smoke-test.php |
| **F23** | متوسط | ۸ regression test جدید برای باگ‌های همین نقد (F7/F8/F13/F14/F15/F16/F17/F22) | tests/smoke-test.php |
| **F24** | بالا | serve.sh در نبود public/ به اسکلت نمونه fallback می‌کند + پیام راهنما | scripts/serve.sh |
| **F25** | متوسط | لینک شکسته INDEX.md ترمیم؛ COMPONENTS-MATRIX مرتب‌سازی شد (C-01…C-66) | INDEX.md، COMPONENTS-MATRIX.md |
| **F26** | متوسط | پوشه‌های خالی/زائد پاک‌سازی (`data/missing`)؛ پوشه‌های دوتایی اسکلت بررسی و تأیید شدند | docs/04-core-components/data/ |
| **F27** | پایین | آرتیفکت نقد و probeها: همین پوشه‌ی reviews/ (critique + probe log + fixes applied) | reviews/ |

## وضعیت دروازه‌ها پس از رفع (v1.1.0)

| درگاه | نتیجه |
|---|---|
| verify-php-env | ✅ exit 0 |
| smoke-test | ✅ 18/18 PASS |
| security-audit | ✅ صفر تخلف (۸۹ فایل) |
| dependency-scan | ✅ صفر تخلف |
| docs-api-check (جدید) | ✅ صفر الگوی موهومی |
| consistency-test (جدید) | ✅ شمارش‌ها ↔ واقعیت |
| اسکلت (بازگشتی) | ✅ 8 تست: 5 PASS + 3 SKIP (شفاف) |
