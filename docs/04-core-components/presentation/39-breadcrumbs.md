# C-39 — Breadcrumbs

## 1. هدف (Purpose)
ساخت «مسیر راهنما» (Breadcrumbs) برای نشان‌دادن جایگاه فعلی کاربر در سلسله‌مراتب سایت: افزودن آیتم‌ها به‌صورت برنامه‌نویسی یا تولید خودکار از Routeهای نام‌دار (با `Router::url`)، و رندر امن HTML که صفحه‌ی جاری در آن لینک نیست. Scaffold مرجع: «scaffolds/router.php» و C-36.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `declare(strict_types=1);`
- scaffold «scaffolds/router.php» — متد `url($name, $params)` برای ساخت لینک آیتم‌ها (با C-36)؛ نمایش در layout با C-33

## 3. مفهوم (Concept)
- Breadcrumbs سلسله‌مراتب **منطقی** صفحه را نشان می‌دهد (خانه › دسته › محصول)، نه تاریخچه‌ی مرور کاربر.
- هر آیتم دو چیز دارد: برچسب (label) و URL اختیاری؛ **آخرین آیتم (صفحه‌ی جاری) هرگز لینک نمی‌شود**.
- ساخت از Route: زنجیره‌ای از نام‌های مسیر داده می‌شود و لینک‌ها با reverse routing ساخته می‌شوند تا تغییر مسیرها لینک‌ها را نشکند.
- رندر شامل `aria-label="breadcrumb"` و `aria-current="page"` برای دسترس‌پذیری است.
- همه‌ی برچسب‌ها و URLها پیش از چاپ با `htmlspecialchars(ENT_QUOTES, 'UTF-8')` escape می‌شوند.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | Breadcrumbs با Route (این سند) | هاردکد در هر قالب | تاریخچه‌ی Session |
|---|---|---|---|
| پایداری با تغییر مسیر | بله (reverse routing) | شکننده | بله |
| معنای نمایش‌داده‌شده | سلسله‌مراتب منطقی | دستی | مسیر رفت‌وبرگشت |
| هزینه‌ی پیاده‌سازی | ~۵۰ خط | صفر ولی پرتکرار | متوسط |
| اثر UX | جهت‌یابی استاندارد | ناهماهنگ | گیج‌کننده |

جایگزین، نگهداری تاریخچه‌ی مرور در Session است؛ خروجی با هر رفت‌وبرگشت تغییر می‌کند و سئو و کاربر را گیج می‌کند. سلسله‌مراتب منطقی مبتنی بر Route، استاندارد پذیرفته‌شده است.

## 5. طراحی (Design)
- کلاس `final` با API روان (`add()` خودش را برمی‌گرداند تا زنجیره شود).
- `fromRoutes()` آرایه‌ی `نام‌مسیر => پارامترها` را می‌گیرد و برچسب را از نام مسیر می‌سازد.
- برچسب پیش‌فرض = نام مسیر؛ می‌توان برچسب صریح هم داد (`نام مسیر|برچسب`).
- `render()` تنها نقطه‌ی تولید HTML است؛ داده‌ی خام هیچ‌وقت مستقیم چاپ نمی‌شود.
- صفحه‌ی جاری با `<span aria-current="page">` رندر می‌شود نه `<a>`.

## 6. پیاده‌سازی (Implementation)
فایل کامل `src/Pure/Web/Breadcrumbs.php`:

