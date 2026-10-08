<?php

declare(strict_types=1);

/** routes.php — ثبت مسیرها (سند C-04) */

use App\Controllers\HomeController;
use App\Controllers\UserController;

// رفع M1 (نقد v1.2.0): منطق اتصال دیتابیس با مسیر socket درست به db-connection.php منتقل شد؛
// اینجا فقط مسیرها ثبت می‌شوند. درگاه ۷ همین فایل واقعی را بارگذاری و روی MariaDB اجرا می‌کند.
require_once __DIR__ . '/db-connection.php';

/** @var Router $router (از Front Controller می‌آید) */
$router->get('/', [new HomeController(), 'index']);
$router->get('/users', [new UserController(buildUserRepository()), 'index']);
$router->get('/users/{id:\d+}', [new UserController(buildUserRepository()), 'show']);
$router->post('/api/users', [new UserController(buildUserRepository()), 'store']);
