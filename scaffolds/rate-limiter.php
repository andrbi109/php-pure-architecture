<?php

declare(strict_types=1);

/**
 * Pure\Security\RateLimiter — محدودکننده‌ی نرخ (سند C-50)
 *
 * الگوریتم: Sliding Window تقریبی بر پایه‌ی Timestamp آرایه (فایل/redis بدون — فقط آرایه)
 * + Fixed Window برای حالت سبک. ذخیره‌سازی با Cache قابل تزریق است.
 */
namespace Pure\Security;

final class RateLimiter
{
    /** @var array<string, array<int>> key => timestamps */
    private array $hits = [];

    public function __construct(
        private readonly int $maxAttempts,
        private readonly int $windowSeconds,
    ) {}

    /** کلید: ip|user|api_key|route */
    public static function key(string ...$parts): string
    { return implode('|', array_map('strval', $parts)); }

    /** آیا مجاز است؟ (ثبت تلاش) */
    public function tooManyAttempts(string $key): bool
    {
        $now = time();
        $window = $this->windowSeconds;
        $hits = array_values(array_filter(
            $this->hits[$key] ?? [],
            static fn (int $ts) => $ts > $now - $window
        ));
        $hits[] = $now;
        $this->hits[$key] = $hits;
        return count($hits) > $this->maxAttempts;
    }

    /** تلاش‌های باقیمانده در پنجره */
    public function remaining(string $key): int
    {
        $now = time();
        $window = $this->windowSeconds;
        $used = count(array_filter($this->hits[$key] ?? [], static fn (int $ts) => $ts > $now - $window));
        return max(0, $this->maxAttempts - $used);
    }

    /** ثانیه تا آزاد شدن (برای Retry-After) */
    public function retryAfter(string $key): int
    {
        $ts = $this->hits[$key] ?? [];
        if ($ts === []) { return 0; }
        $oldest = min($ts);
        return max(1, ($oldest + $this->windowSeconds) - time());
    }

    /** پاک‌سازی تلاش‌های یک key پس از موفقیت (مثلاً Login موفق) */
    public function clear(string $key): void { unset($this->hits[$key]); }

    /** هدرهای X-RateLimit-* برای Response */
    public function headers(string $key): array
    {
        return [
            'X-RateLimit-Limit' => (string) $this->maxAttempts,
            'X-RateLimit-Remaining' => (string) $this->remaining($key),
            'X-RateLimit-Reset' => (string) (time() + $this->windowSeconds),
        ];
    }
}

/**
 * RateLimiter ماندگار (بین Requestها) با فایل — در PHP خالص هیچ حافظه‌ی مشترک بین
 * پروسه‌های FPM وجود ندارد؛ بنابراین از FileStore استفاده می‌شود (سند C-50 بخش Design).
 * رفع F16: خواندن «بعد از» قفل انجام می‌شود (قبلاً read-before-lock یک hit گم می‌کرد)
 * و remaining/retryAfter/clear هم با خواندن زیر قفل اشتراکی اضافه شدند.
 */
final class FileRateLimiter
{
    public function __construct(
        private readonly string $dir,           // data/ratelimit/
        private readonly int $maxAttempts,
        private readonly int $windowSeconds,
    ) {}

    public function tooManyAttempts(string $key): bool
    {
        $hits = $this->mutate($key, static fn (array $hits): array => [...$hits, time()]);
        return count($hits) > $this->maxAttempts;
    }

    /** تلاش‌های باقیمانده در پنجره (خواندن زیر قفل اشتراکی) */
    public function remaining(string $key): int
    {
        $used = count($this->activeHits($key));
        return max(0, $this->maxAttempts - $used);
    }

    /** ثانیه تا آزاد شدن (برای Retry-After) */
    public function retryAfter(string $key): int
    {
        $hits = $this->activeHits($key);
        if ($hits === []) { return 0; }
        $oldest = min($hits);
        return max(1, ($oldest + $this->windowSeconds) - time());
    }

    /** پاک‌سازی پس از موفقیت (مثلاً Login موفق) */
    public function clear(string $key): void
    {
        @unlink($this->dir . '/' . sha1($key) . '.json');
    }

    /** @return array<int,int> تلاش‌های داخل پنجره — با قفل اشتراکی */
    private function activeHits(string $key): array
    {
        @mkdir($this->dir, 0770, true);
        $file = $this->dir . '/' . sha1($key) . '.json';
        if (!is_file($file)) { return []; }
        $fp = fopen($file, 'r');
        if ($fp === false) { return []; }
        flock($fp, LOCK_SH);
        $raw = stream_get_contents($fp) ?: '[]';
        flock($fp, LOCK_UN);
        fclose($fp);
        $data = json_decode($raw, true);
        $now = time();
        $window = $this->windowSeconds; // static fn نمی‌تواند $this بگیرد — با متغیر محلی
        return array_values(array_filter(is_array($data) ? $data : [], static fn ($ts) => is_int($ts) && $ts > $now - $window));
    }

    /** خواندن-اصلاح-نوشتن در یک بخش بحرانی (قفل انحصاری قبل از خواندن — رفع F16) */
    private function mutate(string $key, \Closure $fn): array
    {
        @mkdir($this->dir, 0770, true);
        $file = $this->dir . '/' . sha1($key) . '.json';
        $fp = fopen($file, 'c+');
        if ($fp === false) { throw new \RuntimeException('rate limiter store unavailable'); }
        flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp) ?: '[]'; // خواندن زیر قفل، نه قبل از آن
        $data = json_decode($raw, true);
        $now = time();
        $window = $this->windowSeconds; // static fn نمی‌تواند $this بگیرد — با متغیر محلی
        $hits = array_values(array_filter(is_array($data) ? $data : [], static fn ($ts) => is_int($ts) && $ts > $now - $window));
        $hits = $fn($hits);
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode(array_slice($hits, -$this->maxAttempts * 2)));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        return $hits;
    }
}
