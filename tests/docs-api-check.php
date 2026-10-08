<?php

declare(strict_types=1);

/**
 * tests/docs-api-check.php — درگاه ۵: مهار توهم API در بلوک‌های کد سندها (رفع F1/F20/N7)
 *
 * لایه‌ی ۱ — blocklist: الگوهای «موهومی شناخته‌شده» (یافته‌های نقد F1) روی همه‌ی بلوک‌های
 * ```php سندها؛ هر تخلف → violation و exit 1.
 *
 * لایه‌ی ۲ — whitelist بازتابی (رفع N7): blocklist فقط توهم‌های «شناخته‌شده» را می‌گیرد؛
 * توهم‌های جدید (مثل PDOFactory::oracle() یا امضای اشتباه) را نه. این لایه همه‌ی
 * فراخوانی‌های استاتیک Pure\...::method() و نمونه‌سازی new Pure\... را از بلوک‌های php
 * استخراج و با بازتاب (Reflection) روی کلاس‌های واقعی scaffolds راستی‌آزمایی می‌کند:
 *   «هر فراخوانی باید در کد واقعی تعریف داشته باشد» — فلسفه‌ی MCP.md، این‌بار مکانیکی.
 * مقایسه‌ی نام متد case-sensitive است (وفاداری سند به API واقعی).
 *
 * دامنه‌ی اسکن (رفع N7: قبلاً فقط docs/ و references/ بود): docs/ + references/ + ADR/
 * + examples/ + *.md ریشه. reviews/ عمداً خارج از دامنه است (نقد عمداً کد خراب را نقل می‌کند).
 *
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
$whitelistChecked = 0;

// ---------- لایه‌ی ۲: نقشه‌ی کلاس‌های واقعی از scaffolds ----------
// همه‌ی scaffoldها در همین فرایند بارگذاری می‌شوند (پروب: بارگذاری کامل ۴۲ فایل بدون خطا).
foreach (glob($root . '/scaffolds/*.php') ?: [] as $scaffold) {
    require_once $scaffold;
}
$pureClasses = array_values(array_filter(get_declared_classes(), fn ($c) => str_starts_with($c, 'Pure\\')));

/** بررسی استاتیک call: کلاس و متد (case-sensitive) باید واقعاً وجود داشته باشند.
 *
 * استثنای تعریف‌محور (Doc-defined): بسیاری از سندهای کامپوننت «خودِ کلاس» را در بخش
 * پیاده‌سازی می‌سازند و بعد در همان سند صدا می‌زنند — برای این حالت معیار MCP.md همین است:
 * فراخوانی باید «در کد واقعی تعریف داشته باشد»؛ آن کد یا scaffold است یا تعریف کامل داخل
 * همان سند. اگر هیچ‌کدام نباشد → توهم API.
 */
function checkStaticCall(string $class, string $method, string $rel, array $local, array &$violations, int &$whitelistChecked): void
{
    $whitelistChecked++;
    if (class_exists($class) || interface_exists($class)) {
        $r = new ReflectionClass($class);
        $names = array_map(fn ($m) => $m->getName(), $r->getMethods());
        if (!in_array($method, $names, true)) {
            // متد شاید در همان سند به کلاس اضافه شده باشد (extension/override آموزشی)
            if (!in_array($method, $local['methods'], true)) {
                $violations[] = ['file' => $rel, 'kind' => 'whitelist_unknown_method', 'call' => "{$class}::{$method}()"];
            }
            return;
        }
        // متد هست ولی با شکل استاتیک صدا زده شده در حالی که instance method است —
        // در اجرا Fatal می‌دهد؛ این هم توهم API است (رفع N7 — سطح دوم).
        if (!$r->getMethod($method)->isStatic() && !in_array($method, $local['methods'], true)) {
            $violations[] = ['file' => $rel, 'kind' => 'whitelist_instance_called_statically', 'call' => "{$class}::{$method}()"];
        }
        return;
    }
    $short = substr($class, (int) strrpos($class, '\\') + 1);
    if (in_array($short, $local['classes'], true)) { return; } // کلاس در خود سند تعریف شده
    $violations[] = ['file' => $rel, 'kind' => 'whitelist_unknown_class', 'call' => "{$class}::{$method}()"];
}

