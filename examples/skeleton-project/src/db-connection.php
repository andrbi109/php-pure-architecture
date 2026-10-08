<?php

declare(strict_types=1);

/**
 * db-connection.php — اتصال دیتابیس اسکلت (رفع M1 — نقد عمیق v1.2.0)
 *
 * چرا این منطق از routes.php جدا شد؟ در v1.2.0 ساخت UserRepository داخل routes.php بود
 * و مسیر socket با یک «..» کم محاسبه می‌شد: src/../opt به skeleton-project/opt می‌رسید
 * در حالی که دیمن MariaDB در ریشه‌ی مخزن یعنی repo-root/opt بالا می‌آید
 * (scripts/mariadb-start.sh → SOCK="$PROJECT_ROOT/opt/mariadb/mysql.sock").
 * آن پل فقط با یک symlink نامرئی و کامیت‌نشده در workspace نویسنده کار می‌کرد؛ در clone
 * تازه «POST → 201» قابل بازتولید نبود (یافته‌ی M1 — شدت بالا). درس: «هر wiring باید
 * در درگاهی اجرا شود» — درگاه ۷ (tests/integration-test.php) حالا همین فایل واقعی را
 * بارگذاری می‌کند و چرخه‌ی کامل write را روی آن اجرا می‌کند (سناریوی wiring).
 *
 * ترتیب تشخیص socket (اولین موجود):
 *   ۱) متغیر محیطی MARIADB_SOCK — authoritative برای چیدمان‌های سفارشی (.env.example)
 *   ۲) repo-root/opt/mariadb/mysql.sock   — چیدمان پیش‌فرض مخزن (examples/skeleton-project/src → سه سطح بالا)
 *   ۳) <والد مخزن>/opt/mariadb/mysql.sock  — اسکلت داخل پروژه‌ی دیگری کپی شده
 *   ۴) skeleton-project/opt/mariadb/mysql.sock — چیدمان قدیمی (legacy؛ پل symlink قبلی)
 *
 * رفع N1 (حفظ‌شده): بررسی وجود socket با file_exists نه is_file — Unix socket فایل
 * معمولی نیست و is_file همیشه false برمی‌گرداند (probe: is_file=false، file_exists=true،
 * filetype="socket") — همین یک کلمه بود که در v1.0.0 شاخه‌ی MariaDB را کور کرده بود.
 */

use App\Repositories\UserRepository;
use Pure\Db\PDOFactory;

/** کاندیداهای مسیر socket به ترتیب اولویت (بدون بررسی وجود — برای تست و پیام‌های خطا) */
function mariadbSocketCandidates(): array
{
    return [
        // چیدمان پیش‌فرض مخزن: src (سه سطح بالا) → examples/skeleton-project → examples → ریشه‌ی مخزن
        dirname(__DIR__, 3) . '/opt/mariadb/mysql.sock',
        // اسکلت یک سطح عمیق‌تر کپی شده (مثلاً apps/skeleton-project)
        dirname(__DIR__, 2) . '/opt/mariadb/mysql.sock',
        // legacy: opt داخل خود skeleton-project (پل symlink قدیمی v1.2.0)
        dirname(__DIR__, 1) . '/opt/mariadb/mysql.sock',
    ];
}

/** socket موجود را برمی‌گرداند یا null (env اولویت مطلق دارد — پیکربندی صریح بر کشف خودکار مقدم است) */
function resolveMariadbSocket(): ?string
{
    $envSock = getenv('MARIADB_SOCK');
    if (is_string($envSock) && $envSock !== '') {
        return $envSock; // اگر مسیر اشتباه باشد، خطای فکتوری شفاف بالا می‌آید (نه مسیر غلط خاموش)
    }
    foreach (mariadbSocketCandidates() as $candidate) {
        if (file_exists($candidate)) { // رفع N1: file_exists نه is_file (socket فایل معمولی نیست)
            return $candidate;
        }
    }
    return null;
}

/** ساخت UserRepository فقط اگر دیتابیس واقعاً در دسترس است (Lazy + graceful degradation) */
function buildUserRepository(): ?UserRepository
{
    // ۱) SQLite با PDO (اگر pdo_sqlite موجود بود)
    if (extension_loaded('pdo_sqlite')) {
        $pdo = new PDO('sqlite:' . __DIR__ . '/../data/app.sqlite3');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $repo = new UserRepository($pdo);
        $repo->createTable();
        return $repo;
    }
    // ۲) MariaDB کاربر-فضا (رفع M1: socket از resolveMariadbSocket با کاندیدهای درست می‌آید)
    $sock = resolveMariadbSocket();
    if ($sock !== null && class_exists(PDO::class)) {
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
