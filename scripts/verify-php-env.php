<?php

declare(strict_types=1);

/**
 * scripts/verify-php-env.php — Pre-Flight: بررسی نسخه PHP (حداقل 8.2) و اکستنشن‌ها
 * خروجی JSON: {php_ok, version, extensions{...}, missing[], sapi, sqlite_note}
 * استفاده: bin/php scripts/verify-php-env.php [--config=path/to/env-config.json]
 */

$configPath = 'templates/env-config.json';
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--config=')) { $configPath = substr($a, 9); }
}

$required = ['pdo', 'mbstring', 'json', 'openssl', 'sodium'];
$projectRoot = dirname(__DIR__);
if (is_file($projectRoot . '/' . $configPath) || is_file($configPath)) {
    $file = is_file($configPath) ? $configPath : $projectRoot . '/' . $configPath;
    $cfg = json_decode((string) file_get_contents($file), true);
    if (is_array($cfg) && isset($cfg['extensions_required']) && is_array($cfg['extensions_required'])) {
        $required = $cfg['extensions_required'];
    }
}

$version = PHP_VERSION;
$minOk = version_compare($version, '8.2.0', '>=');
$extensions = [];
$missing = [];
foreach ($required as $ext) {
    $loaded = extension_loaded((string) $ext);
    $extensions[(string) $ext] = $loaded;
    if (!$loaded) { $missing[] = (string) $ext; }
}

// نکته‌ی شناخته‌شده sandbox: pdo_sqlite غایب است ولی sqlite3 موجود
$hasPdoSqlite = extension_loaded('pdo_sqlite');
$hasSqlite3 = extension_loaded('sqlite3');

echo json_encode([
    'php_ok' => $minOk,
    'version' => $version,
    'min_required' => '8.2.0',
    'sapi' => PHP_SAPI,
    'extensions' => $extensions,
    'missing' => $missing,
    'sqlite' => [
        'pdo_sqlite' => $hasPdoSqlite,
        'sqlite3' => $hasSqlite3,
        'advice' => $hasSqlite3 && !$hasPdoSqlite
            ? 'از new SQLite3() استفاده کن (بیلد استاتیک معمولاً pdo_sqlite ندارد — سند C-12)'
            : 'ok',
    ],
    'banned_functions_loaded' => array_map('function_exists', ['eval', 'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen']),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;

exit(($minOk && $missing === []) ? 0 : 1);
