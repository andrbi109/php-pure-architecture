<?php

declare(strict_types=1);

/**
 * Autoloader دستی پروژه (بدون Composer) — سند PS-02
 * نگاشت: App\ => src/App ، Pure\ => src/Pure
 */
require __DIR__ . '/Pure/Autoload/Autoloader.php';

\Pure\Autoload\Autoloader::register([
    'App\\' => __DIR__ . '/App',
    'Pure\\' => __DIR__ . '/Pure',
]);

// Helperهای قالب (توابع سراسری فقط برای Viewها — سند C-33)
require __DIR__ . '/App/Support/helpers.php';
