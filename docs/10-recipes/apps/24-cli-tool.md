# R-24 — CLI Tool

## 1. هدف (Purpose)
ساخت یک ابزار خط‌فرمان حرفه‌ای روی scaffold کلیدی `Pure\Console\CliRunner`: ثبت فرمان‌ها، پارس Argument و Option، خروجی رنگی، کد خروج معنادار، Help خودکار و پرسش تعاملی. هدف، ابزاری است که در اسکریپت‌ها و CI رفتار قابل‌اعتماد داشته باشد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `declare(strict_types=1)`؛ اجرای همه‌چیز با `bin/php`.
- scaffoldهای `cli-runner.php` (فرمان‌ها و ANSI) و `config.php`.
- آشنایی با جریان‌های `STDIN`/`STDOUT`/`STDERR` در PHP CLI.
- ممنوعیت دائمی: `exec/shell_exec/system/passthru/proc_open/popen/eval` — کارها با PHP خالص انجام می‌شود.

## 3. مفهوم (Concept)
`CliRunner` هر توکن با پیشوند `--` را گزینه می‌گیرد (`--key=value` یا فلگ) و بقیه را آرگومان positional. هر فرمان امضای `fn(array $args, array $options): mixed` دارد و runner کد خروج را بر اساس موفقیت/استثنا برمی‌گرداند (0 موفق، 1 خطا یا فرمان ناشناخته). خروجی خطا همیشه به `STDERR` می‌رود تا در اسکریپت‌ها قابل جداسازی باشد؛ رنگ با کدهای ANSI و از طریق `CliRunner::colorize()` اضافه می‌شود. پرسش تعاملی با خواندن یک خط از `STDIN` انجام می‌شود — بدون ابزار خارجی.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | هزینه | کاربرد |
| --- | --- | --- | --- |
| CliRunner سبک (انتخاب) | بدون وابستگی، تست‌پذیر | امکانات محدود (subcommand ندارد) | پروژه‌ی خالص |
| getopt بومی | استاندارد | پیام خطا و Help دستی | اسکریپت تکی |
| کتابخانه‌ی فرمان‌خانه | ویژگی کامل | نقض سیاست صفر-وابستگی | خارج از sandbox |
| Interactive در هر اجرا | UX بهتر | تست خودکار سخت | فقط با فلگ --force دور |

## 5. طراحی (Design)
ساختار: `bin/tool.php` نقطه‌ی ورود؛ فرمان‌ها در `src/Console/` به‌صورت کلاس‌های invokable یا closureهای ثبتی.
قراردادها: هر فرمان فقط به منابع خودش دسترسی دارد؛ کد خروج 0 برای موفقیت، 1 برای خطای کاربر/اجرا؛ پیام‌های خطا به `STDERR` و نتایج به `STDOUT`. Help با فرمان `help` یا بدون فرمان چاپ می‌شود. پرسش تأیید تعاملی فقط وقتی `--force` نباشد اجرا می‌شود تا CI بتواند بدون TTY کار کند.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — نقطه‌ی ورود و ثبت فرمان‌ها
```php
<?php declare(strict_types=1);
// bin/tool.php
use Pure\Console\CliRunner;
require __DIR__ . '/../src/autoload.php';
$cli = new CliRunner();
$cli->add('greet', fn(array $args, array $opts) => Console\Greet::run($args, $opts));
$cli->add('reset-db', fn(array $args, array $opts) => Console\ResetDb::run($args, $opts));
exit($cli->run($argv));
```

### گام ۲ — فرمان نمونه با Argument و Option
```php
<?php declare(strict_types=1);
namespace Console;
use Pure\Console\CliRunner;
final class Greet
{
    public static function run(array $args, array $opts): int
    {
        $name = $args[0] ?? 'دنیا';
        $times = max(1, min(10, (int) ($opts['count'] ?? 1)));
        for ($i = 0; $i < $times; $i++) {
            $line = 'سلام، ' . $name . '!';
            fwrite(STDOUT, ($opts['loud'] ?? false)
                ? CliRunner::colorize($line, 'green') . PHP_EOL
                : $line . PHP_EOL);
        }
        return 0;
    }
}
// استفاده: bin/php bin/tool.php greet Ali --count=3 --loud
```

