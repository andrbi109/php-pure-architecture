# C-33 — View / Template Engine سبک

## 1. هدف (Purpose)
فراهم‌کردن موتور نمایش مینیمال با PHP خالص برای رندر قالب‌ها: `include` امن (بدون امکان خروج از پوشه‌ی قالب‌ها)، escape خودکار خروجی، Layout مشترک، Section، Partial و Helper — بدون هیچ وابستگی خارجی مانند Twig. پیاده‌سازی مرجع این سند، scaffold «scaffolds/view.php» با کلاس `Pure\Web\View` است.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و عادت به `declare(strict_types=1);` در همه‌ی فایل‌ها.
- آشنایی با C-01 (Front Controller) و C-04 (Router) برای اتصال Controller به View.
- scaffold مرجع: «scaffolds/view.php» — همان API که در این سند توسعه داده می‌شود.

## 3. مفهوم (Concept)
- **قالب** یک فایل PHP معمولی است؛ منطق سنگین ممنوع و هر خروجی باید از `View::e()` بگذرد.
- **Layout** قالب پوسته است که متغیر `$content` (خروجی قالب اصلی) را چاپ می‌کند.
- **Section** تزریق محتوای جانبی (عنوان، اسکریپت) از قالب فرزند به layout؛ **Partial** قطعه‌ی قابل استفاده‌ی مجدد با داده‌ی مستقل.
- **Helper** توابع کمکی نمایش؛ تابع کلیدی `e()` معادل `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')`.
- مسیر قالب پیش از include پاک‌سازی می‌شود (حذف `..` و بایت NUL) تا Path Traversal ممکن نشود.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | PHP خالص (این سند) | Twig | Blade (Laravel) |
|---|---|---|---|
| وابستگی خارجی | هیچ | Composer | فریم‌ورک کامل |
| سرعت راه‌اندازی | صفر تنظیم | متوسط | بالا |
| escape خودکار | با `e()` الزامی | پیش‌فرض | پیش‌فرض در `{{ }}` |
| امنیت مسیر قالب | تضمین دستی در `resolve()` | sandbox اختیاری | وابسته به فریم‌ورک |
| ریسک اصلی | فراموشی `e()` توسط نویسنده | کم | کم |

جایگزین اصلی نصب Twig است؛ اما سیاست «وابستگی صفر» پروژه نگارش PHP خالص را الزامی می‌کند. بهای این تصمیم آن است که انضباط escape بر عهده‌ی نویسنده‌ی قالب است؛ پس code review باید چک کند هیچ `echo $x` خامی وجود نداشته باشد.

## 5. طراحی (Design)
- کلاس `final` با تزریق `baseDir` در سازنده؛ حالت داخلی فقط آرایه‌ی sections.
- رندر داخل بافر خروجی (`ob_start`/`ob_get_clean`)؛ در استثنا بافر با `ob_end_clean` بسته می‌شود تا خروجی ناقص لو نرود.
- `extract($data, EXTR_SKIP)` داده‌ی آرایه‌ای را به متغیر قالب تبدیل می‌کند بدون بازنویسی متغیرهای موجود.
- تنها الگوی مجاز چاپ: `<?= Pure\Web\View::e($x) ?>` — در review به‌سادگی قابل کشف است.

## 6. پیاده‌سازی (Implementation)
فایل کامل `src/Pure/Web/View.php`:

