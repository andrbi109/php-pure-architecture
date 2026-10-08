<?php

declare(strict_types=1);

/**
 * scripts/scan-dependencies.php — اسکن وابستگی خارجی (Zero Dependency Scan)
 * تخلفات: composer.json / composer.lock / vendor/ / package.json / node_modules /
 * use statement با namespace خارجی / require خارج از پروژه / ارجاع به vendor/autoload.php
 * خروجی JSON + exit code غیرصفر در صورت وجود تخلف.
 */

$root = realpath(dirname(__DIR__)) ?: throw new RuntimeException('root not found');
$violations = [];
$scanned = 0;

// ---------- ۱) فایل‌های ممنوع ----------
$bannedFiles = [
    'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml',
];
$bannedDirs = ['vendor', 'node_modules'];

$rit = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::LEAVES_ONLY
);
foreach ($rit as $f) {
    $path = $f->getPathname();
    $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
    // مسیرهای build-سند/zip را نادیده بگیر
    if (str_contains($rel, '/.git/')) { continue; }
    foreach ($bannedFiles as $bf) {
        if (basename($path) === $bf && !str_contains($rel, 'docs/') && !str_contains($rel, 'tests/') && !str_ends_with($path, '.md')) {
            $violations[] = ['type' => 'file', 'path' => $rel, 'reason' => "فایل ممنوع: {$bf}"];
        }
    }
    foreach ($bannedDirs as $bd) {
        // رفع F20: شرط قدیمی `str_ends_with($rel, '/')` روی مسیر فایل هرگز true نمی‌شد
        // (dead check)؛ حالا وجود پوشه‌ی ممنوع در هر بخشی از مسیر چک می‌شود.
        if (in_array($bd, explode('/', $rel), true)) {
            $violations[] = ['type' => 'dir', 'path' => $rel, 'reason' => "پوشه ممنوع: {$bd}/"];
        }
    }
}

// ---------- ۲) اسکن کد PHP: use statements و require ----------
$allowedNs = ['Pure', 'App', 'Tests', 'PurePHP', 'Skill', 'Scaffold'];
$builtinSingle = ['Exception', 'Throwable', 'DateTime', 'DateTimeImmutable', 'Closure'];
$phpFiles = [];

$dirIt = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);
foreach ($dirIt as $f) {
    if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
        $phpFiles[] = $f->getPathname();
    }
}

foreach ($phpFiles as $path) {
    $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
    $code = (string) file_get_contents($path);
    $scanned++;
    // ارجاع به autoload وابستگی‌ها (فایل‌های اسکنر خودشان این لفظ را دارند — نادیده)
    $isScannerFile = str_ends_with($rel, 'scan-dependencies.php');
    if (!$isScannerFile && (str_contains($code, 'vendor/autoload.php') || str_contains($code, 'vendor/autoload'))) {
        $violations[] = ['type' => 'code', 'path' => $rel, 'reason' => 'ارجاع به vendor/autoload.php'];
    }
    if (!$isScannerFile && preg_match('/composer\s+(install|require|update)/i', $code)) {
        $violations[] = ['type' => 'code', 'path' => $rel, 'reason' => 'فرمان Composer در کد'];
    }
    $tokens = @token_get_all($code);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t)) { continue; }
        // use statement ها
        if ($t[0] === T_USE) {
            // تفکیک: use statement (namespace) از use کلوژر: function () use ($x) {}
            $j = $i + 1;
            while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { $j++; }
            if (isset($tokens[$j]) && $tokens[$j] === '(') { continue; } // use کلوژر، نه import
            $stmt = '';
            for (; $j < $n; $j++) {
                if ($tokens[$j] === ';') { break; }
                $stmt .= is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            }
            $stmt = trim($stmt);
            // use function/use const را رد کن؛ گروه‌بندی use A\{B, C} را ساده‌سازی کن
            $stmt = preg_replace('/^(function|const)\s+/', '', $stmt);
            $stmt = preg_replace('/\{.*\}/', 'Group', $stmt) ?? $stmt;
            $stmt = trim(explode(',', $stmt)[0]);
            if ($stmt === '' || $stmt === 'Group') { continue; }
            // alias را حذف کن
            $stmt = trim(explode(' as ', $stmt)[0]);
            // فقط namespace های qualified بررسی می‌شوند
            if (str_contains($stmt, '\\')) {
                $top = explode('\\', ltrim($stmt, '\\'))[0];
                if (!in_array($top, $allowedNs, true)) {
                    $violations[] = ['type' => 'use', 'path' => $rel, 'reason' => "namespace خارجی: {$stmt}"];
                }
            } elseif (!in_array($stmt, $builtinSingle, true)
                && !class_exists($stmt) && !interface_exists($stmt)
                && !enum_exists($stmt) && !function_exists($stmt)) {
                // use single-word که هیچ چیز سراسری PHP نیست: احتمال import از وابستگی
                $violations[] = ['type' => 'use', 'path' => $rel, 'reason' => "import نامشخص: {$stmt}"];
            }
        }
        // require/include با مسیر خارج از پروژه
        if (in_array($t[0], [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
            for ($j = $i + 1; $j < $n; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_CONSTANT_ENCAPSED_STRING) {
                    $lit = trim($tokens[$j][1], "'\"");
                    if (str_contains($lit, '..') && !str_starts_with($lit, '/tmp')) {
                        $violations[] = ['type' => 'require', 'path' => $rel, 'reason' => "require با مسیر خارجی: {$lit}"];
                    }
                    break;
                }
                if ($tokens[$j] === '(' || is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { continue; }
                break;
            }
        }
    }
}

$ok = $violations === [];
echo json_encode([
    'ok' => $ok,
    'scanned_php_files' => $scanned,
    'allowed_namespaces' => $allowedNs,
    'violations' => $violations,
    'policy' => 'صفر وابستگی مطلق: بدون Composer/Packagist/npm/فریم‌ورک/کتابخانه ثالث (سند AGENTS.md §1)',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
exit($ok ? 0 : 1);
