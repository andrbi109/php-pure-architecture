<?php

declare(strict_types=1);

/**
 * tests/consistency-test.php — درگاه ۶: سازگاری مخزن (رفع F20/F25)
 *
 *  ۱) شمارش‌های RULES.json ↔ واقعیت فایل‌سیستم (منبع واحد حقیقت باید صادق بماند)
 *  ۲) اعتبارسنجی لینک‌های نسبی INDEX.md (لینک شکسته = خرابی «تولید مکانیکی»)
 *  ۳) هم‌خوانی نسخه‌ی مهارت در RULES.json / manifest.json / SKILL.md / CHANGELOG.md
 * اجرا: bin/php tests/consistency-test.php
 */

$root = dirname(__DIR__);
$problems = [];

function countMd(string $dir, bool $recursive = true): int
{
    if (!is_dir($dir)) { return -1; }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        $recursive ? RecursiveIteratorIterator::LEAVES_ONLY : RecursiveIteratorIterator::SELF_FIRST
    );
    $n = 0;
    foreach ($it as $f) {
        if ($f->isFile() && str_ends_with($f->getFilename(), '.md') && $f->getFilename() !== 'README.md') { $n++; }
    }
    return $n;
}

function countTopLevelMd(string $dir): int
{
    $files = glob(rtrim($dir, '/') . '/*.md') ?: [];
    return count($files);
}

function countExt(string $dir, string $ext): int
{
    $files = glob(rtrim($dir, '/') . '/*.' . $ext) ?: [];
    return count($files);
}

$rules = json_decode((string) file_get_contents($root . '/RULES.json'), true, 512, JSON_THROW_ON_ERROR);
$c = $rules['counts'];

// ---------- ۱) شمارش‌ها ↔ واقعیت ----------
$actual = [
    'architecture_styles' => countMd($root . '/docs/01-architecture/styles'), // README کاتالوگ شمرده نمی‌شود
    'language_feature_docs' => countTopLevelMd($root . '/docs/02-language-features'),
    'project_structure_docs' => countTopLevelMd($root . '/docs/03-project-structure'),
    'core_components' => countMd($root . '/docs/04-core-components'),
    'security_docs' => countMd($root . '/docs/05-security'),
    'performance_docs' => countMd($root . '/docs/06-performance'),
    'testing_docs' => countMd($root . '/docs/07-testing'),
    'deployment_docs' => countMd($root . '/docs/08-deployment'),
    'pattern_docs' => countTopLevelMd($root . '/docs/09-patterns'),
    'overview_docs' => countTopLevelMd($root . '/docs/00-overview'),
    'recipes' => countMd($root . '/docs/10-recipes'),
    'adrs' => countExt($root . '/ADR', 'md'),
    'references' => countExt($root . '/references', 'md'),
    'scaffolds' => countExt($root . '/scaffolds', 'php'),
    'scripts' => count(glob($root . '/scripts/*') ?: []),
    'templates' => count(glob($root . '/templates/*') ?: []),
    'repo_tests' => countExt($root . '/tests', 'php'),
    'reviews' => countExt($root . '/reviews', 'md'),
];

foreach ($actual as $key => $real) {
    if ($key === 'reviews' && !isset($c[$key])) { continue; } // کلید اختیاری
    $claimed = $c[$key] ?? null;
    if ($claimed !== $real) {
        $problems[] = ['type' => 'count_mismatch', 'key' => $key, 'claimed' => $claimed, 'actual' => $real];
    }
}

// ---------- ۲) لینک‌های INDEX.md ----------
$index = (string) file_get_contents($root . '/INDEX.md');
$nLinks = 0;
if (preg_match_all('/\[[^\]]+\]\(([^)\s]+)\)/', $index, $m)) {
    foreach ($m[1] as $target) {
        if (str_starts_with($target, 'http://') || str_starts_with($target, 'https://') || str_starts_with($target, '#')) { continue; }
        $nLinks++;
        $path = $root . '/' . ltrim($target, '/');
        if (!str_starts_with($target, '/') && !is_file($path)) {
            $problems[] = ['type' => 'broken_index_link', 'target' => $target];
        }
    }
}

