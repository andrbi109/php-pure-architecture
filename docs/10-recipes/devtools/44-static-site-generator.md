# R-44 — Static Site Generator

## 1. هدف (Purpose)
ساخت مولد سایت ایستا با PHP خالص که پوشه‌ی `content/` شامل فایل‌های Markdown را می‌خواند، با پارسر سبک (R-45) به HTML امن تبدیل می‌کند، در قالب (Template) می‌نشیند و خروجی را به‌صورت اتمیک در `dist/` می‌نویسد؛ محصول نهایی فایل‌های HTML ایستا و قابل انتشار با هر وب‌سرور ساده است.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای همه‌چیز با `bin/php` (فقط ext-json، ext-pcre، ext-spl)
- scaffoldهای `scaffolds/view.php` (`Pure\Web\View`) و `scaffolds/config.php`
- Recipe R-45 برای پارسر Markdown سبک (`App\Text\MarkdownLite`)
- تمام فایل‌ها با `declare(strict_types=1);`
- امنیت خط پایه: بدون `eval/exec/shell_exec/system/passthru/proc_open/popen`

## 3. مفهوم (Concept)
سه فاز Build:
1. **Discover**: اسکن بازگشتی `content/*.md` با `RecursiveDirectoryIterator`.
2. **Render**: هر فایل → تبدیل Markdown به HTML امن → قرارگیری در Layout (title، footer).
3. **Publish**: نوشتن اتمیک `dist/<slug>.html` (نوشتن به tmp و `rename`).
Front-matter ساده: خط اول `Title: ...` به‌عنوان متادیتا خوانده می‌شود. نام خروجی از slug امن تولید می‌شود تا Path Traversal ناممکن باشد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | جمع‌بندی |
|---|---|---|---|
| پارسر سبک خودنویس (R-45) | بدون وابستگی، کنترل کامل | پوشش کامل Markdown ندارد | ✅ انتخاب این Recipe |
| کتابخانه‌ی Parsedown و مانند آن | پوشش کامل | نقض «بدون وابستگی خارجی» | ❌ |
| رندر پویا در هر درخواست | همیشه به‌روز | هزینه‌ی اجرا در هر بازدید | ⚠️ هدف، ایستاسازی است |
| موتور قالب خارجی | امکانات بالا | وابستگی خارجی | ❌ |

## 5. طراحی (Design)
- کلاس `SiteBuilder` با متد `build(string $contentDir, string $distDir): array` و گزارش فایل‌های ساخته‌شده.
- Layout به‌صورت closure که `templates/layout.php` را با `ob_start` اجرا می‌کند.
- slug فقط از کاراکترهای مجاز `[a-z0-9-]` ساخته می‌شود؛ در حالت نامشخص پسوند تصادفی.
- فرمان CLI: `bin/php bin/devtools/site-build.php`.

## 6. پیاده‌سازی (Implementation)

### گام ۱: موتور Build — `src/Site/SiteBuilder.php`
```php
<?php
declare(strict_types=1);

namespace App\Site;

final class SiteBuilder
{
    public function __construct(
        private \Closure $mdToHtml, // fn(string $md): string (پارسر سبک R-45)
        private \Closure $layout,   // fn(string $title, string $body): string
    ) {}

    public function build(string $contentDir, string $distDir): array
    {
        if (!is_dir($contentDir)) throw new \RuntimeException('پوشه محتوا یافت نشد');
        if (!is_dir($distDir) && !mkdir($distDir, 0770, true)) throw new \RuntimeException('ساخت dist ناموفق');
        $report = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($contentDir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if (!$f instanceof \SplFileInfo || $f->getExtension() !== 'md') continue;
            $raw = file_get_contents($f->getPathname());
            if ($raw === false) continue;
            $title = 'بدون عنوان';
            if (preg_match('/^Title:\s*(.+)\R/', $raw, $m) === 1) {
                $title = trim($m[1]);
                $raw = preg_replace('/^Title:\s*.+\R/', '', $raw, 1) ?? $raw;
            }
            $slug = $this->slug($f->getBasename('.md'));
            $html = ($this->layout)($title, ($this->mdToHtml)($raw));
            $target = $distDir . '/' . $slug . '.html';
            $tmp = $target . '.tmp';
            file_put_contents($tmp, $html, LOCK_EX);
            rename($tmp, $target);
            $report[] = $slug . '.html';
        }
        return $report;
    }

    private function slug(string $base): string
    {
        $s = trim(strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $base)), '-');
        return $s !== '' ? $s : 'page-' . bin2hex(random_bytes(3));
    }
}
```

### گام ۲: Layout — `templates/layout.php`
```php
<?php
declare(strict_types=1);
/** @var string $title */
/** @var string $body */
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<title><?= htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>
</head>
<body>
<main><?= $body /* خروجی پارسر سبک امن است؛ از قبل escape شده */ ?></main>
</body>
</html>
```

### گام ۳: فرمان Build — `bin/devtools/site-build.php`
```php
<?php
declare(strict_types=1);

require __DIR__ . '/../../src/Text/MarkdownLite.php'; // از R-45
require __DIR__ . '/../../src/Site/SiteBuilder.php';

use App\Site\SiteBuilder;
use App\Text\MarkdownLite;

$root = __DIR__ . '/../..';
$parser = new MarkdownLite();
$layout = function (string $title, string $body) use ($root): string {
    ob_start();
    require $root . '/templates/layout.php';
    return (string) ob_get_clean();
};
$builder = new SiteBuilder(
    fn (string $md): string => $parser->render($md),
    $layout
);
foreach ($builder->build($root . '/content', $root . '/dist') as $file) {
    echo 'built: ' . $file . PHP_EOL;
}
```

## 7. مثال استفاده (Usage)
```bash
mkdir -p content
printf 'Title: خوش‌آمد\n\nسلام **دنیا**\n' > content/index.md
bin/php bin/devtools/site-build.php
cat dist/index.html
```
خروجی انتظاری: پیام‌های `built: index.html` و فایل HTML ایستا شامل `<strong>دنیا</strong>` درون Layout فارسی RTL.

## 8. محدودیت‌ها و هشدارها (Limitations)
- پارسر سبک فقط Heading/Bold/Italic/Link/Code را می‌فهمد؛ ساختارهای پیشرفته‌ی Markdown پشتیبانی نمی‌شوند.
- `pdo_sqlite` غایب است؛ اگر محتوا از DB خوانده شود از MariaDB پورت 13306 یا `SQLite3` استفاده کنید.
- همه‌چیز با `bin/php` اجرا می‌شود و پردازش‌ها ephemeral هستند؛ خروجی فقط فایل است.
- `$body` خروجی HTML است؛ هرگز محتوای خام کاربر را بدون escape وارد template نکنید و دوباره escape نکنید.
- پوشه‌ی `dist` را با مجوز محدود نگه دارید و از symlink خروجی پرهیز کنید.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (slug سفید‌شده، escape در template، نوشتن اتمیک)
- [ ] Build تکرارپذیر است (اجرای مجدد فقط خروجی را بازنویسی می‌کند)

## 10. منابع و ارجاعات (References)
- php.net — `RecursiveDirectoryIterator`: https://www.php.net/manual/en/class.recursivedirectoryiterator.php
- php.net — `rename`: https://www.php.net/manual/en/function.rename.php
- php.net — `htmlspecialchars`: https://www.php.net/manual/en/function.htmlspecialchars.php
