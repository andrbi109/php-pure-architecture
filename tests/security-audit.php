<?php

declare(strict_types=1);

/**
 * tests/security-audit.php — امنیت‌سنجی مخزن (مشابه مخزن مرجع)
 * بررسی با token_get_all (نه regex خام):
 *  1) declare(strict_types=1) در همه‌ی فایل‌های PHP
 *  2) توابع ممنوع: eval/exec/shell_exec/system/passthru/proc_open/popen (به‌جز فراخوانی متد ->exec و SQLite3::exec)
 *  3) randomness ناامن: rand/mt_rand (باید random_bytes/random_int باشد)
 *  4) unserialize روی داده‌ی بالقوه کاربر (هشدار)
 * اجرا: bin/php tests/security-audit.php
 */

$root = dirname(__DIR__);
$violations = [];
$checked = 0;

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$files = [];
foreach ($it as $f) {
    if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) { $files[] = $f->getPathname(); }
}
sort($files);

const BANNED = ['eval', 'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen'];
const UNSAFE_RANDOM = ['rand', 'mt_rand', 'srand'];

foreach ($files as $file) {
    $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
    $code = (string) file_get_contents($file);
    $checked++;

    // ---------- ۱) strict_types ----------
    if (!preg_match('/<\?php\s+declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;/A', $code)) {
        // A = anchored به ابتدای رشته (فقط اگر بلافاصله بعد از <?php بیاید)
        // فایل‌های entry ممکن است متن/کامنت قبل از declare داشته باشند؛ حالت دوم: declare در ۵ خط اول
        $head = implode("\n", array_slice(explode("\n", $code), 0, 6));
        if (!str_contains($head, 'declare(strict_types=1);') && !preg_match('/declare\s*\(\s*strict_types\s*=\s*1\s*\)/', $head)) {
            $violations[] = ['file' => $rel, 'type' => 'strict_types', 'msg' => 'declare(strict_types=1); در ابتدای فایل نیست'];
        }
    }

    // ---------- توکن‌ها ----------
    $tokens = @token_get_all($code);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t)) { continue; }
        if ($t[0] !== T_STRING) { continue; }
        $name = strtolower($t[1]);

        // نام تابع باید بلافاصله با '(' بیاید و قبلش '->' یا '::' نباشد (فراخوانی متد مجاز است)
        if (!in_array($name, [...BANNED, ...UNSAFE_RANDOM], true)) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT], true)) { $j++; }
        if (!isset($tokens[$j]) || $tokens[$j] !== '(') { continue; }
        $prev = $i - 1;
        while ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) { $prev--; }
        $prevTok = $prev >= 0 ? $tokens[$prev] : null;
        $isMethodCall = is_array($prevTok) && in_array($prevTok[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_PAAMAYIM_NEKUDOTAYIM, T_NULLSAFE_OBJECT_OPERATOR], true);
        // تعریف متد به نام ممنوع (مثل public function exec در LazyPDO) تخلف نیست
        $isFuncDecl = is_array($prevTok) && in_array($prevTok[0], [T_FUNCTION, T_FN], true);
        if ($isMethodCall || $isFuncDecl) { continue; }

        // exec به‌عنوان تابع سراسری فقط برای SQLite3::open -> exec دیده می‌شود؛ تابع ممنوع است:
        $violations[] = ['file' => $rel, 'type' => 'banned_function', 'msg' => "تابع ممنوع: {$name}() در خط {$t[2]}"];
    }

    // ---------- ۴) unserialize ----------
    foreach ($tokens as $idx => $t) {
        if (is_array($t) && $t[0] === T_STRING && strtolower($t[1]) === 'unserialize') {
            $violations[] = ['file' => $rel, 'type' => 'unserialize', 'msg' => "unserialize استفاده شده (خط {$t[2]}) — برای ورودی کاربر ممنوع، JSON جایگزین"];
        }
    }

    // ---------- ۵) declare تکراری (رفع F9: الگوی شکننده — یک require بینابینی فتال compile می‌دهد) ----------
    $nDeclare = 0;
    foreach ($tokens as $tk) {
        if (is_array($tk) && $tk[0] === T_DECLARE) { $nDeclare++; }
    }
    if ($nDeclare > 1) {
        $violations[] = ['file' => $rel, 'type' => 'duplicate_declare', 'msg' => "declare(strict_types=1) {$nDeclare} بار تکرار شده است — فقط یک‌بار مجاز"];
    }
}

$ok = $violations === [];
echo "[security-audit] فایل‌های بررسی‌شده: {$checked}\n";
echo json_encode([
    'ok' => $ok,
    'checked_files' => $checked,
    'banned_functions' => BANNED,
    'violations' => $violations,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
exit($ok ? 0 : 1);
