<?php declare(strict_types=1); ?>
<!-- home.php — View نمونه (همه‌ی مقادیر با e() امن شده‌اند) -->
<section>
  <p>این یک پروژه‌ی <strong>PHP خالص</strong> است: بدون Composer، بدون فریم‌ورک، بدون vendor/.</p>
  <ul>
    <li>Autoloader دستی با <code>spl_autoload_register</code></li>
    <li>Router دستی با پارامتر تایپ‌دار: <code>/users/{id}</code></li>
    <li>Repository با PDO + Prepared Statement (سند C-15)</li>
    <li>تست با Mini Test Runner: <code>bin/php scripts/test-runner.php</code></li>
    <li>اکستنشن‌های لودشده: <?= e($extCount) ?></li>
  </ul>
</section>
