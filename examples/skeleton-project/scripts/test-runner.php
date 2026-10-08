<?php

declare(strict_types=1);

/**
 * scripts/test-runner.php (اسکلت) — Mini Test Runner پروژه
 * اجرا: bin/php scripts/test-runner.php [tests-dir] [--filter=Name]
 */

require __DIR__ . '/../src/Pure/Testing/TestRunner.php';
require __DIR__ . '/../src/autoload.php'; // کلاس‌های App و Pure برای تست‌ها

use Pure\Testing\TestRunner;

$dir = $argv[1] ?? dirname(__DIR__) . '/tests';
$filter = null;
foreach (array_slice($argv, 2) as $a) {
    if (str_starts_with($a, '--filter=')) { $filter = substr($a, 9); }
}

echo "[test-runner] اجرای تست‌ها از: {$dir}\n";
exit((new TestRunner())->runDir($dir, $filter));
