<?php

declare(strict_types=1);

/**
 * Pure\Autoload\Autoloader — Autoloader دستی بدون Composer (Pure-PHP autoloader)
 *
 * استفاده:
 *   require __DIR__ . '/../scaffolds/autoloader.php';
 *   Pure\Autoload\Autoloader::register([
 *       'App\\'  => __DIR__ . '/src/App',      // PSR-4 مانند: App\User => src/App/User.php
 *       'Pure\\' => __DIR__ . '/src/Pure',
 *   ]);
 *   // + classmap اختیاری برای مسیرهای غیراستاندارد (سریع‌ترین حالت در Production)
 */
namespace Pure\Autoload;

final class Autoloader
{
    /** @var array<string,string> prefix namespace => base dir */
    private array $prefixes = [];

    /** @var array<string,string> FQCN => file path (classmap) */
    private array $classmap = [];

    private function __construct() {}

    /** ثبت Autoloader و بازگرداندن نمونه برای افزودن نگاشت‌ها */
    public static function register(array $prefixes = [], array $classmap = []): self
    {
        $loader = new self();
        foreach ($prefixes as $prefix => $dir) {
            $loader->addPrefix($prefix, $dir);
        }
        foreach ($classmap as $class => $file) {
            $loader->addClass($class, $file);
        }
        spl_autoload_register([$loader, 'load']);
        return $loader;
    }

    public function addPrefix(string $prefix, string $baseDir): void
    {
        $this->prefixes[rtrim($prefix, '\\') . '\\'] = rtrim($baseDir, '/\\') . '/';
    }

    public function addClass(string $class, string $file): void
    {
        $this->classmap[$class] = $file;
    }

    /** حذف ثبت‌ها (مفید در تست‌ها) */
    public function unregister(): void
    {
        spl_autoload_unregister([$loader = $this, 'load']);
    }

    /** تابع بارگذاری که به spl ثبت می‌شود */
    public function load(string $class): void
    {
        // 1) classmap — سریع‌ترین مسیر؛ در Production با classmap کامل کار کن (سند P-03)
        if (isset($this->classmap[$class])) {
            require $this->classmap[$class];
            return;
        }
        // 2) نگاشت PSR-4 مانند: namespace prefix => دایرکتوری
        foreach ($this->prefixes as $prefix => $baseDir) {
            if (str_starts_with($class, $prefix)) {
                $relative = substr($class, strlen($prefix));
                // Pure\Http\Router => <base>/Http/Router.php — هر سطح namespace یک پوشه
                $parts = explode('\\', $relative);
                $classBase = array_pop($parts);
                $file = $baseDir . implode('/', $parts) . '/' . $classBase . '.php';
                if (is_file($file)) {
                    require $file;
                    return;
                }
            }
        }
        // عدم یافتن: بی‌صدا رد می‌شود تا autoloaders دیگر فرصت داشته باشند
    }
}
