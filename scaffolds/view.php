<?php
declare(strict_types=1);

/**
 * موتور نمایش — رندر قالب‌های PHP با layout و بخش‌ها (sections)
 * استفاده:
 *   $view = new View(__DIR__ . '/views');
 *   $html = $view->render('home', ['title' => 'خانه'], 'layout');
 * داخل قالب: <?= View::e($title) ?> برای escape امن؛ $this->section('key', 'مقدار')
 * برای ثبت بخش؛ در layout متغیر $content خروجی قالب اصلی است و
 * $this->sections() فهرست بخش‌های ثبت‌شده را می‌دهد.
 * مسیر قالب پاک‌سازی می‌شود تا خروج از پوشه‌ی baseDir با '..' ممکن نباشد.
 */

namespace Pure\Web;

use RuntimeException;
use Throwable;

final class View
{
    /** @var array<string, string> بخش‌های ثبت‌شده برای layoutها */
    private array $sections = [];

    public function __construct(
        private readonly string $baseDir,
    ) {
    }

    /** رندر قالب با داده‌ها و اختیاراً درون یک layout */
    public function render(string $template, array $data = [], ?string $layout = null): string
    {
        $content = $this->includeTemplate($template, $data);
        if ($layout === null) {
            return $content;
        }
        return $this->includeTemplate($layout, array_merge($data, ['content' => $content]));
    }

    /** اجرای فایل قالب در بافر خروجی */
    private function includeTemplate(string $template, array $data): string
    {
        $path = $this->resolve($template);
        extract($data, EXTR_SKIP); // حفظ متغیرهای موجود در محدوده
        ob_start();
        try {
            require $path;
            return (string) ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }

    /** تبدیل نام قالب به مسیر امن داخل baseDir */
    private function resolve(string $template): string
    {
        $clean = str_replace(['..', "\0"], '', $template);
        $path = rtrim($this->baseDir, '/\\') . '/' . ltrim($clean, '/\\');
        if (!is_file($path)) {
            throw new RuntimeException('template not found: ' . $template);
        }
        return $path;
    }

    /** escape امن برای خروجی HTML */
    public static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    /** ثبت یک بخش برای استفاده در layout */
    public function section(string $name, string $content): void
    {
        $this->sections[$name] = $content;
    }

    /** فهرست بخش‌های ثبت‌شده */
    public function sections(): array
    {
        return $this->sections;
    }
}