// ---------- ۳) هم‌خوانی نسخه ----------
$manifest = json_decode((string) file_get_contents($root . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$versions = [
    'RULES.json' => $rules['skill']['version'] ?? null,
    'manifest.json' => $manifest['version'] ?? null,
];
$skill = (string) file_get_contents($root . '/SKILL.md');
if (preg_match('/^version:\s*([0-9.]+)/m', $skill, $mv)) { $versions['SKILL.md'] = $mv[1]; }
$changelog = (string) file_get_contents($root . '/CHANGELOG.md');
if (preg_match('/^##\s*\[([0-9.]+)\]/m', $changelog, $cv)) { $versions['CHANGELOG.md'] = $cv[1]; }
$distinct = array_values(array_unique(array_filter($versions)));
if (count($distinct) > 1) {
    $problems[] = ['type' => 'version_mismatch', 'versions' => $versions];
}

// ---------- ۴) هم‌خوانی اسکلت ↔ scaffolds (رفع N2 در سطح guardrail — فاز ۳ نقد v1.1.0) ----------
// هر فایل وندرشده‌ی اسکلت باید کپی بایت‌به‌بایت منبع scaffold خودش باشد؛ واگرایی دو وسیله‌ی
// تحویل (bootstrap ↔ skeleton) همان درسی است که N2 داد (PDOFactory در اسکلت نبود ولی در
// bootstrap کپی می‌شد). این چک هر واگرایی آینده را در درگاه ۶ می‌گیرد.
$vendoredMap = [
    'Pure/Autoload/Autoloader.php' => 'autoloader.php',
    'Pure/Core/ErrorHandler.php' => 'error-handler.php',
    'Pure/Core/Config.php' => 'config.php',
    'Pure/Db/EntityHydrator.php' => 'hydrator.php',
    'Pure/Db/EntityRepository.php' => 'repository.php',
    'Pure/Db/PDOFactory.php' => 'pdo-factory.php', // رفع N2: قبلاً در اسکلت نبود
    'Pure/Http/Router.php' => 'router.php',
    'Pure/Http/Request.php' => 'request.php',
    'Pure/Http/Response.php' => 'response.php',
    'Pure/Http/MiddlewarePipeline.php' => 'pipeline.php',
    'Pure/Validation/Validator.php' => 'validator.php',
    'Pure/Logging/Logger.php' => 'logger.php',
    'Pure/Testing/TestRunner.php' => 'test-runner.php',
];
$skelBase = $root . '/examples/skeleton-project/src';
foreach ($vendoredMap as $dst => $src) {
    $w = $skelBase . '/' . $dst;
    $s = $root . '/scaffolds/' . $src;
    if (!is_file($w)) {
        $problems[] = ['type' => 'vendored_missing', 'skeleton' => "src/{$dst}", 'scaffold' => "scaffolds/{$src}"];
        continue;
    }
    if (md5_file($w) !== md5_file($s)) {
        $problems[] = ['type' => 'vendored_drift', 'skeleton' => "src/{$dst}", 'scaffold' => "scaffolds/{$src}",
            'hint' => 'اسکلت و scaffold واگرا شده‌اند — یکی را به‌روزرسانی کن (منبع حقیقت: scaffolds/)'];
    }
}

// ---------- ۵) کامل بودن زیرمجموعه‌ی وندرشده: هر Pure\X استفاده‌شده در اسکلت باید تعریف داشته باشد ----------
// نگاشت کلاس‌های تعریف‌شده در src/Pure اسکلت (namespace + short name)
$defined = [];
foreach (glob($skelBase . '/Pure/**/*.php') ?: [] as $pf) {
    $code = (string) file_get_contents($pf);
    if (preg_match('/^namespace\s+([\w\\\\]+);/m', $code, $nm)
        && preg_match_all('/(?:class|interface|trait)\s+(\w+)/', $code, $cm)) {
        foreach ($cm[1] as $cn) { $defined[$nm[1] . '\\' . $cn] = true; }
    }
}
$referenced = [];
foreach (['/src/routes.php', '/src/db-connection.php', '/public/index.php', '/src/App/Support/helpers.php',
          '/src/App/Controllers/HomeController.php', '/src/App/Controllers/UserController.php',
          '/src/App/Repositories/UserRepository.php'] as $rf) {
    $p = $root . '/examples/skeleton-project' . $rf;
    if (!is_file($p)) { continue; }
    $code = (string) file_get_contents($p);
    if (preg_match_all('/(?:use\s+|new\s+\\\\?|\\\\?)(Pure\\\\[\w\\\\]+)::?/', $code, $mm)) {
        foreach ($mm[1] as $fqcn) { $referenced[$fqcn] = $rf; }
    }
}
foreach (array_keys($referenced) as $fqcn) {
    if (isset($defined[$fqcn])) { continue; }
    $problems[] = ['type' => 'skeleton_reference_unresolved', 'class' => $fqcn, 'used_in' => $referenced[$fqcn],
        'hint' => 'کلاس استفاده‌شده در اسکلت داخل زیرمجموعه‌ی vendored تعریف نشده (الگوی باگ N2)'];
}

$ok = $problems === [];
echo json_encode([
    'ok' => $ok,
    'claimed_counts' => $c,
    'actual_counts' => $actual,
    'index_links_checked' => $nLinks,
    'versions' => $versions,
    'problems' => $problems,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
exit($ok ? 0 : 1);
