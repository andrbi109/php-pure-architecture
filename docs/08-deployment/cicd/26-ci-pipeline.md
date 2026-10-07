# D-26 — CI Pipeline

## 1. هدف (Purpose)
هر Push باید به‌صورت خودکار چهار گیت را رد کند: Lint روی همه فایل‌ها (`bin/php -l`)، Audit امنیتی، اجرای تست‌ها و اسکن وابستگی؛ سپس یک Artifact قابل‌دیپلوی بسازد. خروجی این سند: پیپلاین مفهومی YAML + اسکریپت‌های محلی bash که همان گیت‌ها را پیش از Push اجرا می‌کنند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x از راه رانر مخزن `bin/php` (یا `php` سیستم برای محلی).
- اسکریپت‌های مخزن: `scripts/test-runner.php`، `scripts/scan-dependencies.php`، `tests/dependency-scan.php`، `tests/security-audit.php`.
- بدون Composer — هیچ گام CI بسته‌ای نصب نمی‌کند و به شبکه‌ی بسته‌ها نیاز ندارد.
- (اختیاری) اجراکننده CI مانند GitHub Actions/GitLab برای فایل YAML.

## 3. مفهوم (Concept)
CI در این معماری «سبک» است چون پروژه وابستگی صفر دارد: نصب وابستگی، کامپایل و کش سنگین حذف می‌شود. ترتیب گیت‌ها از ارزان به گران:
1. **Lint** — `bin/php -l` روی تک‌تک فایل‌ها؛ فهرست قطعی از `scripts/lint-all.php`.
2. **Audit** — اسکن توابع ممنوع با `tests/security-audit.php`.
3. **Tests** — اجرای `bin/php scripts/test-runner.php`.
4. **Dependency Scan** — تضمین نبود هیچ import خارجی با `bin/php tests/dependency-scan.php` (پوسته‌ی `scripts/scan-dependencies.php`).
5. **Artifact** — آرشیو `tar.gz` + checksum؛ تنها ورودی مجاز برای CD (سند D-27).

## 4. تحلیل گزینه‌ها (Trade-offs)
| گام | ابزار | شرط شکست | هزینه |
|---|---|---|---|
| Lint | `bin/php -l` × همه فایل‌ها | هر خطای Parse | چند ثانیه |
| Audit | `tests/security-audit.php` | یافتن eval/exec/… | چند ثانیه |
| Tests | `scripts/test-runner.php` | شکست هر تست | ثانیه تا دقیقه |
| Dep Scan | `tests/dependency-scan.php` | هر وابستگی خارجی | چند ثانیه |
| Artifact | `bash ci/build-artifact.sh` | نبود فایل الزامی | چند ثانیه |

مقایسه با جایگزین: CI سنگین (نصب Composer، تحلیل استاتیک چندلایه، ساخت ایمیج در هر اجرا) گزارش کامل‌تری می‌دهد اما حدوداً ده برابر کندتر است و وابستگی شبکه می‌آورد؛ در معماری وابستگی‌صفر این هزینه ارزش افزوده ندارد. تحلیل استاتیک می‌تواند به‌صورت گام اختیاریِ جداگانه اضافه شود، نه گیت اصلی.

## 5. طراحی (Design)
- `scripts/lint-all.php`: تولید فهرست قطعی فایل‌های PHP (حذف fixtures/cache/runtime/dist) — هر خط یک مسیر نسبی.
- `ci/lint.sh`: حلقه bash که برای هر مسیر `bin/php -l` می‌گیرد و در اولین خطا شکست می‌خورد.
- `ci/build-artifact.sh`: ساخت `dist/app-<ver>.tar.gz` + فایل sha256.
- `ci-pipeline.yaml`: نسخه مفهومی برای GitHub Actions، بدون نصب وابستگی.

