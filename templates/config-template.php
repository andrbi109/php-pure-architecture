<?php

declare(strict_types=1);

/**
 * templates/config-template.php — قالب پیکربندی پروژه (سند C-28، PS-03)
 * ترتیب بارگذاری: config.php (پایه) → dev.php|prod.php (محیط) → .env (Secret) → getenv()
 */

return [
    'app' => [
        'name' => 'MyPureApp',
        'env' => 'production',        // production | development — پیش‌فرض امن: production
        'debug' => false,             // هرگز در production true
        'timezone' => 'Asia/Tehran',
        'locale' => 'fa',
    ],
    'db' => [
        // sqlite: از SQLite3 استفاده کن (سند C-12) | mariadb: PDO با socket یا پورت 13306
        'driver' => 'sqlite',         // sqlite | mariadb | none
        'sqlite_path' => __DIR__ . '/../data/app.sqlite3',
        'mysql' => [
            'unix_socket' => __DIR__ . '/../opt/mariadb/mysql.sock', // در sandbox
            'host' => 'localhost',     // localhost یعنی socket
            'port' => 13306,
            'database' => 'app',
            'username' => 'app_user',
            'password' => '',          // از .env خوانده می‌شود — هرگز اینجا مقدار واقعی نگذار
            'charset' => 'utf8mb4',
        ],
    ],
    'session' => [
        'name' => 'APPSESS',
        'lifetime' => 7200,
    ],
    'security' => [
        // کلید HMAC برای CSRF/امضا — با scripts: bin/php -r 'echo bin2hex(random_bytes(32));'
        'hmac_secret' => '',           // از .env: APP_HMAC_SECRET
        'rate_limit' => ['max' => 60, 'window' => 60],
    ],
    'log' => [
        'file' => __DIR__ . '/../var/log/app.log',
        'level' => 'info',
    ],
];
