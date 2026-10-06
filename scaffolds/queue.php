<?php
declare(strict_types=1);

/**
 * صف کار مبتنی بر فایل — push/reserve/complete/fail با جابه‌جایی اتمیک
 * استفاده:
 *   $q = new FileQueue('/tmp/jobs');
 *   $id = $q->push(['task' => 'send-email', 'to' => 'a@b.test']);
 *   $job = $q->reserve();            // null اگر صف خالی است
 *   if (is_array($job)) {
 *       try { handle($job); $q->complete($job); }
 *       catch (Throwable) { $q->fail($job, 3); }
 *   }
 *   print_r($q->counts()); // ['pending'=>.., 'processing'=>.., 'failed'=>..]
 * نام فایل‌ها با پیشوند زمان میکرو + تصادفی؛ sort نام‌ها = FIFO تقریبی.
 * reserve با rename اتمیک انجام می‌شود تا دو کارگر یک کار را نبرند.
 */

namespace Pure\Infra;

use RuntimeException;

final class FileQueue
{
    private const DIRS = ['pending', 'processing', 'failed'];

    public function __construct(
        private readonly string $dir,
    ) {
        foreach (self::DIRS as $sub) {
            $path = $this->dir . '/' . $sub;
            if (!is_dir($path) && !mkdir($path, 0770, true) && !is_dir($path)) {
                throw new RuntimeException('cannot create queue directory: ' . $path);
            }
        }
    }

    /** افزودن کار به صف و بازگرداندن شناسه‌ی یکتا */
    public function push(array $job): string
    {
        $id = sprintf('%019d', (int) (microtime(true) * 1000000)) . '-' . bin2hex(random_bytes(4));
        $job['_id'] = $id;
        $job['_attempts'] = 0;
        $json = json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $file = $this->dir . '/pending/' . $id . '.json';
        if (file_put_contents($file, $json, LOCK_EX) === false) {
            throw new RuntimeException('cannot write job file: ' . $id);
        }
        return $id;
    }

    /** برداشتن اتمیک یک کار: rename به processing و افزودن کلید _file */
    public function reserve(): ?array
    {
        foreach (glob($this->dir . '/pending/*.json') ?: [] as $file) {
            $target = $this->dir . '/processing/' . basename($file);
            if (!@rename($file, $target)) {
                continue; // کارگر دیگر این کار را برده است
            }
            $job = json_decode((string) @file_get_contents($target), true);
            if (!is_array($job)) {
                rename($target, $this->dir . '/failed/' . basename($target));
                continue; // فایل خراب به failed می‌رود
            }
            $job['_file'] = $target;
            return $job;
        }
        return null;
    }

    /** تکمیل موفق: حذف فایل کار */
    public function complete(array $job): void
    {
        $file = (string) ($job['_file'] ?? '');
        if ($file !== '' && is_file($file)) {
            @unlink($file);
        }
    }

    /** ثبت شکست: تلاش مجدد تا maxRetries وگرنه انتقال به failed */
    public function fail(array $job, int $maxRetries = 3): bool
    {
        $file = (string) ($job['_file'] ?? '');
        if ($file === '' || !is_file($file)) {
            return false;
        }
        $job['_attempts'] = ((int) ($job['_attempts'] ?? 0)) + 1;
        if ($job['_attempts'] < $maxRetries) {
            $pending = $this->dir . '/pending/' . basename($file);
            file_put_contents($pending, json_encode($job, JSON_THROW_ON_ERROR), LOCK_EX);
            @unlink($file);
            return true; // برای تلاش مجدد برگشت به صف
        }
        return rename($file, $this->dir . '/failed/' . basename($file));
    }

    /** شمارش کارها در هر حالت */
    public function counts(): array
    {
        $out = [];
        foreach (self::DIRS as $sub) {
            $out[$sub] = count(glob($this->dir . '/' . $sub . '/*.json') ?: []);
        }
        return $out;
    }
}
