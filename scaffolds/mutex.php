<?php
declare(strict_types=1);

/**
 * قفل فایل بین‌پردازه‌ای — همگام‌سازی با flock و مهلت انتظار
 * استفاده:
 *   $mutex = new FileMutex(sys_get_temp_dir());
 *   if ($mutex->acquire('report')) {
 *       try { doHeavyWork(); } finally { $mutex->release('report'); }
 *   }
 *   // یا ساده‌تر با آزادسازی تضمینی:
 *   $result = $mutex->withLock('report', fn() => doHeavyWork(), 10);
 * به‌دست‌آوردن قفل: flock غیرمسدودکننده در حلقه با مکث کوتاه تا timeout.
 */

namespace Pure\Infra;

use RuntimeException;

final class FileMutex
{
    /** @var array<string, resource> دستگیره‌های فایل قفل‌های گرفته‌شده */
    private array $handles = [];

    public function __construct(
        private readonly string $dir,
    ) {
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('cannot create mutex directory: ' . $dir);
        }
    }

    /** تلاش برای گرفتن قفل انحصاری تا timeout ثانیه */
    public function acquire(string $name, int $timeoutSeconds = 5): bool
    {
        if (isset($this->handles[$name])) {
            return true; // در همین شیء قبلاً گرفته شده
        }
        $handle = fopen($this->path($name), 'c+');
        if ($handle === false) {
            return false;
        }
        $deadline = microtime(true) + max(0, $timeoutSeconds);
        while (true) {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $this->handles[$name] = $handle;
                return true;
            }
            if (microtime(true) >= $deadline) {
                fclose($handle);
                return false;
            }
            usleep(10_000); // ۱۰ میلی‌ثانیه پیش از تلاش بعدی
        }
    }

    /** آزادسازی و بستن قفل */
    public function release(string $name): void
    {
        if (!isset($this->handles[$name])) {
            return;
        }
        $handle = $this->handles[$name];
        flock($handle, LOCK_UN);
        fclose($handle);
        unset($this->handles[$name]);
    }

    /** اجرای تابع زیر قفل؛ آزادسازی در finally تضمین می‌شود */
    public function withLock(string $name, callable $fn, int $timeout = 5): mixed
    {
        if (!$this->acquire($name, $timeout)) {
            throw new RuntimeException('cannot acquire lock: ' . $name);
        }
        try {
            return $fn();
        } finally {
            $this->release($name);
        }
    }

    /** مسیر امن فایل قفل (بدون جداکننده و ..) */
    private function path(string $name): string
    {
        $safe = str_replace(['/', '\\', "\0", '..'], '_', $name);
        return rtrim($this->dir, '/\\') . '/' . $safe . '.lock';
    }
}
