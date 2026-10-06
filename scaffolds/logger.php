<?php

declare(strict_types=1);

/**
 * Pure\Logging\Logger — Logger سبک با Handler و Formatter (سند C-44)
 *
 * سطوح: debug, info, warning, error, critical. فرمت JSON Lines یا خطی.
 * Rotation بر اساس اندازه (سند C-44 بخش Implementation).
 */
namespace Pure\Logging;

final class Logger
{
    public const LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3, 'critical' => 4];

    public function __construct(
        private readonly string $file,
        private readonly int $minLevel = 1,        // info
        private readonly bool $jsonFormat = true,
        private readonly int $maxSizeBytes = 5_000_000, // 5MB → rotation
    ) {}

    public function debug(string $msg, array $ctx = []): void { $this->log('debug', $msg, $ctx); }
    public function info(string $msg, array $ctx = []): void { $this->log('info', $msg, $ctx); }
    public function warning(string $msg, array $ctx = []): void { $this->log('warning', $msg, $ctx); }
    public function error(string $msg, array $ctx = []): void { $this->log('error', $msg, $ctx); }
    public function critical(string $msg, array $ctx = []): void { $this->log('critical', $msg, $ctx); }

    public function log(string $level, string $msg, array $ctx = []): void
    {
        $levelNum = self::LEVELS[$level] ?? throw new \InvalidArgumentException("bad level {$level}");
        if ($levelNum < $this->minLevel) { return; }

        // ضد Log Injection: پاک‌سازی کاراکترهای کنترلی از پیام (سند S-48)
        $msg = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $msg) ?? $msg;
        foreach ($ctx as $k => $v) {
            if (is_string($v)) { $ctx[$k] = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v) ?? $v; }
        }

        $line = $this->jsonFormat
            ? json_encode(['ts' => date('c'), 'level' => $level, 'msg' => $msg, 'ctx' => $ctx],
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL
            : sprintf("[%s] %s: %s %s\n", date('Y-m-d H:i:s'), strtoupper($level), $msg, $ctx ? json_encode($ctx) : '');

        $this->rotateIfNeeded();
        @file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX);
    }

    /** Handler دوم (نمونه: stderr برای CLI — زنجیره‌ی کامل Handlerها در سند C-44) */
    public function logToStderr(string $level, string $msg, array $ctx = []): void
    {
        if ((self::LEVELS[$level] ?? 0) < $this->minLevel) { return; }
        fwrite(STDERR, sprintf("[%s] %s: %s\n", strtoupper($level), date('H:i:s'), $msg));
    }

    private function rotateIfNeeded(): void
    {
        clearstatcache(true, $this->file);
        if (!is_file($this->file) || filesize($this->file) < $this->maxSizeBytes) { return; }
        $rotated = $this->file . '.' . date('Ymd-His') . '.1';
        @rename($this->file, $rotated);
        // نگه‌داری ۵ فایل قبلی
        $olds = glob($this->file . '.*.1') ?: [];
        sort($olds);
        while (count($olds) > 5) { @unlink(array_shift($olds)); }
    }
}
