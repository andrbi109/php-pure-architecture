<?php

declare(strict_types=1);

/**
 * پیکربندی اسکلت — سند PS-03
 * Secretها از .env (خارج از webroot)؛ اینجا فقط مقادیر غیرحساس.
 */

return [
    'app' => [
        'name' => 'Pure Skeleton',
        'env' => 'development',            // production | development
        'timezone' => 'Asia/Tehran',
    ],
    'db' => [
        // اگر pdo_sqlite موجود بود → SQLite؛ در بیلد استاتیک معمولاً نیست → MariaDB یا demo بدون DB
        'sqlite_path' => __DIR__ . '/../data/app.sqlite3',
        'mysql' => [
            'unix_socket' => __DIR__ . '/../opt/mariadb/mysql.sock',
            'host' => 'localhost',         // localhost => socket
            'port' => 13306,
            'database' => 'skeleton',
            'username' => '',              // پیش‌فرض: get_current_user() (socket auth)
            'password' => '',
            'charset' => 'utf8mb4',
        ],
    ],
    'log' => [
        'file' => __DIR__ . '/../var/log/app.log',
    ],
];