```php
<?php
declare(strict_types=1);

namespace Pure\Web;

use Pure\Http\Router;

/** مسیر راهنما — داده از Route، رندر امن، صفحه‌ی جاری لینک نیست */
final class Breadcrumbs
{
    /** @var list<array{label:string,url:?string}> */
    private array $items = [];

    /** افزودن آیتم؛ API روان برای ساخت زنجیره‌ای */
    public function add(string $label, ?string $url = null): self
    {
        $this->items[] = ['label' => $label, 'url' => $url];
        return $this;
    }

    /**
     * ساخت از Routeهای نام‌دار (reverse routing با Router::url)
     * @param array<string|array{0:string,1:array}> $chain نام مسیر یا [نام، پارامترها]
     */
    public static function fromRoutes(Router $router, array $chain): self
    {
        $b = new self();
        foreach ($chain as $entry) {
            if (is_string($entry)) {
                $b->add($entry, $router->url($entry));
                continue;
            }
            [$name, $params] = [(string) $entry[0], (array) ($entry[1] ?? [])];
            $b->add($name, $router->url($name, $params));
        }
        return $b;
    }

    /** رندر امن — آخرین آیتم لینک نیست و aria-current دارد */
    public function render(): string
    {
        if ($this->items === []) {
            return '';
        }
        $html = '<nav aria-label="breadcrumb"><ol class="breadcrumbs">';
        $last = count($this->items) - 1;
        foreach ($this->items as $i => $item) {
            $label = htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8');
            $isLast = ($i === $last);
            $html .= '<li>';
            if (!$isLast && $item['url'] !== null && $item['url'] !== '') {
                $html .= '<a href="' . htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') . '">'
                    . $label . '</a>';
            } else {
                $html .= '<span aria-current="page">' . $label . '</span>';
            }
            $html .= '</li>';
        }
        return $html . '</ol></nav>' . "\n";
    }
}
```

### جدول راهنمای UX
| اصل | توضیح |
|---|---|
| حداکثر عمق ۵ آیتم | عمیق‌تر یعنی گم‌شدن کاربر؛ سلسله‌مراتب را بازطراحی کنید |
| صفحه‌ی جاری لینک نباشد | استاندارد آشنای کاربران و screen readerها |
| «خانه» همیشه اولین آیتم | لنگر جهت‌یابی کاربر |
| سلسله‌مراتب منطقی، نه تاریخچه | با back/forward مرورگر خلط نشود |
| مخفی در صفحه‌ی اصلی | مسیر راهنما در خانه بی‌معناست |
| سازگاری RTL | با `dir="rtl"` ترتیب ol به‌درستی برعکس می‌شود |
| aria-current="page" | اعلام موقعیت به فناوری‌های کمکی |

## 7. مثال استفاده (Usage)
```php
$router = new Pure\Http\Router();
$router->get('/', 'HomeController@index', 'home');
$router->get('/products', 'ProductController@index', 'product.index');
$router->get('/products/{id}', 'ProductController@show', 'product.show');

$bc = Pure\Web\Breadcrumbs::fromRoutes($router, [
    ['home'],
    ['product.index'],
    ['product.show', ['id' => 42]],
]);
echo $bc->render();
```

اجرا با `bin/php` و خروجی انتظاری:

```
$ bin/php -r 'require "src/autoload.php";
$r = new Pure\Http\Router(); $r->get("/", "h", "home"); $r->get("/products", "h", "product.index");
$bc = Pure\Web\Breadcrumbs::fromRoutes($r, ["home", "product.index"]);
$bc->add("لپ‌تاپ <b>گیمینگ</b>", null);
echo $bc->render();'
<nav aria-label="breadcrumb"><ol class="breadcrumbs">
<li><a href="/">home</a></li><li><a href="/products">product.index</a></li>
<li><span aria-current="page">لپ‌تاپ &lt;b&gt;گیمینگ&lt;/b&gt;</span></li></ol></nav>
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- برچسب پیش‌فرض نام فنی مسیر است؛ برای فارسی‌سازی از `add()` با برچسب صریح استفاده کنید (یا با C-40 ترجمه کنید).
- `fromRoutes()` آیتمِ بدون نام را با استثنای Router مواجه می‌کند؛ نام‌ها را هنگام تعریف مسیر ثبت کنید.
- depth کنترل نمی‌شود؛ سقف ۵ آیتم را در سطح برنامه رعایت کنید.
- خروجی مستقیم echo می‌شود؛ از قرار دادن در متغیر بدون چاپِ escape‌شده اطمینان حاصل کنید (خودش امن است).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (escape کامل label و URL)
- [ ] صفحه‌ی جاری هیچ‌گاه لینک فعال نیست

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.htmlspecialchars.php
- https://www.php.net/manual/en/function.count.php
