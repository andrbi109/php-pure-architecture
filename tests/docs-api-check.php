<?php

declare(strict_types=1);

/**
 * tests/docs-api-check.php — درگاه ۵: مهار توهم API در بلوک‌های کد سندها (رفع F1/F20/N7/M2/M3/M4)
 *
 * لایه‌ی ۱ — blocklist: الگوهای «موهومی شناخته‌شده» (یافته‌های نقد F1) روی همه‌ی بلوک‌های
 * ```php سندها؛ هر تخلف → violation و exit 1.
 *
 * لایه‌ی ۲ — whitelist بازتابی (رفع N7): همه‌ی فراخوانی‌های استاتیک Pure\...::method() و
 * نمونه‌سازی new Pure\... با بازتاب (Reflection) روی کلاس‌های واقعی scaffolds راستی‌آزمایی
 * می‌شود: «هر فراخوانی باید در کد واقعی تعریف داشته باشد» — فلسفه‌ی MCP.md، مکانیکی.
 * متدِ instance که استاتیک صدا زده شود هم تخلف است؛ مقایسه‌ی نام متد case-sensitive است.
 *
 * لایه‌ی ۳ — resolve کردن use-imports (رفع M4 — نقد v1.2.0): فراخوانی short-name بعد از
 * `use Pure\Auth\Jwt;` (مثل `Jwt::issue(...)`) در لایه‌ی ۲ دیده نمی‌شد — همان حفره‌ای که
 * یافته‌ی M2 از آن عبور کرد (S-10 خط ۸۸). اکنون برای هر سند نقشه‌ی useMap ساخته می‌شود و
 * فراخوانی‌های short-name هم resolve و بازتابی می‌شوند. کلاس تعریف‌شده در خود سند (مجوز
 * تعریف‌محور) همچنان مقدم است.
 *
 * لایه‌ی ۴ — چک سایه‌ی FQCN (رفع M3 — نقد v1.2.0): سندی که کلاسی با FQCN یک scaffold
 * واقعی تعریف کند ولی مجموعه‌متدهایش با scaffold هم‌خوان نباشد → violation
 * (fqcn_shadow_divergent). این همان الگوی «خلاصه‌ی scaffolds/jwt.php» بود که API متفاوت
 * (استاتیک issue/verify به‌جای نمونه‌ای encode/decode) تعریف می‌کرد؛ اکنون یا نام کلاس سند
 * باید متفاوت باشد یا API دقیقاً هم‌خوان (اشتراک متدها نامتناهی صفر نباشد).
 *
 * self-test — `--self-test`: سه فیکسچر (phantom short-name / سایه‌ی واگرا / استفاده‌ی سالم)
 * در دایرکتوری موقت ساخته و کشف هر یک راستی‌آزمایی می‌شود تا خودِ درگاه هم مشمول قاعده‌ی
 * «تستی که اجرا نمی‌شود، تست نیست» باشد.
 *
 * دامنه‌ی اسکن (رفع N7): docs/ + references/ + ADR/ + examples/ + *.md ریشه.
 * reviews/ عمداً خارج از دامنه است (نقد عمداً کد خراب را نقل می‌کند).
 *
 * اجرا: bin/php tests/docs-api-check.php [--self-test]
 */

$root = dirname(__DIR__);
$selfTest = in_array('--self-test', $_SERVER['argv'] ?? [], true);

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
    'Jwt::issue/verify (استاتیک موهومی — یافته‌ی M2/M3)' => '/\bJwt::(issue|verify)\s*\(/',
];

$violations = [];
$blocksChecked = 0;
$filesChecked = 0;
$whitelistChecked = 0;
$useImportsResolved = 0;
$shadowChecks = 0;

// ---------- بارگذاری کلاس‌های واقعی scaffolds ----------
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

