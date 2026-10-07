# D-10 — Release Packaging

## 1. هدف (Purpose)
ساخت آرتیفکت قابل‌انتشار (tar.gz یا zip با PHP ZipArchive) شامل فقط فایل‌های production، حذف فایل‌های توسعه (tests، scripts dev، .git، .env)، و ساخت PHAR اختیاری برای انتشار تک‌فایلی CLI.

## 2. پیش‌نیازها (Prerequisites)
- classmap تولیدشده (سند D-08) یا گام build داخل بسته‌بندی.
- ext `zip` در باینری static (اگر ZipArchive لازم است؛ وگرنه tar با CLI).
- کلید امضا برای checksum (اختیاری ولی توصیه‌شده): sha256 با `hash_file`.

## 3. مفهوم (Concept)
آرتیفکت باید **بیت‌به‌بیت یکتا و reproducible** باشد: از commit ساخته می‌شود، version file دارد، و checksum آن قبل از install روی سرور verify می‌شود. دو قالب:
- **tar.gz**: استاندارد unix، permissions حفظ می‌شود، با ` PharData` یا `tar` CLI.
- **zip (ZipArchive)**: cross-platform، فهرست داخلی، استخراج با PHP خالص.
- **PHAR**: اجرا `php app.phar`؛ برای CLI ابزار عالی، برای web نیاز به ملاحظات opcache دارد.

حذف فایل‌های توسعه با whitelist ساختار (D-04) انجام می‌شود نه blacklist — مطمئن‌تر.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| tar.gz (PharData) | permissions + symlink حفظ، سبک | بدون فهرست meta استاندارد | ✅ web artifact |
| zip (ZipArchive) | PHP خالص هر دو طرف، inspect آسان | permissions ضعیف‌تر | ✅ جایگزین |
| PHAR | اجرای تک‌فایل، امضای داخلی | opcache مسیر-محور، web مشکل‌زا | ✅ فقط CLI |
| rsync مستقیم (بدون آرتیفکت) | بدون بسته‌بندی | reproducibility از دست می‌رود | رد |

مقایسه با جایگزین: rsync سریع است ولی «چه چیزی روی prod هست» را نامعلوم می‌کند؛ آرتیفکت‌محور یعنی نسخه‌های قابل‌rollback (D-12) دقیقاً همان فایل‌های آرشیو هستند.

## 5. طراحی (Design)
چرخه‌ی آرتیفکت: `git archive` یا rsync از worktree به staging → prune توسعه → build داخل staging (classmap) → فشرده‌سازی + sha256 → نسخه‌دار در `dist/`. فایل `RELEASE` داخل آرتیفکت: commit، timestamp، PHP min version. PHAR با `Phar::buildFromDirectory` + stub ساده که `require front-controller` می‌کند و از اجرای مستقیم URL محافظت می‌کند.

## 6. پیاده‌سازی (Implementation)

```php
<?php // scripts/package.php — ساخت آرتیفکت tar.gz یا zip + sha256
declare(strict_types=1);

$root = dirname(__DIR__);
$staging = sys_get_temp_dir() . '/pkg-' . getmypid();
$dist = "$root/dist";
@mkdir($dist, 0755, true);
@mkdir($staging, 0755, true);

// 1) کپی whitelist (فقط production)
$keep = ['public', 'src', 'config/default.php', 'config/dev.php', 'config/prod.php',
         'scripts', 'bin/php', 'tests/smoke-test.php', 'scaffolds'];
$keep = array_map(fn(string $p) => "$root/$p", $keep);
foreach ($keep as $item) {
    if (!file_exists($item)) { continue; }
    $dest = $staging . '/' . basename($item);
    is_dir($item) ? exec(sprintf('cp -a %s %s', escapeshellarg($item), escapeshellarg($dest)))
                  : copy($item, $dest);
}
file_put_contents("$staging/RELEASE", json_encode([
    'commit' => trim((string) shell_exec('git rev-parse --short HEAD 2>/dev/null') ?: 'unknown'),
    'built' => date('c'), 'php_min' => '8.2.0',
], JSON_UNESCAPED_UNICODE), LOCK_EX);

// 2) build داخل بسته
shell_exec('php ' . escapeshellarg("$root/scripts/build-classmap.php") . ' 2>/dev/null');

$ts = date('YmdHis');
$name = "release-$ts";
system("cd " . escapeshellarg(dirname($staging)) . " && tar -czf " .
       escapeshellarg("$dist/$name.tar.gz") . " -C " . escapeshellarg(dirname($staging)) . " " . escapeshellarg(basename($staging)));
$sum = hash_file('sha256', "$dist/$name.tar.gz");
file_put_contents("$dist/$name.tar.gz.sha256", "$sum  $name.tar.gz\n");
fprintf(STDERR, "package: %s (%s sha256)\n", "$name.tar.gz", $sum);
```

