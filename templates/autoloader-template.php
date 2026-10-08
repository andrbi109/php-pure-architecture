<?php

declare(strict_types=1);

/**
 * templates/autoloader-template.php — قالب Autoload دستی (سند PS-02، C-01)
 * کپی در src/autoload.php — بدون Composer، فقط spl_autoload_register.
 */

require __DIR__ . '/Pure/Autoload/Autoloader.php';

\Pure\Autoload\Autoloader::register([
    // namespace پروژه => ریشه‌ی فایل‌ها (نگاشت PSR-4 مانند: App\User => src/App/User.php)
    'App\\' => __DIR__ . '/src/App',
    // scaffoldهای کپی‌شده از مخزن مهارت: Pure\Http\Router => src/Pure/Http/Router.php
    'Pure\\' => __DIR__ . '/src/Pure',
]);

// (اختیاری) classmap برای فایل‌های نامش نامنطبق با کلاس — سریع‌ترین حالت در Production (سند P-03):
// \Pure\Autoload\Autoloader::register([], [
//     'App\Migrations\CreateUsers' => __DIR__ . '/migrations/001_create_users.php',
// ]);