/** اسکن یک فایل markdown با هر چهار لایه (تابع جدا برای استفاده‌ی مجدد در self-test) */
function scanMarkdownFile(string $path, string $rel, array &$violations, int &$blocksChecked, int &$whitelistChecked, int &$useImportsResolved, int &$shadowChecks): void
{
    $content = (string) file_get_contents($path);
    if (!preg_match_all('/```(?:php|html\+php)\b(.*?)```/s', $content, $m)) { return; }
    $blocks = $m[1];

    // تعریف‌های file-local: کلاس‌ها/متدهایی که همین سند خودش می‌سازد (مجوز «تعریف‌محور»)
    $localClasses = [];
    $localMethods = [];
    foreach ($blocks as $b) {
        if (preg_match_all('/(?:\bclass\b|\binterface\b|\btrait\b|\benum\b)\s+(\w+)/', $b, $lc)) {
            foreach ($lc[1] as $n) { $localClasses[] = $n; }
        }
        if (preg_match_all('/function\s+([a-zA-Z_]\w*)\s*\(/', $b, $lm)) {
            foreach ($lm[1] as $n) { $localMethods[] = $n; }
        }
    }
    $local = ['classes' => $localClasses, 'methods' => $localMethods];

    // لایه‌ی ۳ (رفع M4): نقشه‌ی use-imports این سند — short name → FQCN
    $useMap = [];
    if (preg_match_all('/use\s+((?:\\\\)?Pure(?:\\\\[A-Za-z0-9_]+)+)(?:\s+as\s+(\w+))?\s*;/', $content, $u)) {
        foreach ($u[1] as $i => $fq) {
            $fq = ltrim($fq, '\\');
            $short = ($u[2][$i] ?? '') !== '' ? $u[2][$i] : substr($fq, (int) strrpos($fq, '\\') + 1);
            $useMap[$short] = $fq;
        }
    }

    // لایه‌ی ۴: namespace اعلام‌شده در بلوک‌ها (برای سایه‌ی FQCN) — آخرین namespace حفظ می‌شود
    $currentNs = '';
    foreach ($blocks as $block) {
        $blocksChecked++;
        if (preg_match('/(?:^|\n)\s*namespace\s+((?:\\\\)?[A-Za-z0-9_\\\\]+)\s*;/', $block, $ns)) {
            $currentNs = ltrim($ns[1], '\\');
        }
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
        // لایه‌ی ۲: نمونه‌سازی new Pure\...
        if (preg_match_all('/new\s+((?:\\\\)?Pure(?:\\\\[A-Za-z0-9_]+)+)\s*\(/', $block, $n, PREG_SET_ORDER)) {
            foreach ($n as [, $cls]) {
                checkNewCall(ltrim($cls, '\\'), $rel, $local, $violations, $whitelistChecked);
            }
        }
        // لایه‌ی ۳ (رفع M4): فراخوانی short-name بعد از use — فقط وقتی کلاس محلی نیست
        if (preg_match_all('/\b([A-Z][A-Za-z0-9_]*)::([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $block, $sc, PREG_SET_ORDER)) {
            foreach ($sc as [, $short, $meth]) {
                if (in_array($short, $localClasses, true)) { continue; } // تعریف‌محور: کلاس در خود سند است
                if (!isset($useMap[$short])) { continue; }               // بدون use شناخته‌شده
                $useImportsResolved++;
                checkStaticCall($useMap[$short], $meth, $rel, $local, $violations, $whitelistChecked);
            }
        }
        if (preg_match_all('/\bnew\s+([A-Z][A-Za-z0-9_]*)\s*\(/', $block, $sn, PREG_SET_ORDER)) {
            foreach ($sn as [, $short]) {
                if (in_array($short, $localClasses, true)) { continue; }
                if (!isset($useMap[$short])) { continue; }
                $useImportsResolved++;
                checkNewCall($useMap[$short], $rel, $local, $violations, $whitelistChecked);
            }
        }
        // لایه‌ی ۴ (رفع M3): سایه‌ی FQCN — کلاس سند با FQCN یک scaffold واقعی ولی API واگرا
        if (preg_match_all('/(?:\b(?:final\s+|abstract\s+)?(?:class|interface|trait)\b|\benum\b)\s+(\w+)/', $block, $dc)) {
            foreach ($dc[1] as $declName) {
                if ($currentNs === '' || !str_starts_with($currentNs, 'Pure\\')) { continue; }
                $fqcn = $currentNs . '\\' . $declName;
                if (!class_exists($fqcn)) { continue; } // فقط برخورد با scaffold واقعی معنا دارد
                $shadowChecks++;
                $real = array_map(static fn ($meth) => $meth->getName(), (new ReflectionClass($fqcn))->getMethods());
                preg_match_all('/function\s+([a-zA-Z_]\w*)\s*\(/', $block, $dm);
                if (count(array_intersect($real, $dm[1])) === 0) {
                    $violations[] = [
                        'file' => $rel,
                        'kind' => 'fqcn_shadow_divergent',
                        'call' => "class {$fqcn} — سند با API واگرا سایه می‌اندازد؛ متدهای واقعی scaffold: " . count($real) . '، متدهای سند: ' . implode(',', $dm[1] ?: ['—']) . ' (نام کلاس سند را تغییر دهید یا API را هم‌خوان کنید)',
                    ];
                }
            }
        }
    }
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

if ($selfTest) {
    // ---------- self-test: کشف فیکسچرها راستی‌آزمایی می‌شود (رفع M2/M3/M4 — regression درگاه) ----------
    $tmp = sys_get_temp_dir() . '/docs-api-selftest-' . bin2hex(random_bytes(4));
    if (!is_dir($tmp)) { @mkdir($tmp, 0775, true); }
    $fixtures = [
        'short-name-phantom.md' => [ // توهم short-name بعد از use — حفره‌ی M2/M4
            // متد «refresh» در blocklist نیست تا لایه‌ی ۳ (resolve کردن use-imports) مستقل اثبات شود
            'content' => "# فیکسچر\n```php\nuse Pure\\Auth\\Jwt;\n\$t = Jwt::refresh(['a' => 1], 'k');\n```\n",
            'expect' => ['whitelist_unknown_method'],
        ],
        'shadow-divergent.md' => [ // سایه‌ی FQCN با API واگرا — حفره‌ی M3
            'content' => "# فیکسچر\n```php\nnamespace Pure\\Auth;\nfinal class Jwt\n{\n    public static function issue(array \$c, string \$s): string { return ''; }\n    public static function verify(string \$t, string \$s): ?array { return null; }\n}\n```\n",
            'expect' => ['fqcn_shadow_divergent'],
        ],
        'valid-usage.md' => [ // استفاده‌ی سالم با API واقعی — نباید تخلفی داشته باشد
            'content' => "# فیکسچر\n```php\nuse Pure\\Auth\\Jwt;\n\$jwt = new Jwt('secret-key');\n\$tok = \$jwt->encode(['a' => 1], 900);\nvar_dump(\$jwt->decode(\$tok));\n```\n",
            'expect' => [],
        ],
    ];
    $selfOk = true;
    $results = [];
    foreach ($fixtures as $name => ['content' => $content, 'expect' => $expect]) {
        file_put_contents($tmp . '/' . $name, $content);
        $v = [];
        $b = 0; $w = 0; $r = 0; $s2 = 0;
        scanMarkdownFile($tmp . '/' . $name, 'self-test/' . $name, $v, $b, $w, $r, $s2);
        $kinds = array_values(array_unique(array_column($v, 'kind')));
        sort($kinds);
        $expectedSorted = $expect;
        sort($expectedSorted);
        $match = $kinds === $expectedSorted;
        $selfOk = $selfOk && $match;
        $results[] = ['fixture' => $name, 'expected' => $expect, 'detected' => $kinds, 'ok' => $match];
    }
    // پاک‌سازی دایرکتوری موقت
    foreach (glob($tmp . '/*.md') ?: [] as $fx) { @unlink($fx); }
    @rmdir($tmp);
    echo json_encode([
        'ok' => $selfOk,
        'mode' => 'self-test',
        'pure_classes_loaded' => count($pureClasses),
        'fixtures' => $results,
        'note' => 'self-test درگاه ۵ (رفع M2/M3/M4): phantom short-name + سایه‌ی FQCN واگرا + استفاده‌ی سالم — هر سه باید دقیق کشف/عبور شوند.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit($selfOk ? 0 : 1);
}

foreach ($mdFiles as ['path' => $file, 'rel' => $rel]) {
    $filesChecked++;
    scanMarkdownFile($file, $rel, $violations, $blocksChecked, $whitelistChecked, $useImportsResolved, $shadowChecks);
}

$ok = $violations === [];
echo json_encode([
    'ok' => $ok,
    'md_files_scanned' => $filesChecked,
    'php_blocks_checked' => $blocksChecked,
    'pure_classes_loaded' => count($pureClasses),
    'whitelist_calls_checked' => $whitelistChecked,
    'use_imports_resolved' => $useImportsResolved,
    'shadow_checks' => $shadowChecks,
    'blocklist_patterns' => count(HALLUCINATION_PATTERNS),
    'violations' => $violations,
    'note' => 'درگاه ۵ (رفع F1/F20/N7/M2/M3/M4): blocklist + whitelist بازتابی + resolve کردن use-imports + چک سایه‌ی FQCN (docs+references+ADR+examples+ریشه).',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
exit($ok ? 0 : 1);
