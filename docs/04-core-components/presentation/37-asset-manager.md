# C-37 — Asset Manager سبک

## 1. هدف (Purpose)
مدیریت سبک دارایی‌های فرانت‌اند (CSS/JS) با PHP خالص: ثبت assetها با ترتیب، نسخه‌بندی URL بر اساس hash محتوای فایل، ترکیب ساده‌ی چند فایل در یک فایل کش‌شده و ارسال هدر کش بلندمدت (immutable). ارجاع الگوی کش HTTP: سند P-37.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `declare(strict_types=1);`
- پوشه‌ی `public/` و پوشه‌ی کش قابل‌نوشتن داخل آن؛ چاپ تگ‌ها در layout با C-33
- سند P-37 برای سرفصل‌های کش HTTP

## 3. مفهوم (Concept)
- مشکل کش مرورگر: چطور پس از تغییر فایل، کش را باطل کنیم؟ پاسخ، URL نسخه‌دار است: `app.css?v=a1b2c3` — hash محتوا با هر تغییر عوض می‌شود و URL تازه یعنی کش بی‌اثر.
- **ترتیب و ترکیب**: CSS/JS حساس به ترتیب‌اند؛ ثبت با `order` انجام و چند فایل CSS به یک فایل کش‌شده الحاق می‌شود.
- **هدر کش**: برای URL نسخه‌دار، `Cache-Control: public, max-age=31536000, immutable` امن است چون URL با تغییر محتوا عوض می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | hash فایل (این سند) | query دستی ?v=3 | ابزارهای bundler |
|---|---|---|---|
| باطل‌سازی خودکار کش | بله، با هر تغییر محتوا | دستی و فراموش‌شدنی | بله |
| وابستگی | صفر | صفر | Node.js/Composer |
| minification | ندارد | ندارد | دارد |

جایگزین، شماره‌ی نسخه‌ی دستی در query است؛ همیشه یک deploy بعد فراموش می‌شود و کاربر CSS کهنه می‌بیند. hash محتوا این ریسک را حذف می‌کند؛ بهای آن، نبود minify است که با سیاست «وابستگی صفر» قابل قبول است.

## 5. طراحی (Design)
- ثبت با `css()`/`js()` و اولویت `order`؛ مسیر نسبی با پاک‌سازی `..` و NUL به `webRoot` مقید می‌شود (قطع Path Traversal).
- `version()` پیشوند ۱۲ کاراکتری `sha256` محتوا را به query اضافه می‌کند.
- `combinedCss()` کلید کش را از مسیر فایل‌ها می‌سازد و با `LOCK_EX` می‌نویسد؛ تگ‌های خروجی با `htmlspecialchars(ENT_QUOTES, 'UTF-8')` escape می‌شوند.

## 6. پیاده‌سازی (Implementation)
فایل کامل `src/Pure/Web/AssetManager.php`:

