<?php

declare(strict_types=1);

/**
 * Pure\Infra\FileCache — کش فایل‌محور با TTL و Remember (سند C-20)
 *
 * محتوا: JSON کش + metadata (expire). قفل فایل برای عملیات نوشتن.
 * درایورهای دیگر (Array، APCu) در سند C-20 پیاده‌سازی شده‌اند؛ این scaffold پایه است.
 */
namespace Pure\Infra;

final class FileCache
{
    public function __construct(private readonly string $dir, private int $defaultTtl = 300) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $file = $this->path($key);
        if (!is_file($file)) { return $default; }
        $raw = @file_get_contents($file);
        if ($raw === false) { return $default; }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['expires_at'], $data['value'])) { return $default; }
        if ($data['expires_at'] !== 0 && $data['expires_at'] < time()) {
            $this->delete($key); return $default; // TTL منقضی
        }
        return $data['value'];
    }

    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        @mkdir($this->dir, 0770, true);
        $payload = json_encode([
            'key' => $key, // کلید اصلی داخل payload ذخیره می‌شود تا flushPrefix کار کند (رفع F7)
            'expires_at' => ($ttl ?? $this->defaultTtl) > 0 ? time() + ($ttl ?? $this->defaultTtl) : 0,
            'value' => $value,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $file = $this->path($key);
        $tmp = $file . '.tmp' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $payload, LOCK_EX) === false) { return false; }
        return rename($tmp, $file); // نوشتن اتمی (سند P-18)
    }

    public function has(string $key): bool
    { return $this->get($key) !== null; }

    public function delete(string $key): void
    { @unlink($this->path($key)); }

    /** الگوی Read-through: اگر غایب بود با callback بساز و ذخیره کن */
    public function remember(string $key, ?int $ttl, callable $fn): mixed
    {
        $hit = $this->get($key);
        if ($hit !== null) { return $hit; }
        $value = $fn();
        $this->set($key, $value, $ttl);
        return $value;
    }

    /**
     * Invalidation انتخابی با Prefix (Tag-based سبک — سند C-20).
     * رفع F7: نام فایل sha1($key) است و sha1 پیشوندی نیست (sha1("user:1") رابطه‌ی
     * پیشوندی با sha1("user:") ندارد)؛ بنابراین فیلتر روی کلید اصلی ذخیره‌شده در payload انجام می‌شود.
     */
    public function flushPrefix(string $prefix): int
    {
        $n = 0;
        foreach (glob($this->dir . '/*.json') ?: [] as $f) {
            $raw = @file_get_contents($f);
            if ($raw === false) { continue; }
            $data = json_decode($raw, true);
            if (is_array($data) && isset($data['key']) && is_string($data['key'])
                && str_starts_with($data['key'], $prefix)) {
                if (@unlink($f)) { $n++; }
            }
        }
        return $n;
    }

    private function path(string $key): string
    { return $this->dir . '/' . sha1($key) . '.json'; }
}
