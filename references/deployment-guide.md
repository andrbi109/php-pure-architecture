# راهنمای ارجاعی دیپلوی

این سند فقط نقشه‌ی ارجاع است: چک‌لیست ده‌گام انتشار، ابزارهای آماده‌ی مخزن و پنج قاعده‌ی ثابت. شرح کامل هر موضوع در `docs/08-deployment/` (اسناد D-25 تا D-35) است. همه‌ی فرمان‌ها با `bin/php` یا bash اجرا می‌شوند؛ هیچ گامی Composer یا دانلود بسته ندارد.

## چک‌لیست ۱۰گام دیپلوی
1. **Lint و تست محلی** — `bash ci/lint.sh` و `bin/php scripts/test-runner.php` (سند D-26).
2. **اسکن وابستگی و امنیت** — `bin/php tests/dependency-scan.php` + `bin/php tests/security-audit.php` (D-26).
3. **ساخت آرتیفکت** — `bash ci/build-artifact.sh <ver>` با checksum (D-26).
4. **CI سبز** — همه گیت‌ها کد خروج ۰؛ در غیر این صورت انتشار متوقف (D-26).
5. **Deploy به Staging** — `bash ci/deploy.sh staging <artifact>` با سوییچ اتمی symlink (D-27).
6. **Smoke و سلامت** — `APP_URL=... bin/php tests/smoke-test.php` + `healthz` (D-27).
7. **انتخاب استراتژی انتشار** — Blue-Green (D-28)، Canary (D-29) یا Feature Flag (D-30).
8. **تأیید دستی و Deploy به Production** — پس از تأیید Reviewer؛ سپس Hardening (D-25) و چک نهایی.
9. **پشتیبان‌گیری و بازیابی** — چرخه بکاپ رمزنگاری‌شده (D-31) و Restore آزموده (D-32).
10. **آمادگی بحران** — سناریوها، RTO/RPO و Runbook (D-33)؛ دیپلوی کانتینری اختیاری (D-34، D-35).

## جدول ابزارهای مخزن
| ابزار | مسیر | نقش در دیپلوی |
|---|---|---|
| رانر PHP | `bin/php` | اجرای همه اسکریپت‌ها، `bin/php -l` برای Lint |
| تست‌رانر | `scripts/test-runner.php` | گیت تست‌ها در CI/CD |
| اسکنر وابستگی | `scripts/scan-dependencies.php` | تضمین وابستگی صفر (پوسته: `tests/dependency-scan.php`) |
| بررسی محیط | `scripts/verify-php-env.php` | گیت محیط پیش از سوییچ |
| آدیت امنیتی | `tests/security-audit.php` | اسکن توابع ممنوع (eval/exec/…) |
| تست دودی | `tests/smoke-test.php` | PASS/FAIL پس از هر Deploy و Restore |
| اسکن وابستگی (CI) | `tests/dependency-scan.php` | فراخوانی اسکنر اصلی در Pipeline |
| پرچم قابلیت | `scaffolds/feature-flags.php` | `Pure\Infra\FeatureFlags` — Release تدریجی (D-30) |
| رمزنگاری | `scaffolds/crypto.php` | `Pure\Security\Crypto` — رمز بکاپ (D-31) |
| سلامت | `scaffolds/health-check.php` | endpoint سلامت و healthcheck (D-28/D-35) |
| لاگ‌گر | `scaffolds/logger.php` | ثبت خطا و رخداد عملیاتی |
| کش | `scaffolds/cache.php` | کش فایل‌محور (پرچم‌ها، پاسخ‌ها) |
| پیکربندی | `scaffolds/config.php` | خواندن پیکربندی per-env |
| پاسخ HTTP | `scaffolds/response.php` | ساخت پاسخ یکدست در endpointها |

## پنج قاعده‌ی طلایی دیپلوی
1. **وادستگی صفر تا انتها** — هیچ گام Deploy نباید Composer یا دانلود بسته داشته باشد.
2. **هر انتشار یک آرتیفکت checksumدار** — همان باینری که تست شد، همان که منتشر می‌شود.
3. **سوییچ اتمی + مسیر بازگشت** — هیچ تغییری بدون Rollback یک‌فرمانی منتشر نشود.
4. **Smoke قبل و بعد** — تست دودی گیتِ همه‌ی سوییچ‌هاست؛ FAIL یعنی توقف یا Rollback.
5. **بکاپ بدون مانور، بکاپ نیست** — Restore ماهانه در Staging الزامی است.

## شبیه‌سازی کامل چرخه (محلی، پیش از Push)
```bash
bin/php scripts/lint-all.php                        # فهرست فایل‌ها برای Lint (D-26)
bin/php tests/security-audit.php                    # بدون یافته توابع ممنوع
bin/php scripts/test-runner.php                     # گیت تست‌ها
bin/php tests/dependency-scan.php                   # تضمین وابستگی صفر
bash ci/build-artifact.sh local1                    # آرتیفکت + checksum
bash ci/deploy.sh staging dist/app-local1.tar.gz    # Deploy + Smoke (D-27)
bin/php scripts/flag-set.php new_checkout 5         # Release تدریجی (D-30)
curl -fsS https://staging.example.com/healthz       # سلامت endpoint
```
هر فرمان باید کد خروج ۰ بدهد؛ هر `FAIL` یا کد غیرصفر یعنی توقف چرخه و عدم انتشار.

## ارجاع‌ها (اسناد دیپلوی)
- `docs/08-deployment/security/25-post-deploy-hardening.md` — D-25
- `docs/08-deployment/cicd/26-ci-pipeline.md` و `27-cd-pipeline.md` — D-26/D-27
- `docs/08-deployment/strategies/28-blue-green.md`، `29-canary.md`، `30-feature-flag-release.md`
- `docs/08-deployment/recovery/31-backup-strategy.md`، `32-restore-procedure.md`، `33-disaster-recovery.md`
- `docs/08-deployment/docker/34-dockerfile.md`، `35-docker-compose.md` — D-34/D-35
- مرجع فنی: php.net و nginx.org (فقط مرجع)
