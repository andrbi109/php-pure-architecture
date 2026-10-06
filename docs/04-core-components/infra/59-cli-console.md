# C-59 — Console / CLI Runner

## 1. هدف (Purpose)
زیرساخت خط فرمان سبک برای اجرای Commandهای ثبت‌شده (مثل `db:migrate` و `cache:clear`) با پارس Argument/Option، Help خودکار، خروجی رنگی ANSI و Exit Code استاندارد؛ Runner آماده در `scaffolds/cli-runner.php` (Pure\Console\CliRunner) است و این سند لایه Commandها را کامل می‌کند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با CLI SAPI؛ اجرا با `bin/php`
- scaffoldهای `cli-runner.php`، `pdo-factory.php`، `cache.php` (Pure\Infra\FileCache)
- آشنایی با C-58 برای ترتیب مایگریشن‌ها

## 3. مفهوم (Concept)
Runner در scaffold، توکن‌های بعد از نام اسکریپت را به دو دسته تقسیم می‌کند: **Argumentهای positional** و **Optionهای `--key=value` یا فلگ `--key`**؛ سپس با نگاشت «نام → Command»، متد `run(args, options): int` را صدا می‌زند و Exit Code آن را با `exit()` به shell می‌دهد.
دستور `help` یا نام ناشناس، فهرست Commandها را چاپ می‌کند؛ خروجی رنگی با کدهای ANSI (`\033[32m` سبز، `\033[31m` قرمز) است و خطاها به‌صورت پیام قرمز + Exit 1 نمایش داده می‌شوند، نه stack trace کامل.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | تصمیم |
|---|---|---|---|
| Runner سبک scaffold + Command محلی | بدون وابستگی؛ رفتار ثابت cross-platform | shorthand `-k` ندارد | ✅ انتخاب |
| symfony/console | کامل‌ترین تجربه CLI | وابستگی بیرونی سنگین | ❌ مغایر معماری Pure |
| getopt بومی | آماده و داخلی | رفتار پلتفرمی ناهمگون؛ فلگ ترکیبی نه | ⚠️ فقط نیازهای ساده |

مقایسه با جایگزین: `getopt` روی ویندوز/لینوکس رفتار یکسانی ندارد؛ پارس سبک، سطح حمله صفر دارد چون هیچ ورودی CLI به shell منتقل نمی‌شود.

## 5. طراحی (Design)
- `Pure\Console\Command` (interface) با `name()`، `description()` و `run(args, options): int` — هر Command مستقل و تزریق‌پذیر.
- پارس: `--key=value` مقدار رشته‌ای، `--key` فلگ true؛ بقیه positional؛ منطق کامل پارس/Help/رنگ در scaffold است.
- خطای Command → catch Throwable → پیام قرمز + Exit 1؛ هیچ ورودی CLI به `exec/shell_exec/…` پاس داده نمی‌شود و مسیرها با ثابت‌های برنامه ساخته می‌شوند.

## 6. پیاده‌سازی (Implementation)
قرارداد Command و Runner (خلاصه — نسخه کامل در `scaffolds/cli-runner.php`):

```php
<?php
declare(strict_types=1);
namespace Pure\Console;
/** قرارداد هر Command. */
interface Command
{
    public function name(): string;          // مثل db:migrate
    public function description(): string;
    public function run(array $args, array $options): int; // Exit Code
}

// داخل scaffolds/cli-runner.php: پارس سبک Optionها (خلاصه رفتار)
// [$k, $v] = array_pad(explode('=', substr($t, 2), 2), 2, true); // --key=v | --flag
// توکن بدون '--' → positional؛ خروجی رنگی: echo "\033[32m", $text, "\033[0m";
// پایان اجرا: exit($console->run($argv)); // Exit Code صحیح به shell
```

دو Command کامل:

