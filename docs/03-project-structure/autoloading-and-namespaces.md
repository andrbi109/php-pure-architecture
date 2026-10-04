# PS-02 — Autoload دستی و Namespaceها

## 1. هدف (Purpose)
این سند قواعد naming و Autoload بدون Composer را مستند می‌کند: نگاشت namespace به مسیر با `spl_autoload_register`، دو استراتژی «classmap» و «نگاشت PSR-4 مانند»، و دلایل عملکردی ممنوعیت `file_exists` در مسیر داغ. نتیجه‌ی قابل‌لمس: هر کلاس با namespace خودش و بدون `require` دستی بارگذاری می‌شود، با کمترین هزینه‌ی I/O. پیاده‌سازی مرجع در `scaffolds/autoloader.php` (`Pure\Autoload\Autoloader`) است و این سند همان قرارداد را با جزئیات باز می‌کند.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 به‌صورت `bin/php`؛ ساختار پروژه مطابق سند PS-01.
- خواندن `scaffolds/autoloader.php` و اسناد عملکردی P-03 (autoloader سبک) و P-05 (کش Reflection).
- بدون Composer/Packagist — این سند خودکفا است.

## 3. مفهوم (Concept)
Autoload در PHP یعنی ثبت یک callback در `spl_autoload_register` که در نخستین استفاده از هر کلاس/enum/interface فراخوانی می‌شود و فایل آن را `require` می‌کند. ما دو استراتژی داریم: (۱) classmap — جدول صریح «FQCN → مسیر» با lookup آرایه‌ای O(1) و بدون stat؛ ساختنش یک‌بار در deploy است و در Production سریع‌ترین حالت است. (۲) نگاشت PSR-4 مانند — پیشوند namespace به پوشه؛ مثلاً `Pure\Http\Router` → `src/Pure/Http/Router.php`؛ انعطاف توسعه را می‌دهد و در miss بعد از classmap می‌آید.

قرارداد naming قلب نگاشت است: هر فایل دقیقاً یک کلاس/enum/interface/trait با نام فایل برابر نام کلاس؛ ساختار namespace = ساختار پوشه؛ فایل توابع (helpers.php) قابل autoload نیست چون تابع/ثابت از autoload زبان پیروی نمی‌کند و باید صریحاً require شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| استراتژی | هزینه‌ی lookup | نگهداری | چه زمانی |
|---|---|---|---|
| classmap کامل | O(1) — صفر stat | بازتولید در deploy/بیلد | Production، پروژه‌ی پایدار |
| نگاشت PSR-4 مانند | یک stat در miss (با stat cache) | صفر — کد جابه‌جا هم کار می‌کند | توسعه، ابزار CLI، اسکریپت‌ها |
| require دستی در index | صفر (برای چند فایل) | شکننده با رشد پروژه | فقط bootstrap اولیه |
| Autoload Composer | بیرون از محدوده | composer.json/vendor | در این مخزن ممنوع |

مقایسه با جایگزین کل: Composer یک autoloader production-grade می‌سازد (classmap بهینه‌شده)؛ ما همان دو استراتژی را در ~۷۰ خط خالص داریم با کنترل کامل روی مسیرها و بدون وابستگی.

## 5. طراحی (Design)
```
Autoloader::register(prefixes, classmap)
        │
        ├─ load($class)
        │    ├─ classmap hit?  ── require مسیر ثبت‌شده   ← Production (صفر stat)
        │    └─ prefix match?  ── مسیر محاسبه‌شده + is_file + require   ← Development
        └─ buildClassmap(dir, prefix)  ← یک‌بار در deploy؛ نتیجه cache شود
```

