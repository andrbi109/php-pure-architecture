<?php
declare(strict_types=1);

/**
 * اجراکننده‌ی دستورات CLI — ثبت فرمان‌ها، پارس آرگومان و گزینه، خروجی رنگی
 * استفاده:
 *   $cli = new CliRunner();
 *   $cli->add('greet', fn(array $args, array $opts) => print_r([$args, $opts]));
 *   exit($cli->run($argv)); // php app.php greet Ali --loud --count=3
 * پارس: هر توکن با -- گزینه است (--key=value یا --flag)؛ بقیه positional هستند.
 * فرمان ناشناخته یا خالی → help و کد ۱؛ فرمان help → کد صفر.
 */

namespace Pure\Console;

use Throwable;

enum AnsiColor: string
{
    case Red = '0;31';
    case Green = '0;32';
    case Yellow = '0;33';
    case Blue = '0;34';
    case Reset = '0';
}

final class CliRunner
{
    /** @var array<string, callable> نگاشت نام فرمان به fn(args, options) */
    private array $commands = [];

    /** ثبت فرمان با امضای fn(array $args, array $options): mixed */
    public function add(string $name, callable $fn): void
    {
        $this->commands[$name] = $fn;
    }

    /** اجرا بر اساس argv و بازگرداندن کد وضعیت (۰ یا ۱) */
    public function run(array $argv): int
    {
        array_shift($argv); // حذف نام اسکریپت
        $command = array_shift($argv);
        if ($command === null || $command === '' || $command === 'help') {
            $this->help();
            return 0;
        }
        if (!isset($this->commands[$command])) {
            $this->help($command);
            return 1; // خطا: فرمان ناشناخته
        }
        [$args, $options] = self::parse($argv);
        try {
            ($this->commands[$command])($args, $options);
            return 0;
        } catch (Throwable $e) {
            fwrite(STDERR, self::colorize('error: ' . $e->getMessage(), 'red') . PHP_EOL);
            return 1; // خطا در اجرا
        }
    }

    /** چاپ راهنما با فهرست فرمان‌ها (رنگی) */
    private function help(?string $unknown = null): void
    {
        fwrite(STDOUT, PHP_EOL . self::colorize('Available commands:', 'green') . PHP_EOL);
        foreach (array_keys($this->commands) as $name) {
            fwrite(STDOUT, '  - ' . self::colorize($name, 'yellow') . PHP_EOL);
        }
        fwrite(STDOUT, PHP_EOL . 'Usage: php app.php <command> [args...] [--key=value] [--flag]' . PHP_EOL);
        if ($unknown !== null) {
            fwrite(STDERR, self::colorize('unknown command: ' . $unknown, 'red') . PHP_EOL);
        }
    }

    /** رنگ‌آمیزی متن با کدهای ANSI (نگاشت با match) */
    public static function colorize(string $text, string $color): string
    {
        $case = match ($color) {
            'red' => AnsiColor::Red,
            'green' => AnsiColor::Green,
            'yellow' => AnsiColor::Yellow,
            'blue' => AnsiColor::Blue,
            default => AnsiColor::Reset,
        };
        return "\033[" . $case->value . 'm' . $text . "\033[" . AnsiColor::Reset->value . 'm';
    }

    /** پارس توکن‌ها به آرگومان‌های positional و گزینه‌های --key=value / --flag */
    private static function parse(array $tokens): array
    {
        $args = [];
        $options = [];
        foreach ($tokens as $token) {
            if (str_starts_with($token, '--')) {
                $body = substr($token, 2);
                if (str_contains($body, '=')) {
                    [$key, $value] = explode('=', $body, 2);
                    $options[$key] = $value;
                } else {
                    $options[$body] = true;
                }
            } else {
                $args[] = $token;
            }
        }
        return [$args, $options];
    }
}