```php
<?php
declare(strict_types=1);

namespace Pure\Web;

use RuntimeException;

/** مدیریت دارایی‌ها: ثبت، نسخه‌بندی با hash، ترکیب ساده و هدر کش بلندمدت */
final class AssetManager
{
    /** @var list<array{type:string,path:string,order:int}> */
    private array $assets = [];

    public function __construct(private readonly string $webRoot, private readonly string $cacheDir) {}

    public function css(string $relativePath, int $order = 0): void { $this->add('css', $relativePath, $order); }
    public function js(string $relativePath, int $order = 0): void { $this->add('js', $relativePath, $order); }
    private function add(string $type, string $relativePath, int $order): void
    {
        $full = $this->safePath($relativePath);
        if (!is_file($full)) { throw new RuntimeException('asset یافت نشد: ' . $relativePath); }
        $this->assets[] = ['type' => $type, 'path' => $full, 'order' => $order];
    }
    /** مقیدکردن مسیر به webRoot — قطع Path Traversal */
    private function safePath(string $relativePath): string
    {
        $clean = str_replace(['..', "\0"], '', $relativePath);
        return rtrim($this->webRoot, '/\\') . '/' . ltrim($clean, '/\\');
    }
    /** URL نسخه‌دار بر اساس hash محتوا — تغییر محتوا ⇒ URL تازه ⇒ باطل شدن کش */
    public function version(string $relativePath): string
    {
        $full = $this->safePath($relativePath);
        if (!is_file($full)) { throw new RuntimeException('asset یافت نشد: ' . $relativePath); }
        return '/' . ltrim($relativePath, '/') . '?v=' . substr((string) hash_file('sha256', $full), 0, 12);
    }
    /** ترکیب CSS به یک فایل کش‌شده و بازگرداندن URL نسخه‌دار آن */
    public function combinedCss(): string
    {
        $files = $this->sorted('css');
        if ($files === []) { return ''; }
        $key = 'bundle-' . substr(sha1(implode('|', $files)), 0, 12);
        $target = rtrim($this->cacheDir, '/\\') . '/' . $key . '.css';
        if (!is_file($target)) {
            $buf = '';
            foreach ($files as $f) {
                $buf .= '/* ' . basename($f) . " */\n" . (string) file_get_contents($f) . "\n";
            }
            file_put_contents($target, $buf, LOCK_EX);
        }
        return $this->version($this->relative($target));
    }
    /** تگ‌های link با نسخه‌بندی hash — خروجی escape شده */
    public function renderCss(): string
    {
        $out = '';
        foreach ($this->sorted('css') as $rel) {
            $out .= '<link rel="stylesheet" href="'
                . htmlspecialchars($this->version($rel), ENT_QUOTES, 'UTF-8') . "\">\n";
        }
        return $out;
    }
    public function renderJs(): string
    {
        $out = '';
        foreach ($this->sorted('js') as $rel) {
            $out .= '<script src="' . htmlspecialchars($this->version($rel), ENT_QUOTES, 'UTF-8')
                . '" defer></script>' . "\n";
        }
        return $out;
    }
    /** هدر کش بلندمدت برای asset نسخه‌دار (ارجاع P-37) */
    public static function sendImmutableHeader(): void
    {
        header('Cache-Control: public, max-age=31536000, immutable');
    }
    private function sorted(string $type): array
    {
        $sel = array_values(array_filter($this->assets, fn(array $a) => $a['type'] === $type));
        usort($sel, fn(array $a, array $b) => $a['order'] <=> $b['order']);
        return array_map(fn(array $a) => $this->relative($a['path']), $sel);
    }
    private function relative(string $full): string
    {
        return str_replace('\\', '/', ltrim(substr($full, strlen(rtrim($this->webRoot, '/\\'))), '/\\'));
    }
}
```

## 7. مثال استفاده (Usage)
```php
$assets = new Pure\Web\AssetManager('public', 'public/cache');
$assets->css('/css/reset.css', 0);
$assets->css('/css/app.css', 10);
echo $assets->renderCss();
```

اجرا با `bin/php` و خروجی انتظاری:

```
$ bin/php -r 'require "src/autoload.php";
$a = new Pure\Web\AssetManager("public", "public/cache");
echo $a->version("css/app.css");'
/css/app.css?v=9f86d081884c
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- minification ندارد؛ فقط الحاق متنی — فایل‌ها را از قبل بهینه کنید. `cacheDir` باید داخل `webRoot` و قابل‌نوشتن باشد و پس از deploy پاک شود.
- هدر immutable فقط برای URL نسخه‌دار معتبر است؛ برای HTML هرگز ارسال نشود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (پاک‌سازی مسیر + escape تگ‌ها)
- [ ] هدر Cache-Control فقط برای asset نسخه‌دار ارسال می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.hash-file.php
- https://www.php.net/manual/en/function.file-put-contents.php
- https://www.php.net/manual/en/function.htmlspecialchars.php
- https://www.php.net/manual/en/function.header.php