### گام ۳ — فرمان مخرب با Exit Code و تأیید تعاملی
```php
<?php declare(strict_types=1);
namespace Console;
final class ResetDb
{
    public static function run(array $args, array $opts): int
    {
        $target = (string) ($args[0] ?? '');
        if (!in_array($target, ['cache', 'queue'], true)) {
            fwrite(STDERR, 'هدف نامعتبر؛ فقط cache یا queue' . PHP_EOL);
            return 1; // خطای کاربر
        }
        if (!($opts['force'] ?? false)) {
            fwrite(STDOUT, "آیا '$target' پاک شود؟ [y/N]: ");
            $answer = trim((string) fgets(STDIN) ?: '');
            if (mb_strtolower($answer) !== 'y') {
                fwrite(STDOUT, 'لغو شد' . PHP_EOL);
                return 0; // لغو، خطا نیست
            }
        }
        $dir = __DIR__ . "/../../storage/$target";
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            @unlink($file);
        }
        fwrite(STDOUT, CliRunner::colorize("پاک‌سازی '$target' انجام شد", 'blue') . PHP_EOL);
        return 0;
    }
}
```

### گام ۴ — قواعد Exit Code در سطح پروژه
```php
<?php declare(strict_types=1);
// src/Console/ExitCode.php — enum برای معنادار کردن کدها
namespace Console;
enum ExitCode: int
{
    case Ok = 0;
    case UsageError = 1;   // ورودی بد یا فرمان ناشناخته
    case RuntimeError = 2; // شکست عملیات (I/O، DB)
}
// در فرمان‌ها: return ExitCode::RuntimeError->value;
```

### گام ۵ — تست بدون TTY (قابلیت CI)
```php
<?php declare(strict_types=1);
// tests/Console/GreetTest.php — فرمان را مستقیم صدا می‌زنیم نه با پروسه‌ی جدید
declare(strict_types=1);
ob_start();
$code = Console\Greet::run(['Ali'], ['count' => '2']);
$out = (string) ob_get_clean();
$test->assertSame(0, $code);
$test->assertSame(2, substr_count($out, 'سلام، Ali!'));
```

## 7. مثال استفاده (Usage)
```
bin/php bin/tool.php
# خروجی: Available commands:  - greet  - reset-db
bin/php bin/tool.php greet Sara --loud
# خروجی: سلام، Sara!  (سبز)
bin/php bin/tool.php reset-db cache
# خروجی: آیا 'cache' پاک شود؟ [y/N]:  ← پس از y: پاک‌سازی 'cache' انجام شد
bin/php bin/tool.php unknown
# STDERR: unknown command: unknown   ← Exit Code 1
echo $?
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پردازش‌ها در sandbox ephemeral هستند؛ هیچ فرمانی نباید به daemon یا پس‌زمینه‌ی ماندگار تکیه کند — هر اجرا با `bin/php` استارت تازه است.
- ورودی تعاملی `fgets(STDIN)` در CI بدون TTY خالی می‌شود؛ مسیر غیرتعاملی با `--force` همیشه موجود باشد.
- `CliRunner` پارامترهای تایپ‌دار سخت‌گیرانه ندارد؛ اعتبارسنجی count/enum را خودتان انجام دهید.
- کد خروج فقط 0/1/2 را قول می‌دهیم تا اسکریپت‌های deployment ساده بمانند.
- تابع‌های اجرای پردازه ممنوع‌اند؛ هر منطقی با PHP خالص پیاده‌سازی می‌شود.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون exec خانواده، escape ورودی، هدف‌های سفید‌لیست‌شده)
- [ ] هر فرمان مسیر غیرتعاملی (--force) و تست بدون TTY دارد

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/features.commandline.php — مرجع CLI SAPI
- https://www.php.net/manual/en/function.fgets.php — خواندن STDIN
- https://www.php.net/manual/en/function.match.php — نگاشت رنگ‌ها