/** بررسی new: کلاس باید واقعاً وجود داشته باشد (در scaffolds یا در خود سند) */
function checkNewCall(string $class, string $rel, array $local, array &$violations, int &$whitelistChecked): void
{
    $whitelistChecked++;
    if (class_exists($class)) { return; }
    $short = substr($class, (int) strrpos($class, '\\') + 1);
    if (in_array($short, $local['classes'], true)) { return; } // کلاس در خود سند تعریف شده
    $violations[] = ['file' => $rel, 'kind' => 'whitelist_unknown_class', 'call' => "new {$class}"];
}

// ---------- جمع‌آوری سندها (docs + references + ADR + examples + ریشه؛ بدون reviews) ----------
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$mdFiles = [];
foreach ($it as $f) {
    if (!$f->isFile() || !str_ends_with($f->getFilename(), '.md')) { continue; }
    $path = str_replace('\\', '/', $f->getPathname());
    $rel = substr($path, strlen($root) + 1);
    if (str_starts_with($rel, 'reviews/') || str_starts_with($rel, 'bin/') || str_starts_with($rel, 'opt/')) { continue; }
    $inScope = str_starts_with($rel, 'docs/')
        || str_starts_with($rel, 'references/')
        || str_starts_with($rel, 'ADR/')
        || str_starts_with($rel, 'examples/')
        || !str_contains($rel, '/'); // md ریشه
    if ($inScope) { $mdFiles[] = ['path' => $path, 'rel' => $rel]; }
}
$mdFiles = array_values(array_unique($mdFiles, SORT_REGULAR));
usort($mdFiles, fn ($a, $b) => $a['rel'] <=> $b['rel']);

foreach ($mdFiles as ['path' => $file, 'rel' => $rel]) {
    $content = (string) file_get_contents($file);
    $filesChecked++;
    if (!preg_match_all('/```(?:php|html\+php)\b(.*?)```/s', $content, $m)) { continue; }
    // تعریف‌های file-local: کلاس‌ها/متدهایی که همین سند خودش می‌سازد (مجوز «تعریف‌محور»)
    $localClasses = [];
    $localMethods = [];
    foreach ($m[1] as $b) {
        if (preg_match_all('/(?:\bclass\b|\binterface\b|\btrait\b)\s+(\w+)/', $b, $lc)) {
            foreach ($lc[1] as $n) { $localClasses[] = $n; }
        }
        if (preg_match_all('/function\s+([a-zA-Z_]\w*)\s*\(/', $b, $lm)) {
            foreach ($lm[1] as $n) { $localMethods[] = $n; }
        }
    }
    $local = ['classes' => $localClasses, 'methods' => $localMethods];
    foreach ($m[1] as $block) {
        $blocksChecked++;
        // لایه‌ی ۱: blocklist الگوهای شناخته‌شده
        foreach (HALLUCINATION_PATTERNS as $label => $rx) {
            if (preg_match($rx, $block) === 1) {
                $violations[] = ['file' => $rel, 'kind' => 'blocklist', 'pattern' => $label];
            }
        }
        // لایه‌ی ۲: whitelist بازتابی — استاتیک callهای FQCN کامل Pure\...
        if (preg_match_all('/((?:\\\\)?Pure(?:\\\\[A-Za-z0-9_]+)+)::([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $block, $c, PREG_SET_ORDER)) {
            foreach ($c as [$full, $cls, $meth]) {
                $fqcn = ltrim($cls, '\\');
                checkStaticCall($fqcn, $meth, $rel, $local, $violations, $whitelistChecked);
            }
        }
        // لایه‌ی ۲: نمونه‌سازی new Pure\... (بدون متغیر پس از ::)
        if (preg_match_all('/new\s+((?:\\\\)?Pure(?:\\\\[A-Za-z0-9_]+)+)\s*\(/', $block, $n, PREG_SET_ORDER)) {
            foreach ($n as [, $cls]) {
                checkNewCall(ltrim($cls, '\\'), $rel, $local, $violations, $whitelistChecked);
            }
        }
    }
}

$ok = $violations === [];
echo json_encode([
    'ok' => $ok,
    'md_files_scanned' => $filesChecked,
    'php_blocks_checked' => $blocksChecked,
    'pure_classes_loaded' => count($pureClasses),
    'whitelist_calls_checked' => $whitelistChecked,
    'blocklist_patterns' => count(HALLUCINATION_PATTERNS),
    'violations' => $violations,
    'note' => 'درگاه ۵ (رفع F1/F20/N7): blocklist الگوهای موهومی شناخته‌شده + whitelist بازتابی روی API واقعی scaffolds (docs+references+ADR+examples+ریشه).',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
exit($ok ? 0 : 1);
