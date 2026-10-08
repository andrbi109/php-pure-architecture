<?php

declare(strict_types=1);

/**
 * Pure\Core\Config — مدیریت پیکربندی + پارسر .env دستی (سند C-28)
 *
 * ترتیب بارگذاری: پیش‌فرض فایل PHP → فایل محیط (config/prod.php) → متغیرهای .env → getenv()
 */
namespace Pure\Core;

final class Config
{
    /** @var array<string,mixed> */
    private array $items = [];

    /** بارگذاری فایل‌های PHP پشت‌سرهم (فایل بعدی فقط override می‌کند) */
    public function load(string ...$files): self
    {
        foreach ($files as $file) {
            if (!is_file($file)) { continue; }
            $data = require $file;
            if (is_array($data)) { $this->items = self::merge($this->items, $data); }
        }
        return $this;
    }

    /** ثبت دستی یک کلید (برای تست) */
    public function set(string $key, mixed $value): void
    {
        $ref = &$this->items;
        foreach (explode('.', $key) as $part) { $ref = &$ref[$part]; }
        $ref = $value;
    }

    /** خواندن با dot-notation و پیش‌فرض */
    public function get(string $key, mixed $default = null): mixed
    {
        $ref = $this->items;
        foreach (explode('.', $key) as $part) {
            if (!is_array($ref) || !array_key_exists($part, $ref)) { return $default; }
            $ref = $ref[$part];
        }
        return $ref;
    }

    /** خواندن الزامی — نبود کلید = خطای Boot (سند C-28: اعتبارسنجی Config در Boot) */
    public function require(string $key): mixed
    {
        if (!$this->has($key)) { throw new \RuntimeException("config: missing required key '{$key}'"); }
        return $this->get($key);
    }

    public function has(string $key): bool
    {
        $ref = $this->items;
        foreach (explode('.', $key) as $part) {
            if (!is_array($ref) || !array_key_exists($part, $ref)) { return false; }
            $ref = $ref[$part];
        }
        return true;
    }

    /** پارسر .env ساده: KEY=value — بدون کتابخانه (سند S-43) */
    public function loadEnv(string $envFile): self
    {
        if (!is_file($envFile)) { return $this; }
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) { continue; }
            $pos = strpos($line, '=');
            if ($pos === false) { continue; }
            $key = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            // حذف نقل‌قول‌ها
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && str_ends_with($value, $value[0])) {
                $value = substr($value, 1, -1);
            }
            if (getenv($key) === false) { putenv("{$key}={$value}"); }
        }
        return $this;
    }

    /** خواندن متغیر محیط با پیش‌فرض */
    public static function env(string $key, mixed $default = null): mixed
    {
        $v = getenv($key);
        return $v === false ? $default : $v;
    }

    /** اعتبارسنجی کلیدهای الزامی در Boot (fail fast) */
    public function validate(array $requiredKeys): void
    {
        $missing = [];
        foreach ($requiredKeys as $k) { if (!$this->has($k)) { $missing[] = $k; } }
        if ($missing) { throw new \RuntimeException('config validation failed, missing: ' . implode(', ', $missing)); }
    }

    private static function merge(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            $a[$k] = (is_array($v) && isset($a[$k]) && is_array($a[$k])) ? self::merge($a[$k], $v) : $v;
        }
        return $a;
    }
}