```php
<?php
declare(strict_types=1);

namespace Pure\Console\Command;

use PDO;
use Pure\Console\Command;
use RuntimeException;

/** db:migrate — اجرای مایگریشن‌های .sql به‌ترتیب با ثبت در جدول migrations. */
final class DbMigrate implements Command
{
    public function __construct(private readonly PDO $pdo, private readonly string $dir) {}
    public function name(): string { return 'db:migrate'; }
    public function description(): string { return 'اجرای مایگریشن‌های SQL معوق'; }
    public function run(array $args, array $options): int
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(190) PRIMARY KEY, applied_at DATETIME NOT NULL)');
        $files = glob($this->dir . '/*.sql') ?: [];
        sort($files); // ترتیب قطعی: 001_x.sql قبل از 010_y.sql
        $done = 0;
        foreach ($files as $file) {
            $name = basename($file);
            $sel = $this->pdo->prepare('SELECT COUNT(*) FROM migrations WHERE name = ?'); // Prepared Statement
            $sel->execute([$name]);
            if ((int) $sel->fetchColumn() > 0) { continue; } // قبلاً اعمال شده
            $this->pdo->beginTransaction();
            try {
                $this->pdo->exec((string) file_get_contents($file));
                $ins = $this->pdo->prepare('INSERT INTO migrations (name, applied_at) VALUES (?, CURRENT_TIMESTAMP)');
                $ins->execute([$name]);
                $this->pdo->commit();
                ++$done;
                echo "اعمال شد: {$name}\n";
            } catch (\Throwable $e) {
                $this->pdo->rollBack();
                throw new RuntimeException("مایگریشن {$name} ناموفق: " . $e->getMessage());
            }
        }
        echo "تعداد اعمال‌شده: {$done}\n";
        return 0; // Exit 0 = موفق
    }
}
```

```php
<?php
declare(strict_types=1);
namespace Pure\Console\Command;
use Pure\Console\Command;
use Pure\Infra\FileCache;

/** cache:clear — پاک‌سازی امن کش فایل. */
final class CacheClear implements Command
{
    public function __construct(private readonly FileCache $cache) {}
    public function name(): string { return 'cache:clear'; }
    public function description(): string { return 'حذف همه کلیدهای cache'; }
    public function run(array $args, array $options): int
    {
        $n = $this->cache->clear(); // فقط داخل ریشه مجاز cache (هاردنینگ داخلی scaffold)
        echo "تعداد کلید حذف‌شده: {$n}\n";
        return 0; // Exit 0 = موفق
    }
}

// اسکریپت ورودی bin/console.php: ساخت $pdo/$cache از scaffoldها، ثبت دو Command با
// $console->add(new DbMigrate($pdo, __DIR__ . '/../database/migrations')); و exit($console->run($argv));
```

## 7. مثال استفاده (Usage)
اجرا (همه‌چیز با bin/php):
- `bin/php bin/console.php help` → خروجی انتظاری:
```
دستورهای موجود:
  db:migrate       اجرای مایگریشن‌های SQL معوق
  cache:clear      حذف همه کلیدهای cache
```
- `bin/php bin/console.php db:migrate` → `اعمال شد: 001_init.sql` … `تعداد اعمال‌شده: 1` (Exit 0)
- `bin/php bin/console.php cache:clear` → `تعداد کلید حذف‌شده: 12` (Exit 0)
- `bin/php bin/console.php unknown` → پیام قرمز `دستور ناشناس: unknown` + Help (Exit 0)
- خطای دیتابیس → پیام قرمز `خطا: …` (Exit 1؛ برای اسکریپت CI قابل تشخیص)

## 8. محدودیت‌ها و هشدارها (Limitations)
- shorthand تک‌حرفی (`-k`) و فلگ‌های ترکیبی پشتیبانی نمی‌شود؛ همیشه `--long` بنویسید.
- رنگ ANSI در پایپ‌لاین CI بدون TTY ظاهر بد می‌دهد؛ در اسکریپت‌های اتومات خروجی ساده در نظر بگیرید.
- `db:migrate` تراکنش کل مایگریشن است نه کل فایل‌ها؛ خرابیِ یک فایل بقیه را متوقف می‌کند (رفتار عمدی و ایمن).
- مسیر مایگریشن‌ها باید خارج از webroot باشد؛ هیچ ورودی CLI به shell پاس داده نمی‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، بدون توابع ممنوعه، Exit Code صحیح)
- [ ] Help خودکار + پیام واضح برای نام ناشناس
- [ ] خروجی رنگی ANSI + خطا با Exit 1

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/reserved.variables.argv.php — ورودی CLI
- https://www.php.net/manual/en/function.getopt.php — جایگزین بومی
- https://www.php.net/manual/en/function.glob.php — فهرست فایل‌های مایگریشن
- ارجاع درونی: scaffolds/cli-runner.php، scaffolds/pdo-factory.php، scaffolds/cache.php