تصمیم‌ها: (۱) در miss، autoloader بی‌صدا برمی‌گردد تا autoloaderهای دیگر فرصت داشته باشند (قرارداد SPL). (۲) در مسیر داغ فقط `require` (classmap) یا یک `is_file` (PSR-4 مانند) مجاز است — `file_exists` ممنوع (مستند §6.2). (۳) ترتیب prefixها مهم نیست چون نگاشت‌ها disjoint تعریف می‌شوند (`App\` و `Pure\`). (۴) classmap با پیمایش RecursiveDirectoryIterator یک‌بار ساخته و در آرایه/فایل PHP cache می‌شود؛ در ریکوئست‌های PHP-FPM در OPcache می‌ماند.

## 6. پیاده‌سازی (Implementation)

### 6.1) Autoloader کامل با دو استراتژی
```php
<?php declare(strict_types=1);
/** Pure\Autoload\SmartAutoloader — دو استراتژی: classmap (Production) + PSR-4 مانند (Development) */
namespace Pure\Autoload;

final class SmartAutoloader
{
    /** @var array<string,string> FQCN => مسیر — lookup O(1) بدون stat */
    private array $classmap = [];
    /** @var array<string,string> prefix namespace => دایرکتوری پایه */
    private array $prefixes = [];

    private function __construct() {}

    /** ثبت در SPL و بازگشت نمونه برای افزودن نگاشت‌ها */
    public static function register(array $prefixes = []): self {
        $loader = new self();
        foreach ($prefixes as $prefix => $dir) {
            $loader->prefixes[rtrim($prefix, '\\') . '\\'] = rtrim($dir, '/') . '/';
        }
        spl_autoload_register([$loader, 'load']);   // چند autoloader مجاز است؛ ترتیب ثبت = ترتیب امتحان
        return $loader;
    }

    /** استراتژی ۱: ساخت classmap با پیمایش یک‌باره — در deploy اجرا و نتیجه cache شود */
    public function buildClassmap(string $dir, string $prefix): int {
        $n = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                $rel   = substr($f->getPathname(), strlen(rtrim($dir, '/')) + 1);
                $class = rtrim($prefix, '\\') . '\\' . str_replace('/', '\\', substr($rel, 0, -4));
                $this->classmap[$class] = $f->getPathname(); $n++;
            }
        }
        return $n;
    }

    /** استراتژی ۲: نگاشت PSR-4 مانند — فقط در miss از classmap */
    public function load(string $class): void {
        if (isset($this->classmap[$class])) { require $this->classmap[$class]; return; } // صفر stat
        foreach ($this->prefixes as $prefix => $baseDir) {
            if (str_starts_with($class, $prefix)) {
                $rel  = substr($class, strlen($prefix));
                $file = $baseDir . str_replace('\\', '/', $rel) . '.php'; // Pure\Http\Router => .../Router.php
                if (is_file($file)) { require $file; return; }            // یک stat (با stat cache)
            }
        }
        // یافت نشد: سکوت تا autoloaderهای دیگر فرصت داشته باشند (قرارداد SPL)
    }
}
```

### 6.2) چرا file_exists در مسیر داغ ممنوع است (سند P-03)
```php
// ممنوع — دو stat به‌ازای هر بارگذاری + file_exists روی دایرکتوری هم true می‌دهد:
if (file_exists($file)) { require $file; }
// مطلوب در miss: یک stat با stat cache، سپس require:
if (is_file($file)) { require $file; }
// مطلوب در Production: require مستقیم روی classmap — صفر stat:
require $this->classmap[$class];
```
دلیل: هر lookup ناموفق/اضافی یک syscall است؛ در درخواستی با ده‌ها کلاس، جفت «file_exists + require» بار I/O را دوبرابر می‌کند و stat cache را دو stat مصرف می‌دهد. قاعده: classmap در Production، `is_file` تنها در مسیر miss توسعه؛ بعد از ساخت/حذف فایل در فرایند طولانی، `clearstatcache()` در جای مشخص صدا شود.

### 6.3) قواعد naming (قرارداد نگاشت)
```
App\Controllers\UserController  →  src/App/Controllers/UserController.php
App\Domain\Order\OrderStatus    →  src/App/Domain/Order/OrderStatus.php  (Enum هم همین قاعده)
Pure\Db\EntityRepository        →  src/Pure/Db/EntityRepository.php
helpers.php (توابع)             →  require صریح در bootstrap — autoload ندارد
```
قواعد: یک عضو کلاس‌محور در هر فایل؛ نام فایل = نام عضو + `.php`؛ حروف حساس به بزرگی/کوچکی روی لینوکس — دقیقاً هم‌نام بنویسید؛ namespace فقط `App\` و `Pure\` (اسکن وابستگی: `scripts/scan-dependencies.php`).

## 7. مثال استفاده (Usage)
```bash
mkdir -p /tmp/ps02/src/Demo
cat > /tmp/ps02/src/Demo/Hello.php <<'EOF'
<?php declare(strict_types=1);
namespace App\Demo; final class Hello { public static function say(): string { return 'سلام از Hello'; } }
EOF
cat > /tmp/ps02/bootstrap.php <<'EOF'
<?php declare(strict_types=1);
require '/home/z/my-project/download/php-pure-architecture/scaffolds/autoloader.php';
$loader = Pure\Autoload\Autoloader::register(['App\\' => '/tmp/ps02/src']);  // PSR-4 مانند
echo Pure\Autoload\Autoloader::class === 'Pure\Autoload\Autoloader' ? "ok\n" : "no\n";
echo App\Demo\Hello::say() . "\n";   // نخستین استفاده → autoload
EOF
bin/php /tmp/ps02/bootstrap.php
# خروجی انتظاری:
# ok
# سلام از Hello
```
سناریوی Production: `buildClassmap('/tmp/ps02/src', 'App\')` یک‌بار در deploy → فایل PHP شامل آرایه → ثبت با `register([], $classmap)` و lookup با صفر stat.

## 8. محدودیت‌ها و هشدارها (Limitations)
- classmap خودش به‌روزرسانی می‌خواهد: افزودن کلاس بدون بازسازی، در Production کش نشده یافت نمی‌شود — بازسازی را به deploy گره بزنید.
- autoload فقط برای کلاس/enum/interface/trait است؛ ثابت و تابع را require صریح کنید.
- حروف بزرگ/کوچک نام فایل باید دقیقاً منطبق باشد (فایل‌سیستم لینوکس حساس است).
- مسیر داغ نباید autoloaderهای متعدد زنجیره‌ای داشته باشد؛ هر miss هزینه دارد (P-03).
- در فرایند long-running (Worker صف)، `clearstatcache()` بعد از deploy فایل‌ها را فراموش نکنید.
- OPcache مسیر را cache می‌کند؛ جابه‌جایی src در runtime باید با deploy هماهنگ باشد نه در حین ترافیک.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] در مسیر داغ هیچ `file_exists` و حداکثر یک stat در miss وجود دارد

## 10. منابع و ارجاعات (References)
- spl_autoload_register: https://www.php.net/manual/en/function.spl-autoload-register.php
- Autoloading کلاس‌ها: https://www.php.net/manual/en/language.oop5.autoload.php
- clearstatcache: https://www.php.net/manual/en/function.clearstatcache.php
- is_file: https://www.php.net/manual/en/function.is-file.php
- RecursiveDirectoryIterator: https://www.php.net/manual/en/class.recursivedirectoryiterator.php
