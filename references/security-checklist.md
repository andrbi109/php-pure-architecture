# راهنمای ارجاعی: چک‌لیست امنیتی (نسخه‌ی کوتاه)

این فایل ورودی سریع ایجنت‌ها است؛ نسخه‌ی کامل: `SECURITY-CHECKLIST.md` (ریشه) و اسناد `docs/05-security/` (S-01 تا S-52).

## پنج خط پایه‌ی غیرقابل‌معامله
1. **دیتابیس**: فقط Prepared Statement؛ نام جدول/ستون با whitelist (S-22).
2. **خروجی HTML**: همیشه `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')`؛ JSON با فلگ‌های امن (S-23).
3. **CSRF**: توکن امضاشده با HMAC + `hash_equals` (S-24، `scaffolds/csrf.php`).
4. **رمز/تصادف**: `password_hash(PASSWORD_ARGON2ID)`؛ فقط `random_bytes`/`random_int` (S-16، S-21).
5. **توابع ممنوع**: `eval/exec/shell_exec/system/passthru/proc_open/popen` — audit با `bin/php tests/security-audit.php`.

## چک‌لیست سریع (قبل از هر تحویل)
| # | آیتم | سند |
|---|---|---|
| 1 | ورودی‌ها با Validator/DTO؛ بدون Mass Assignment | S-36 |
| 2 | IDOR: هر Query Scoped به مالکیت | S-37 |
| 3 | Session: strict mode + regenerate پس از Login + کوکی سخت | S-39 |
| 4 | هدرهای امنیتی روی همه‌ی پاسخ‌ها + CSP | S-41، S-42 |
| 5 | آپلود: finfo + خارج webroot + نام تصادفی | S-30 |
| 6 | Secretها در `.env` خارج webroot با chmod 600 | S-43 |
| 7 | لاگ امن: بدون رمز/توکن، ضد Log Injection | S-48 |
| 8 | Error در Production فقط Error ID + پیام عمومی | S-47 |
| 9 | Rate Limit روی Login/Reset/API | S-09، C-50 |
| 10 | `bin/php tests/security-audit.php` و `bin/php scripts/scan-dependencies.php` هر دو سبز | T-35 |

## درِ تصمیم شورای امنیتی
هر تخلف = توقف تحویل (AGENTS.md §2). برای Featureهای جدید یک Threat Modeling سبک STRIDE اجرا شود (S-49) و تست امنیتی حداقلی نوشته شود (T-32).
