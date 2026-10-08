<?php

declare(strict_types=1);

/**
 * scripts/test-runner.php — Mini Test Runner خودکفا (گام ۳)
 * کشف tests/*Test.php، اجرای متدهای test*، گزارش PASS/FAIL، exit code.
 * استفاده: bin/php scripts/test-runner.php [tests-dir] [--filter=Name]
 * پیاده‌سازی کامل در scaffolds/test-runner.php (همان کد، همان کلاس).
 */

require __DIR__ . '/../scaffolds/test-runner.php';

use Pure\Testing\TestRunner;

$dir = $argv[1] ?? 'tests';
$filter = null;
foreach (array_slice($argv, 2) as $a) {
    if (str_starts_with($a, '--filter=')) { $filter = substr($a, 9); }
}

if (!is_dir($dir)) {
    fwrite(STDERR, "[test-runner] خطا: پوشه تست «{$dir}» یافت نشد.\n");
    fwrite(STDERR, "راهنما: bin/php scripts/test-runner.php tests/  (فایل‌ها *Test.php با متدهای test*)\n");
    exit(2);
}

echo "[test-runner] اجرای تست‌ها از: {$dir}\n";
exit((new TestRunner())->runDir($dir, $filter));
