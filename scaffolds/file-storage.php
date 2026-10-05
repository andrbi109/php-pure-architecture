<?php
declare(strict_types=1);

/**
 * ذخیره‌سازی فایل محلی — مسیر امن داخل root و URL امضاشده‌ی موقت
 * استفاده:
 *   $fs = new FileStorage('/var/data', 'hmac-secret');
 *   $fs->put('uploads/2024/a.png', $binary);
 *   $bytes = $fs->get('uploads/2024/a.png');
 *   $fs->exists('uploads/2024/a.png'); $fs->delete('uploads/2024/a.png');
 *   $url = $fs->tempUrl('uploads/2024/a.png', 300);
 *   $ok  = $fs->verifyTempUrl('uploads/2024/a.png', $expires, $sig);
 * مسیر نسبی پاک‌سازی می‌شود ('..'، NUL و جداکننده‌ی ویندوز حذف) تا خروج از root
 * ناممکن باشد؛ امضای URL با HMAC-SHA256 و مقایسه با hash_equals انجام می‌شود.
 */

namespace Pure\Infra;

use RuntimeException;

final class FileStorage
{
    public function __construct(
        private readonly string $root,
        private readonly string $signingSecret,
    ) {
        if (!is_dir($root) && !mkdir($root, 0770, true) && !is_dir($root)) {
            throw new RuntimeException('cannot create storage root: ' . $root);
        }
    }

    /** پاک‌سازی مسیر نسبی: بدون '..'، بدون NUL، بدون شاخه‌های خالی */
    private function cleanRel(string $relPath): string
    {
        $parts = [];
        foreach (explode('/', str_replace(['\\', "\0", '..'], '/', $relPath)) as $part) {
            if ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        if ($parts === []) {
            throw new RuntimeException('empty storage path');
        }
        return implode('/', $parts);
    }

    /** مسیر کامل امن داخل root */
    private function fullPath(string $relPath): string
    {
        return rtrim($this->root, '/\\') . '/' . $this->cleanRel($relPath);
    }

    /** نوشتن محتوا با ساخت بازگشتی پوشه‌ها */
    public function put(string $relPath, string $content): bool
    {
        $path = $this->fullPath($relPath);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            return false;
        }
        return file_put_contents($path, $content, LOCK_EX) !== false;
    }

    /** خواندن محتوا؛ null اگر فایل نیست یا خوانده نشد */
    public function get(string $relPath): ?string
    {
        $data = @file_get_contents($this->fullPath($relPath));
        return $data === false ? null : $data;
    }

    /** حذف فایل؛ false اگر فایل وجود نداشت یا حذف نشد */
    public function delete(string $relPath): bool
    {
        return @unlink($this->fullPath($relPath));
    }

    /** وجود فایل در root */
    public function exists(string $relPath): bool
    {
        return is_file($this->fullPath($relPath));
    }

    /** URL عمومی (بدون امضا) */
    public function url(string $relPath): string
    {
        return '/storage/' . $this->cleanRel($relPath);
    }

    /** URL موقت با انقضا و امضای HMAC روی path+expires */
    public function tempUrl(string $relPath, int $ttlSeconds = 300): string
    {
        $expires = time() + max(1, $ttlSeconds);
        return $this->url($relPath) . '?expires=' . $expires . '&sig=' . $this->signature($relPath, $expires);
    }

    /** اعتبارسنجی URL موقت: انقضا و مقایسه‌ی امن امضا */
    public function verifyTempUrl(string $relPath, int $expires, string $sig): bool
    {
        if ($expires < time()) {
            return false; // منقضی شده
        }
        return hash_equals($this->signature($relPath, $expires), $sig);
    }

    /** امضای HMAC-SHA256 روی مسیر پاک‌شده + زمان انقضا */
    private function signature(string $relPath, int $expires): string
    {
        return hash_hmac('sha256', $this->cleanRel($relPath) . '|' . $expires, $this->signingSecret);
    }
}
