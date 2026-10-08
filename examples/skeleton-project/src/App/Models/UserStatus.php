<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Enum وضعیت کاربر — در فایل مستقل (رفع F21).
 * درس این یافته: enum تودرتو در User.php باعث فتال «Class not found» در اولین
 * مرجع (UserRepository::findActive) می‌شد، چون Autoloader فایل‌ها را per-class
 * نگاشت می‌کند و graceful degradation مسیر DB در sandbox آن را پنهان کرده بود.
 */
enum UserStatus: string
{
    case Active = 'active';
    case Pending = 'pending';
    case Blocked = 'blocked';
}
