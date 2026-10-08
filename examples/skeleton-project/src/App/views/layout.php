<?php declare(strict_types=1); ?>
<!doctype html>
<!-- layout.php — Layout پایه با Escape خودکار از طریق e() -->
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<title><?= e($title ?? 'Pure Skeleton') ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body{font-family:Tahoma,sans-serif;max-width:720px;margin:2rem auto;padding:0 1rem;background:#fafafa;color:#222}
header{border-bottom:2px solid #4f46e5;padding-bottom:.5rem} a{color:#4f46e5}
table{border-collapse:collapse;width:100%} td,th{border:1px solid #ddd;padding:.4rem;text-align:left}
.badge{background:#dcfce7;color:#166534;padding:.1rem .5rem;border-radius:.4rem;font-size:.85rem}
.notice{background:#fef3c7;border:1px solid #f59e0b;padding:.6rem;border-radius:.4rem}
</style>
</head>
<body>
<header><h1><?= e($title ?? '') ?></h1><p>PHP <?= e($phpVersion ?? PHP_VERSION) ?> — صفر وابستگی</p></header>
<nav><a href="/">خانه</a> · <a href="/users">کاربران</a> · <a href="/api/users" onclick="return false">POST /api/users</a></nav>
<?= $content ?>
<footer><small>اسکلت پروژه php-pure-architecture — bin/php -S 127.0.0.1:8000 -t public</small></footer>
</body>
</html>