```php
<?php
declare(strict_types=1);

namespace Pure\Web;

use RuntimeException;
use Throwable;

/** موتور نمایش سبک: include امن، escape خودکار، layout/section/partial */
final class View
{
    /** @var array<string,string> بخش‌های ثبت‌شده برای استفاده در layout */
    private array $sections = [];

    public function __construct(private readonly string $baseDir) {}

    /** رندر قالب و در صورت نیاز درون layout مشترک */
    public function render(string $template, array $data = [], ?string $layout = null): string
    {
        $content = $this->partial($template, $data);
        return $layout === null ? $content
            : $this->partial($layout, array_merge($data, ['content' => $content]));
    }

    /** رندر partial مستقل — بدون layout */
    public function partial(string $template, array $data = []): string
    {
        $path = $this->resolve($template);
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            require $path; // مسیر پیشاپیش پاک‌سازی شده؛ هیچ eval یا تابع ممنوعی نیست
            return (string) ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }

    /** قطع Path Traversal: حذف .. و NUL و مقیدکردن مسیر به baseDir */
    private function resolve(string $template): string
    {
        $clean = str_replace(['..', "\0"], '', $template);
        $path = rtrim($this->baseDir, '/\\') . '/' . ltrim($clean, '/\\');
        if (!is_file($path)) {
            throw new RuntimeException('قالب یافت نشد: ' . $template);
        }
        return $path;
    }

    /** تنها راه مجاز چاپ در قالب‌ها — خروجی HTML امن */
    public static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    /** ثبت section از قالب فرزند */
    public function section(string $name, string $html): void
    {
        $this->sections[$name] = $html;
    }

    /** خواندن section در layout با مقدار پیش‌فرض */
    public function pull(string $name, string $default = ''): string
    {
        return $this->sections[$name] ?? $default;
    }
}
```

### جدول escaping per context
| زمینه‌ی خروجی | روش الزامی | مثال |
|---|---|---|
| متن HTML | `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')` | `<?= View::e($title) ?>` |
| داخل attribute با گیومه دوتایی | همان `e()` | `<a href="<?= View::e($url) ?>">` |
| مقدار `href`/`src` | ابتدا اعتبارسنجی طرح (فقط http/https) سپس `e()` | — |
| جاوااسکریپت | `json_encode` با فلگ‌های HEX | `<script>const t=<?= json_encode($t, JSON_HEX_TAG|JSON_UNESCAPED_UNICODE) ?>;</script>` |
| پارامتر Query در URL | `http_build_query()` یا `urlencode()` | `'?q=' . urlencode($q)` |
| CSS | فقط مقادیر منطبق بر الگوی سفید؛ تزریق رشته ممنوع | رنگ فقط `#rrggbb` |

## 7. مثال استفاده (Usage)
قالب `views/layout.php`:

```php
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">
<title><?= Pure\Web\View::e($view->pull('title', 'پیش‌فرض')) ?></title></head>
<body><main><?= $content /* خروجی قالب اصلی — پیشاپیش تولید شده */ ?></main></body></html>
```

اجرا با `bin/php`:

```
$ bin/php -r 'require "src/autoload.php";
$v = new Pure\Web\View("views");
echo $v->render("home", ["title" => "<b>سلام</b>"], "layout");'
<!doctype html>…<title>پیش‌فرض</title>…&lt;b&gt;سلام&lt;/b&gt;…
```

خروجی انتظاری: تگ‌های `<b>` به‌صورت `&lt;b&gt;` escape شده‌اند و محتوای قالب `home` درون layout رندر شده است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- escape خودکار در سطح موتور وجود ندارد؛ رعایت `e()` در قالب‌ها الزامی است.
- پاک‌سازی `..` ساده است؛ برای دفاع چندلایه مسیر نهایی را با `realpath` و بررسی شروع از `baseDir` نیز بسنجید. منطق پیچیده در قالب‌ها ممنوع است.
- با `EXTR_SKIP` کلیدهای هم‌نام متغیرهای موجود بازنویسی نمی‌شوند؛ به نام‌گذاری داده‌ها دقت کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون eval/exec/shell_exec/system/passthru/proc_open/popen)
- [ ] هیچ `echo $var` خام در قالب‌ها باقی نمانده است

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.htmlspecialchars.php
- https://www.php.net/manual/en/function.extract.php
- https://www.php.net/manual/en/function.ob-start.php
- https://www.php.net/manual/en/function.json-encode.php
