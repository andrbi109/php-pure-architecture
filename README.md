# php-pure-architecture — مخزن معماری PHP خالص + مهارت قابل نصب برای ایجنت‌ها

مخزن واحد با دو نقش: (۱) **مستندات معماری و راهنماهای پیاده‌سازی** برای پروژه‌های PHP 8.x خالص؛ (۲) **مهارت (Skill) قابل نصب** برای ایجنت‌های هوش مصنوعی، شامل راه‌اندازی کامل محیط توسعه در sandbox بدون root.

> نویسنده و نگه‌دارنده: **Andrbi109** — پروفایل گیت‌هاب: [github.com/Andrbi109](https://github.com/Andrbi109)
>
> الگوبرداری‌شده از مخزن مرجع [php-zero-dep](https://github.com/andrbi102/php-zero-dep) با هم‌راستایی کامل در ساختار، اصول امنیتی، مدل افشای تدریجی و راه‌اندازی محیط.
>
> نسخه‌ی 1.1.0: نقد کامل v1.0.0 (۲۷ یافته) بررسی و رفع شد — شواهد در [reviews/](reviews/) و فهرست رفع‌ها در [reviews/fixes-applied-v1.1.0.md](reviews/fixes-applied-v1.1.0.md).
>
> نسخه‌ی 1.2.0: نقد عمیق v1.1.0 (یافته‌های N1 تا N9 + فازهای نقشه‌ی راه) بررسی و رفع شد؛ درگاه هفتم (انتگراسیون DB واقعی) اضافه شد — [reviews/fixes-applied-v1.2.0.md](reviews/fixes-applied-v1.2.0.md).
>
> نسخه‌ی 1.3.0: نقد عمیق v1.2.0 (یافته‌های M1 تا M6) بررسی و رفع شد؛ وایرینگ socket اسکلت (db-connection.php + MARIADB_SOCK)، درگاه ۵ چهارلایه با self-test و سناریوی wiring در درگاه ۷ — [reviews/fixes-applied-v1.3.0.md](reviews/fixes-applied-v1.3.0.md).

## نمای کلی (Overview)
| بخش | محتوا |
|---|---|
| `SKILL.md` | نقطه‌ی ورود مهارت: frontmatter + Step 0 (Pre-Flight) + گردش کار ۱۲ فازی |
| `manifest.json` | فراداده برای کشف/نصب خودکار |
| `AGENTS.md` | قواعد سازمانی، نقش‌ها، شوراها با وتوی امنیتی مطلق |
| `RULES.json` | منبع واحد حقیقت: شمارش‌ها، مجوزها، پیکربندی |
| `MCP.md` | پروتکل ضدتوهم API |
| `docs/` | ۳۰۳ سند در ۱۱ دسته (معماری، زبان، ساختار، کامپوننت، امنیت، عملکرد، تست، دیپلوی، الگوها، Recipe، overview) |
| `scaffolds/` | ۴۲ فایل PHP خودکفا آماده‌ی کپی |
| `scripts/` | ۱۳ اسکریپت محیط/ابزار (بدون root، بدون Composer) |
| `references/` | راهنماهای ارجاعی کوتاه (ورودی سریع ایجنت‌ها) |
| `templates/` | قالب‌های شروع پروژه + env-config.json |
| `ADR/` | ۱۲ تصمیم معماری با قالب MADR |
| `examples/` | skeleton-project قابل اجرا + snippets |
| `tests/` | ۷ درگاه کیفیت: smoke-test + security-audit + dependency-scan + docs-api-check + consistency-test + integration-test (DB واقعی) |
| `reviews/` | آرتیفکت نقد v1.0.0 و v1.1.0 و v1.2.0، probe logها و نقشه‌های رفع v1.1.0 و v1.2.0 و v1.3.0 |

## پیش‌نیازها (Prerequisites)
- sandbox لینوکسی (Debian/glibc) **بدون root** با `curl`، `python3`، `tar`، `bash` (و `gcc/make` برای مسیرهای پیشرفته).
- هیچ چیز دیگری: **نه Composer، نه Docker، نه apt** — همه‌چیز در فضای کاربر و زیر `$PROJECT_ROOT` نصب می‌شود.

## راهنمای شروع سریع (Quick Start)
```bash
# ۰) PHP استاتیک نصب؟
test -x bin/php && bin/php -v || bash scripts/setup-php-env.sh

# ۱) تأیید محیط (نسخه ≥ 8.2 و اکستنشن‌ها):
bin/php scripts/verify-php-env.php

# ۲) اجرای اسکلت نمونه (در ریشه به اسکلت fallback می‌شود):
bash scripts/serve.sh                # http://127.0.0.1:8000
curl -sS http://127.0.0.1:8000/

# ۳) تست‌های مخزن (۷ درگاه):
bin/php tests/smoke-test.php
bin/php tests/security-audit.php
bin/php tests/dependency-scan.php
bin/php tests/docs-api-check.php
bin/php tests/consistency-test.php
bash tests/integration-test.sh   # درگاه ۷ — مسیر write با MariaDB واقعی (اگر نصب باشد؛ وگرنه SKIP صادقانه)

# ۴) پروژه‌ی جدید از صفر:
bin/php scripts/bootstrap-project.php --target=../my-app --arch=mvc --name=MyApp
```

## راهنمای راه‌اندازی محیط توسعه
سند کامل: **[docs/00-overview/environment-setup.md](docs/00-overview/environment-setup.md)** — مسیر اصلی (گام‌های ۱-۴):
1. **گام ۱**: نصب PHP استاتیک از `static-php-cli gnu-bulk` → `bin/php` (کشف نسخه، دانلود، `install -m 0755`، تأیید).
2. **گام ۲**: (اختیاری) MariaDB کاربر-فضا → `opt/mariadb` + datadir ماندگار + پورت 13306 با socket auth.
3. **گام ۳**: داربست پروژه (`public/src/tests/scripts/data`، autoloader دستی، front controller، test runner).
4. **گام ۴**: استارت سرویس‌ها در هر نشست (`mariadb-start.sh`، `serve.sh`) + تأیید نهایی.

مسیرهای پیشرفته (گام‌های ۵-۸): بیلد از سورس، nginx+PHP-FPM چندنخی، benchmark با wrk، اشتراک زنده با cloudflared و بازبینی بصری با agent-browser. بازنصب پس از ریست و همه‌ی محدودیت‌ها در همان سند (بخش هـ و و).

## استفاده به‌عنوان مهارت (برای ایجنت‌ها)
1. `SKILL.md` را بخوان → Step 0 را اجرا کن.
2. `RULES.json` و `AGENTS.md` = قرارداد کاری.
3. معماری را با `ARCHITECTURE-MATRIX.md` انتخاب کن؛ سندش را در `docs/01-architecture/styles/` بخوان.
4. کد را از `scaffolds/` بردار؛ قابلیت‌ها را از `docs/10-recipes/` دنبال کن.
5. قبل از تحویل: `scripts/scan-dependencies.php` + `tests/security-audit.php` + چک‌لیست‌ها.

## فهرست کامل اسناد
[INDEX.md](INDEX.md) — تولیدشده از کل مخزن. وضعیت کامپوننت‌ها: [COMPONENTS-MATRIX.md](COMPONENTS-MATRIX.md) · سازگاری صفر وابستگی: [COMPLIANCE.md](COMPLIANCE.md)

## مجوز و اعتبار
- نویسنده و نگه‌دارنده: **Andrbi109** ([github.com/Andrbi109](https://github.com/Andrbi109)) — از طریق ایمیل noreply گیت‌هاب.
- محتوا: پروژه‌ی آموزشی/سازمانی — بدون هیچ وابستگی اجرایی.
- هر ادعای فنی با کد قابل اجرا یا آزمایش عملی در sandbox پشتیبانی شده است؛ محدودیت‌ها صادقانه در بخش Limitations هر سند آمده‌اند.
