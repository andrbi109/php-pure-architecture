# Probe Log — نقد عمیق v1.2.0 و رفع v1.3.0

> تاریخ: 2026-10-08 · محیط: sandbox لینوکسی بدون root · PHP 8.4.23 استاتیک (static-php-cli) در `bin/php` · MariaDB 13.1.2 کاربر-فضا در `opt/mariadb`
> هدف: شواهد اجرایی خام برای نقشه‌ی رفع [fixes-applied-v1.3.0.md](fixes-applied-v1.3.0.md) — هر probe با فرمان دقیق و خروجی مشاهده‌شده.
> نویسنده: **Andrbi109** — [github.com/Andrbi109](https://github.com/Andrbi109)

## ۱) راه‌اندازی محیط (دو فرمان، بدون دستور دستی)

```
$ bash scripts/mariadb-start.sh
[mariadb] استارت mariadbd روی پورت 13306 ...
[mariadb] provisioning: user 'z'@'localhost' (unix_socket) + db 'skeleton' idempotent آماده شد.
[mariadb] موفقیت: MariaDB آماده است (socket: <repo-root>/opt/mariadb/mysql.sock، پورت: 13306، PID: 2282).
[mariadb] تأیید: opt/mariadb/bin/mariadb -S ... -u z skeleton -e 'SELECT 1;'
```

## ۲) هفت درگاه کیفیت — خروجی جمعی

| # | فرمان | exit | نتیجه کلیدی |
|---|---|---|---|
| ۱ | `bin/php scripts/verify-php-env.php` | 0 | `php_ok: true, version: 8.4.23, missing: []` |
| ۲ | `bin/php tests/smoke-test.php` | 0 | `[smoke] نتیجه: PASS=31 FAIL=0` |
| ۳ | `bin/php tests/security-audit.php` | 0 | `checked_files: 90, violations: []` |
| ۴ | `bin/php tests/dependency-scan.php` | 0 | `scanned_php_files: 90, violations: []` |
| ۵ | `bin/php tests/docs-api-check.php` | 0 | `md_files_scanned: 334, php_blocks_checked: 678, pure_classes_loaded: 56, whitelist_calls_checked: 345, use_imports_resolved: 181, shadow_checks: 25, violations: []` |
| ۵s | `bin/php tests/docs-api-check.php --self-test` | 0 | `ok: true` — سه فیکسچر دقیق کشف/عبور شدند |
| ۶ | `bin/php tests/consistency-test.php` | 0 | شمارش‌ها ↔ واقعیت، `index_links_checked: 341`، نسخه‌ها 1.3.0 |
| ۷ | `bash tests/integration-test.sh` | 0 | `[integration] نتیجه: PASS=7 FAIL=0` (MariaDB 13.1.2-MariaDB) |

خروجی کامل درگاه ۷ (شامل سناریوی wiring جدید):

```
PASS  N2: Pure\Db\PDOFactory وندرشده‌ی اسکلت بارگذاری و mariadbViaSocket اتصال می‌سازد — MariaDB 13.1.2-MariaDB
PASS  N3: save() INSERT واقعی با mapping snake_case — insert id=1
PASS  hydrate: find() با enum casting و DateTimeImmutable از ردیف واقعی — find(2) → status=Active
PASS  N3: مسیر update — save() روی id>0 از mapping واحد — update id=3
PASS  findActive(): فیلتر status روی داده‌ی واقعی — findActive شامل id=4 و نه id=5
PASS  delete(): چرخه‌ی کامل تا پاک‌سازی — delete(6)
PASS  M1 wiring: buildUserRepository() واقعی اسکلت (db-connection.php) با socket ریشه‌ی مخزن متصل می‌شود
      — buildUserRepository() → save/find/delete id=7
```

## ۳) probeهای M — شواهد رفتاری

### M1 — بازتولید «POST → 201» از وضعیت تمیز (بدون symlink)

پیش‌شرط چک شد: `ls examples/skeleton-project/` — **پوشه‌ی `opt` وجود ندارد** (پل نامرئی دور نقد حذف شده است).

```
$ DOCROOT=examples/skeleton-project/public SERVE_PORT=8077 bash scripts/serve.sh
$ curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:8077/users
200
$ curl -s -w "%{http_code}" -X POST http://127.0.0.1:8077/api/users \
      -H 'Content-Type: application/json' -d '{"name":"M1 زنده","email":"m1live@probe.invalid"}'
{"id":8,"created":true} 201
```

کشف socket از کاندیدهای واقعی اسکلت:

```
$ bin/php -r "require 'examples/skeleton-project/src/db-connection.php'; var_dump(resolveMariadbSocket());"
string(56) "/home/z/.../opt/mariadb/mysql.sock"   ← ریشه‌ی مخزن، بدون symlink
```

### M5 — id همبستگی خطا واقعاً روی دیسک نوشته می‌شود

```
$ curl -s -w "%{http_code}" -X POST http://127.0.0.1:8077/api/users \
      -H 'Content-Type: application/json' -d '{"name":"dup","email":"m1live@probe.invalid"}'
[500] internal error ... 500          (با APP_DEBUG=1 سرور توسعه: جزئیات کامل)
$ ls examples/skeleton-project/var/log/
error.log                              ← دایرکتوری به‌طور خودکار ساخته شد (رفع M5)
$ tail -1 examples/skeleton-project/var/log/error.log
{"ts":"...","level":"error","msg":"[79c9890a] PDOException: SQLSTATE[23000]: ... 1062 Duplicate entry ..."}
```

قبلاً (v1.2.0): هیچ فایل لاگی ساخته نمی‌شد — `@file_put_contents` روی دایرکتوری غایب بی‌صدا شکست می‌خورد.

### M4 — self-test درگاه ۵: حفره‌ی short-name اکنون می‌میرد

```
$ bin/php tests/docs-api-check.php --self-test
{
  "ok": true,
  "fixtures": [
    { "fixture": "short-name-phantom.md",  "expected": ["whitelist_unknown_method"], "ok": true },
    { "fixture": "shadow-divergent.md",    "expected": ["fqcn_shadow_divergent"],    "ok": true },
    { "fixture": "valid-usage.md",         "expected": [],                            "ok": true }
  ]
}
```

## ۴) M6 — هم‌ترازی متادیتای زمانی

```
$ grep -rn "<تاریخِ درزکرده‌ی ۱۷ دسامبر>" ADR/ CHANGELOG.md reviews/ | wc -l
0        ← لایتِرال عمداً در این لاگ هم تایپ نمی‌شود تا درگاه M6 خودش را نقض نکند (همان درس M3)
$ grep -c "Date: 2026-10-07" ADR/*.md   → هر ۱۲ ADR = 1
$ head -8 CHANGELOG.md                   → نکته‌ی تاریخ‌گذاری + [1.3.0] — 2026-10-08
```

## ۵) یادداشت پایانی

همه‌ی probeهای این لاگ در همان نشستِ رفع اجرا شده‌اند؛ هیچ خروجی از نسخه‌های قبلی نقل نشده است. همان دیسیپلین دو نقد قبلی رعایت شد: هر ادعای منفی پیش از ثبت، با probe اجرایی راستی‌آزمایی شد و سه موردِ گارد که حین اجرا FAIL دادند (بخش ۴ نقشه‌ی رفع) عمداً بدون پنهان‌کاری مستند شدند.
