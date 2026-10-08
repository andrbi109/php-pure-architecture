<?php

declare(strict_types=1);

/** routes.php — ثبت مسیرها (سند C-04) */

use App\Controllers\HomeController;
use App\Controllers\UserController;
use App\Repositories\UserRepository;
use Pure\Db\PDOFactory;
use Pure\Http\Router;

/** ساخت UserRepository فقط اگر دیتابیس واقعاً در دسترس است (Lazy + graceful degradation) */
function buildUserRepository(): ?UserRepository
{
    // 1) SQLite با PDO (اگر pdo_sqlite موجود بود)
    if (extension_loaded('pdo_sqlite')) {
        $pdo = new PDO('sqlite:' . __DIR__ . '/../data/app.sqlite3');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new UserRepository($pdo);
        $repo->createTable();
        return $repo;
    }
    // 2) MariaDB کاربر-فضا (اگر socket موجود بود)
    $sock = __DIR__ . '/../opt/mariadb/mysql.sock';
    // رفع N1: Unix socket فایل معمولی نیست؛ is_file روی socket همیشه false برمی‌گرداند
    // (probe: is_file=false / file_exists=true / filetype="socket") و شاخه‌ی MariaDB
    // هرگز اجرا نمی‌شد. file_exists fileType socket را هم true می‌دهد.
    if (file_exists($sock) && class_exists(PDO::class)) {
        try {
            $pdo = PDOFactory::mariadbViaSocket([
                'socket' => $sock,
                'database' => 'skeleton',
                'username' => get_current_user(),
            ]);
            $repo = new UserRepository($pdo);
            $repo->createTable('mysql'); // DDL با گویش هدف (رفع F21: قبلاً صدا زده نمی‌شد)
            return $repo;
        } catch (\Throwable) {
            return null;
        }
    }
    return null; // دمو بدون DB — صفحه با پیام شفاف
}

/** @var Router $router (از Front Controller می‌آید) */
$router->get('/', [new HomeController(), 'index']);
$router->get('/users', [new UserController(buildUserRepository()), 'index']);
$router->get('/users/{id:\d+}', [new UserController(buildUserRepository()), 'show']);
$router->post('/api/users', [new UserController(buildUserRepository()), 'store']);
