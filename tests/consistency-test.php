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
