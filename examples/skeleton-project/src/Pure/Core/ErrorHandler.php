<?php

declare(strict_types=1);

/**
 * Pure\Core\ErrorHandler — خطاگیری سراسری (سند C-45، S-47)
 *
 * - تبدیل Warning/Notice به Exception (سند T-04)
 * - در Development: پیام کامل؛ در Production: فقط Error ID + پیام عمومی، لاگ کامل در فایل
 * - register_shutdown_function برای خطاهای fatal
 */
namespace Pure\Core;

final class ErrorHandler
{
    private static bool $registered = false;
    private static string $logFile = '';
    private static bool $debug = false;
    /** شناسه‌ی آخرین خطای گزارش‌شده (برای پیام 500 در Production — سند S-47) */
    public static ?string $lastErrorId = null;

    public static function register(bool $debug = false, string $logFile = ''): void
    {
        if (self::$registered) { return; }
        self::$registered = true;
        self::$debug = $debug;
        self::$logFile = $logFile;

        // تبدیل همه‌ی PHP errors به ErrorException
        set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
            // خطاهای داخل suppress (@) با سطح گزارش‌شده 0 نادیده گرفته می‌شوند
            if (!(error_reporting() & $no)) { return false; }
            throw new \ErrorException($str, 0, $no, $file, $line);
        });

        set_exception_handler(static function (\Throwable $e): void {
            self::report($e);
            // پاسخ مناسب محیط CLI/HTTP
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, '[error] ' . $e->getMessage() . PHP_EOL);
                exit(1);
            }
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
            echo self::$debug
                ? '[500] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine()
                : '[500] internal error, id: ' . (self::$lastErrorId ?? 'unknown'); // رفع N8-+: مرجع property با $ — بدون آن خودِ مسیر production فتال می‌شد
        });

        register_shutdown_function(static function (): void {
            $e = error_get_last();
            if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                self::logLine('critical', sprintf('fatal: %s @ %s:%d', $e['message'], $e['file'], $e['line']));
            }
        });
    }

    /** گزارش خطا: لاگ کامل + Error ID برای کاربر در Production */
    public static function report(\Throwable $e): void
    {
        self::$lastErrorId = bin2hex(random_bytes(4));
        self::logLine('error', sprintf(
            '[%s] %s: %s @ %s:%d%s',
            self::$lastErrorId,
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
            PHP_EOL . self::traceLine($e)
        ));
        if (self::$debug) { error_log($e->getMessage()); }
    }

    private static function traceLine(\Throwable $e): string
    {
        $frames = array_slice($e->getTrace(), 0, 6);
        $out = [];
        foreach ($frames as $f) {
            $out[] = sprintf('  -> %s:%d %s', $f['file'] ?? '?', $f['line'] ?? 0, ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? ''));
        }
        return implode(PHP_EOL, $out);
    }

    private static function logLine(string $level, string $message): void
    {
        if (self::$logFile === '') { return; }
        // رفع M5 (نقد v1.2.0): var/log/ در clone تازه وجود ندارد (gitignore) و @file_put_contents
        // بی‌صدا شکست می‌خورد — یعنی id همبستگی خطا (که در پاسخ 500 به کاربر داده می‌شود)
        // روی هیچ دیسکی نوشته نمی‌شد. دایرکتوری را پیش از نوشتن می‌سازیم.
        $dir = dirname(self::$logFile);
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $line = json_encode([
            'ts' => date('c'), 'level' => $level, 'msg' => $message,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
        @file_put_contents(self::$logFile, $line, FILE_APPEND | LOCK_EX);
    }
}