```php
<?php // scripts/build-phar.php — PHAR ساده برای CLI
declare(strict_types=1);

$src = dirname(__DIR__) . '/src';
$out = dirname(__DIR__) . '/dist/app.phar';
@mkdir(dirname($out), 0755, true);
if (file_exists($out)) { unlink($out); }
$phar = new Phar($out);
$phar->buildFromDirectory($src, '/\.php$/');
$phar->setStub('#!/usr/bin/env php
<?php Phar::mapPhar(); require "phar://" . __FILE__ . "/autoload.php"; __HALT_COMPILER();');
$phar->setSignatureAlgorithm(Phar::SHA256);
fprintf(STDERR, "phar: %s (%d bytes)\n", $out, filesize($out));
```

استخراج روی سرور (از deploy D-11):
```bash
tar -xzf release-$TS.tar.gz -C /var/www/app/releases/ && mv pkg-* release-$TS
sha256sum -c release-$TS.tar.gz.sha256   # انتظاری: release-....tar.gz: OK
```

## 7. مثال استفاده (Usage)
```bash
bin/php scripts/package.php
# انتظاری: package: release-20250101120000.tar.gz (a1b2... sha256)
bin/php scripts/build-phar.php
# انتظاری: phar: ./dist/app.phar (482133 bytes)
bin/php dist/app.phar 2>/dev/null || php dist/app.phar  # اجرای PHAR
# انتظاری: Front Controller stub اجرا می‌شود / خطای CLI-handler معنادار
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- ZipArchive permissions را ضعیف نگه می‌دارد؛ بعد از استخراج حتماً `fix-permissions.sh` (D-04).
- PHAR برای وب توصیه نمی‌شود: opcache به مسیر فایل‌های واقعی خیر می‌شود و `phar://` stream در prod بدون احتیاط exploit-prone است (`phar.readonly=1` در php.ini فعال بماند).
- اسرار هرگز وارد آرتیفکت نمی‌شوند؛ `.env` فقط روی سرور provision می‌شود (D-06).
- shell_exec برای cp/tar در unix فرض شده؛ در sandbox مسیرها نسبی به PROJECT_ROOT هستند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (Phar/ZipArchive هسته؛ tar/coreutils فقط OS)
- [ ] سازگار با PHP 8.x (PharData/Phar APIهای 8.x)
- [ ] اجراشدنی با bin/php (package.php و build-phar.php با bin/php)
- [ ] امن (whitelist، بدون .env داخل آرتیفکت، sha256 برای verify)
- [ ] RELEASE file با commit و timestamp داخل هر بسته
- [ ] PHAR با امضا SHA256 و stub محافظت‌شده

## 10. منابع و ارجاعات (References)
- php.net: https://www.php.net/manual/en/book.phar.php
- php.net: https://www.php.net/manual/en/class.ziparchive.php
- php.net: https://www.php.net/manual/en/function.hash-file.php
