<?php

declare(strict_types=1);

/**
 * tests/dependency-scan.php — بررسی نبود هرگونه وابستگی خارجی در کل مخزن
 * (composer.json / vendor/ / package.json / namespace خارجی / require خارج از پروژه)
 * پیاده‌سازی در scripts/scan-dependencies.php؛ این فایل نقطه‌ی ورود تست است.
 * اجرا: bin/php tests/dependency-scan.php
 */

echo "[dependency-scan] اجرای اسکن از scripts/scan-dependencies.php ...\n";
require dirname(__DIR__) . '/scripts/scan-dependencies.php';