## 6. پیاده‌سازی (Implementation)
### 6.1 scripts/lint-all.php
```php
<?php
declare(strict_types=1);
/** فهرست فایل‌های PHP پروژه — هر خط یک مسیر نسبی. بدون وابستگی خارجی. */
$dir = new RecursiveDirectoryIterator('.', FilesystemIterator::SKIP_DOTS);
$filter = new RecursiveCallbackFilterIterator(
    $dir,
    static function (SplFileInfo $cur, string $key, RecursiveIterator $it): bool {
        if ($cur->isDir()) {
            return !in_array($cur->getFilename(), ['fixtures', 'cache', 'runtime', 'dist'], true);
        }
        return strtolower($cur->getExtension()) === 'php';
    }
);
$files = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY);
$paths = [];
foreach ($files as $f) {
    if ($f->isFile()) { $paths[] = $f->getPathname(); }
}
sort($paths);
echo implode(PHP_EOL, $paths), PHP_EOL;
```

### 6.2 ci/lint.sh
```bash
#!/usr/bin/env bash
set -euo pipefail
fail=0
while IFS= read -r f; do
  [ -n "$f" ] || continue
  bin/php -l "$f" || fail=1
done < <(bin/php scripts/lint-all.php)
if [ "$fail" -eq 0 ]; then echo "LINT OK"; else echo "LINT FAILED" >&2; exit 1; fi
```

### 6.3 ci/build-artifact.sh
```bash
#!/usr/bin/env bash
set -euo pipefail
VER="${1:-$(date -u +%Y%m%d%H%M%S)}"
mkdir -p dist
tar -czf "dist/app-${VER}.tar.gz" bin src public scripts scaffolds config tests
sha256sum "dist/app-${VER}.tar.gz" > "dist/app-${VER}.sha256"
echo "ARTIFACT: dist/app-${VER}.tar.gz"
```

### 6.4 ci-pipeline.yaml (مفهومی)
```yaml
name: ci
on: [push, pull_request]
jobs:
  quality:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - name: PHP CLI
        run: sudo apt-get update -q && sudo apt-get install -y -q php-cli
      - name: Lint all files (bin/php -l)
        run: bash ci/lint.sh
      - name: Security audit
        run: bin/php tests/security-audit.php
      - name: Tests
        run: bin/php scripts/test-runner.php
      - name: Dependency scan
        run: bin/php tests/dependency-scan.php
      - name: Build artifact
        run: bash ci/build-artifact.sh "${GITHUB_SHA::12}"
      - uses: actions/upload-artifact@v4
        with: { name: app-dist, path: dist/ }
```

## 7. مثال استفاده (Usage)
```bash
bash ci/lint.sh                       # برای هر فایل: No syntax errors detected ... و در پایان LINT OK
bin/php tests/security-audit.php      # بدون یافته، کد خروج ۰
bin/php scripts/test-runner.php       # خروجی موفق تست‌ها، کد خروج ۰
bin/php tests/dependency-scan.php     # پیام موفق اسکن، کد خروج ۰
bash ci/build-artifact.sh dev1        # ARTIFACT: dist/app-dev1.tar.gz
```
خروجی انتظاری: در هر گیت کد خروج ۰؛ هر پیام FAIL یا کد خروج غیرصفر یعنی انتشار باید متوقف شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `php -l` فقط Parse را می‌بیند؛ خطاهای منطقی را فقط تست‌ها می‌گیرند.
- `lint-all.php` اجرا نمی‌کند و توابع ممنوع را نمی‌بیند؛ این مسئولیت `security-audit.php` است.
- YAML مفهومی است؛ معادل GitLab همان گیت‌ها را در `.gitlab-ci.yml` با stages بنویسید.
- آرتیفکت عمداً شامل `tests` است (برای Smoke روی سرور)؛ هرگز شامل `.env`، کلید یا `dist` قبلی نباشد.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون eval/exec و بدون نشت اسرار در آرتیفکت)
- [ ] Lint روی ۱۰۰٪ فایل‌های PHP اجرا می‌شود
- [ ] آرتیفکت checksum دارد و از Push تا Build تکرارپذیر است

## 10. منابع و ارجاعات (References)
- php.net — استفاده از CLI و گزینه `-l`: https://www.php.net/manual/en/features.commandline.php
- php.net — RecursiveCallbackFilterIterator: https://www.php.net/manual/en/class.recursivecallbackfilteriterator.php
- nginx.org — مرجع وب‌سرور برای مرحله دیپلوی: https://nginx.org/en/docs/
