<?php

declare(strict_types=1);

/**
 * tests/docs-api-check.php — درگاه ۵: مهار توهم API در بلوک‌های کد سندها (رفع F1/F20)
 *
 * پشت‌زمینه: recipeهای پرچم‌دار APIهایی صدا می‌زدند که در scaffolds خود مخزن وجود ندارند
 * (PDOFactory::mysql، Validator->rule()/valid()، Request->query('x')) — دقیقاً همان توهم API
 * که MCP.md برای جلوگیری از آن ساخته شده است. این gate الگوهای موهومی شناخته‌شده را روی
 * همه‌ی بلوک‌های ```php سندها می‌کَند؛ افزودن API موهومی جدید → violation و exit 1.
 * اجرا: bin/php tests/docs-api-check.php
 */

$root = dirname(__DIR__);

/** الگوهای «API موهومی» — امضاهایی که در scaffolds/ وجود ندارند (هرکدام یافته‌ی نقد F1 هستند) */
const HALLUCINATION_PATTERNS = [
    'PDOFactory::mysql/sqlite/pgsql/create' => '/PDOFactory::(mysql|sqlite|pgsql|create)\s*\(/i',
    'Validator->rule( singular' => '/->rule\(\s*[\'"]/',
    'Validator::static rule calls' => '/Validator::(email|minLength|required|rule|valid)\s*\(/i',
    'new Validator( with args' => '/new\s+Validator\s*\(\s*[^)]+\s*\)/i',
    'Validator->valid()' => '/->valid\(\s*\)/i',
    'Request->query(\'x\') method call' => '/->query\(\s*[\'"][\w\-]+[\'"]\s*\)/i',
    'Request->input(\'x\')' => '/->input\(\s*[\'"]/',
    'Request::capture()' => '/Request::capture\s*\(/i',
    'Totp::otpauthUri/currentCounter/atCounter' => '/Totp::(otpauthUri|currentCounter|atCounter)\s*\(/i',
];

$violations = [];
$blocksChecked = 0;
$filesChecked = 0;

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$mdFiles = [];
foreach ($it as $f) {
    if ($f->isFile() && str_ends_with($f->getFilename(), '.md')
        && (str_contains($f->getPathname(), '/docs/') || str_contains($f->getPathname(), '/references/'))) {
        // سندهای docs/ و references/
        $mdFiles[] = $f->getPathname();
    }
}
$mdFiles = array_unique($mdFiles);
sort($mdFiles);

foreach ($mdFiles as $file) {
    $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
    $content = (string) file_get_contents($file);
    $filesChecked++;
    // استخراج بلوک‌های ```php
    if (preg_match_all('/```(?:php|html\+php)\b(.*?)```/s', $content, $m)) {
        foreach ($m[1] as $block) {
            $blocksChecked++;
            foreach (HALLUCINATION_PATTERNS as $label => $rx) {
                if (preg_match($rx, $block) === 1) {
                    $violations[] = ['file' => $rel, 'pattern' => $label];
                }
            }
        }
    }
}

$ok = $violations === [];
echo json_encode([
    'ok' => $ok,
    'md_files_scanned' => $filesChecked,
    'php_blocks_checked' => $blocksChecked,
    'patterns' => array_keys(HALLUCINATION_PATTERNS),
    'violations' => $violations,
    'note' => 'درگاه ۵ (رفع F1/F20): هر بلوک php در سندها باید فقط APIهای واقعی scaffolds را صدا بزند.',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
exit($ok ? 0 : 1);
