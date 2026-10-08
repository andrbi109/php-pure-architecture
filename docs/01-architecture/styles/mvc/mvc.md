# A-02 — معماری MVC در PHP خالص

## 1. هدف (Purpose)
این سند نشان می‌دهد چگونه الگوی MVC (Model-View-Controller) را بدون هیچ فریم‌ورکی و فقط با Front Controller + Router دستی برای «سیستم سفارش‌های یک فروشگاه کوچک» برپا کنیم. هدف دوم، تحلیل ریشه‌ی «Controller چاق» (Fat Controller) در MVC خالص و ارائه‌ی درمان آن با لایه‌ی سرویس است. سند همچنین تست‌پذیری MVC کلاسیک را با ADR (سند A-03) مقایسه می‌کند تا انتخاب بین آن‌ها آگاهانه باشد.

## 2. پیش‌نیازها (Prerequisites)
- `scaffolds/router.php` — Router دستی با پارامتر مسیر (Pure\Http\Router)
- `scaffolds/request.php` + `scaffolds/response.php` — اشیاء Request/Response تغییرناپذیر (Pure\Http)
- `scaffolds/view.php` — نسخه‌ی کامل‌تر رندر قالب (Pure\Web\View)؛ این سند View را دستی و مینیمال می‌سازد
- `scaffolds/csrf.php` + `scaffolds/session.php` + `scaffolds/pdo-factory.php` + `scaffolds/autoloader.php` — امنیت فرم، اتصال PDO و بارگذاری دستی کلاس‌ها

## 3. مفهوم (Concept)
MVC سه نقش را جدا می‌کند: **Model** (داده و منطق — نه فقط «کلاس جدول»)، **View** (نمایش)، **Controller** (ترجمه‌ی ورودی کاربر به فراخوانی Model و انتخاب View). در وبِ PHP، نسخه‌ی عملیِ MVC با الگوی Front Controller (کنترل‌کننده‌ی پیشین) پیاده می‌شود: همه‌ی درخواست‌ها به `public/index.php` می‌روند، Router مسیر را به یک متد Controller نگاشت می‌کند و Controller خروجی را به‌صورت Response برمی‌گرداند. تفاوت با مدل قدیمیِ «یک فایل PHP به‌ازای هر صفحه»: نقطه‌ی ورود واحد، بوت‌استرپ واحد و مسیرهای تمیز.

آسیب شناخته‌شده‌ی این الگو در PHP خالص، «Controller چاق» است: وقتی Controller بدون لایه‌ی سرویس کار می‌کند، اعتبارسنجی، SQL، محاسبه‌ی قیمت، ارسال ایمیل و رندر همه در یک کلاس جمع می‌شوند. نتیجه: تکرار قواعد بین اکشن‌ها، تست‌پذیری دشوار (نیاز به سوپرگلوبال و دیتابیس واقعی) و نشت منطق کسب‌وکار به کد HTTP.

راه‌حل، درج یک لایه‌ی سرویس (Service Layer) بین Controller و Repository است: Controller فقط HTTP را ترجمه می‌کند، Service قواعد را نگه می‌دارد و Repository تنها جایی است که SQL نوشته می‌شود. با این کار MVC از «الگوی نمایشی» به یک معماری سه‌لایه‌ی کارا تبدیل می‌شود و در صورت رشد سیستم، مسیر مهاجرت به ADR یا Layered (سندهای A-01/A-03) باز می‌ماند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| MVC کلاسیک (Controller مستقیم با Model) | حداقل فایل، شروع فوری | Controller چاق، تست سخت، منطق پراکنده | پروتوتایپ و دموی چندروزه |
| MVC + لایه‌ی سرویس (این سند) | قواعد یک‌جا، تست‌پذیر، Controller نازک | یک لایه‌ی بیشتر برای نگهداری | اپ واقعی فروشگاه کوچک |
| ADR (سند A-03) | جداسازی کامل پاسخ‌سازی از پردازش | شمار فایل‌ها بیشتر (Action/Responder) | APIهای HTTP-محور |
| MVC فریم‌ورکی | اکوسیستم آماده | وابستگی خارجی — خارج از ماموریت این مخزن | خارج از محدوده‌ی PHP خالص |

مقایسه‌ی صریح با نزدیک‌ترین جایگزین — ADR: در MVC، Controller هم «چه اتفاقی بیفتد» را تصمیم می‌گیرد و هم «پاسخ چگونه ساخته شود»؛ ADR همین دو مسئولیت را به Action و Responder می‌شکند. تست‌پذیری:

| وجه | MVC کلاسیک | ADR |
|---|---|---|
| واحد تست | Controller + Model درهم | Action / Domain / Responder جدا |
| پیش‌نیاز تست | شبیه‌سازی Request، View و گاه Session | Payload و داده‌ی دامنه‌ی ساده |
| اثر جانبی HTTP | `header()`/`echo` در Controller ممکن است | فقط در Responder متمرکز |
| سرعت بازخورد تست | متوسط | بالا |

## 5. طراحی (Design)
```
Request → Front Controller (public/index.php)
            └─ Router (scaffolds/router.php) → Controller
                    ├─ Service (منطق فروشگاه) → Repository (تنها جای SQL)
                    └─ View (قالب PHP با escaping) → Response::send()
```
```
public/index.php — Front Controller و Wiring
src/Controller/ProductController.php · src/View/ProductView.php
src/Model/ProductService.php (لایه‌ی سرویس) · src/Model/ProductRepository.php (تنها جای SQL)
```
تصمیمات کلیدی:
- Controller هرگز SQL نمی‌نویسد و `echo`/`header` مستقیم ندارد؛ خروجی همیشه `Pure\Http\Response` است.
- منطق قاعده‌محور (سقف طول نام، حداقل قیمت) فقط در Service است، نه در Controller یا View.
- همه‌ی خروجی View با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` escaping می‌شود (ضد XSS) و فرم‌های POST توکن CSRF می‌گیرند (scaffolds/csrf.php).

## 6. پیاده‌سازی (Implementation)
```php
<?php
// public/index.php — Front Controller: تنها نقطه‌ی ورود HTTP
declare(strict_types=1);
use App\Controller\ProductController;
use App\Model\{ProductRepository, ProductService};
use Pure\Http\{Request, Response, Router};
require __DIR__ . '/../scaffolds/autoloader.php';
$root = dirname(__DIR__);
Pure\Autoload\Autoloader::register(['App\\' => $root . '/src'], [
    'Pure\\Http\\Router'   => $root . '/scaffolds/router.php',
    'Pure\\Http\\Request'  => $root . '/scaffolds/request.php',
    'Pure\\Http\\Response' => $root . '/scaffolds/response.php',
]);
// MariaDB کاربر-فضا روی پورت 13306؛ EMULATE_PREPARES=false برای Prepared Statement واقعی
$pdo = new PDO('mysql:host=127.0.0.1;port=13306;dbname=shop;charset=utf8mb4', 'shop', 'shop',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$controller = new ProductController(new ProductService(new ProductRepository($pdo)));
$router = new Router();
$router->get('/products', [$controller, 'list']);
$router->post('/products', [$controller, 'create']);
$req = Request::fromGlobals();
$m = $router->match($req->method, $req->path);
$response = match (true) {
    is_array($m) => ($m[0]->handler)($req, $m[1]), // فراخوانی [controller, method] با پارامترهای مسیر
    $m === 'method_not_allowed' => Response::text('متد مجاز نیست', 405),
    default => Response::text('صفحه‌ی موردنظر یافت نشد', 404),
};
$response->send();
```
```php
<?php
// src/Controller/ProductController.php — کنترلر نازک: فقط ترجمه‌ی HTTP ↔ سرویس
declare(strict_types=1);
namespace App\Controller;
use App\Model\ProductService;
use App\View\ProductView;
use Pure\Http\Request;
use Pure\Http\Response;
final class ProductController
{
    public function __construct(private readonly ProductService $products) {}
    /** GET /products — فهرست محصولات */
    public function list(Request $req, array $params): Response
    {
        return Response::html(ProductView::list($this->products->page($req->queryInt('page', 1))));
    }
    /** POST /products — ثبت محصول؛ بررسی CSRF پیش از این متد (scaffolds/csrf.php) */
    public function create(Request $req, array $params): Response
    {
        try {
            $this->products->create($req->postStr('name'), (int) $req->postStr('price', '0'));
            return Response::redirect('/products'); // الگوی Post/Redirect/Get
        } catch (\InvalidArgumentException $e) {
            return Response::html(ProductView::form($e->getMessage()), 422);
        }
    }
}
```
```php
<?php
// src/Model/ProductService.php — لایه‌ی سرویس: قواعد اینجا می‌مانند تا Controller نازک بماند
declare(strict_types=1);
namespace App\Model;
final class ProductService
{
    public function __construct(private readonly ProductRepository $repo) {}
    public function page(int $p): array { return $this->repo->page(max(1, $p), 20); }
    public function create(string $name, int $priceToman): int
    {
        if (trim($name) === '' || mb_strlen($name) > 100 || $priceToman < 1000) {
            throw new \InvalidArgumentException('نام الزامی و حداکثر ۱۰۰ کاراکتر و قیمت حداقل ۱۰۰۰ تومان است');
        }
        return $this->repo->insert(trim($name), $priceToman);
    }
}
```
```php
<?php
// src/Model/ProductRepository.php — تنها جایی که SQL وجود دارد
declare(strict_types=1);
namespace App\Model;
use PDO;
final class ProductRepository
{
    public function __construct(private readonly PDO $pdo) {}
    public function page(int $page, int $per): array
    {
        $st = $this->pdo->prepare('SELECT id, name, price_toman FROM products ORDER BY id DESC LIMIT :l OFFSET :o');
        $st->execute([':l' => $per, ':o' => ($page - 1) * $per]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
    public function insert(string $name, int $priceToman): int
    {   // Prepared Statement — ضد SQL Injection
        $this->pdo->prepare('INSERT INTO products (name, price_toman) VALUES (:n, :p)')->execute([':n' => $name, ':p' => $priceToman]);
        return (int) $this->pdo->lastInsertId();
    }
}
```
```php
<?php
// src/View/ProductView.php — View دستی: قالب PHP خالص با escaping اجباری
declare(strict_types=1);
namespace App\View;
final class ProductView
{
    public static function list(array $rows): string
    {
        $tr = '';
        foreach ($rows as $r) {
            $tr .= '<tr><td>' . htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') . '</td><td>'
                 . number_format((int) $r['price_toman']) . '</td></tr>';
        }
        return "<h1>فهرست محصولات</h1>\n<table>{$tr}</table>";
    }
    public static function form(string $error = ''): string
    {   // در فرم واقعی، توکن CSRF از متد hiddenField() کلاس Pure\Security\Csrf درج شود (instance؛ سند S-24)
        $e = $error === '' ? '' : '<p class="error">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</p>';
        return $e . '<form method="post" action="/products"><input name="name" required>'
             . '<input name="price" type="number" required><button>ثبت</button></form>';
    }
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t public        # وب‌سرور توسعه (تک‌نخی)
curl -s http://127.0.0.1:8080/products
curl -s -o /dev/null -w '%{http_code}\n' -X POST http://127.0.0.1:8080/products -d 'name=قلم&price=25000'
```
خروجی انتظاری:
```
<h1>فهرست محصولات</h1>
<table><tr><td>قلم</td><td>25,000</td></tr></table>
302
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- MVC کلاسیک مرز «منطق» و «نمایش» را سفت نمی‌کند؛ بدون انضباط لایه‌ی سرویس دوباره Controller چاق می‌سازید، و برای APIهای صرف ساخت پاسخ داخل Controller مسئولیت اضافه است — ببینید A-03.
- `php -S` تک‌نخی و فقط برای توسعه است؛ بین Requestها حافظه‌ی مشترک نیست و هر درخواست Wiring را از نو می‌سازد.
- `pdo_sqlite` در بیلد استاتیک غایب است؛ از MariaDB کاربر-فضا (پورت 13306) یا اکستنشن SQLite3 استفاده کنید.
- View دستی یعنی escaping با شماست: هر متغیر بیرونی باید `htmlspecialchars` شود؛ غفلت یعنی XSS. Routing با پارامتر UTF-8 فارسی باید test شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط PHP خالص و scaffoldهای محلی)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، escaping کامل View، توکن CSRF برای POST)
- [ ] هیچ SQL و هیچ `header()`/`echo` مستقیم در Controller نیست
- [ ] همه‌ی قواعد کسب‌وکار فقط در ProductService است

## 10. منابع و ارجاعات (References)
- htmlspecialchars — خط دفاعی View: https://www.php.net/manual/en/function.htmlspecialchars.php
- PDO و Prepared Statementها: https://www.php.net/manual/en/book.pdo.php
- header و Response در PHP: https://www.php.net/manual/en/function.header.php
- PSR-4 — قرارداد بارگذاری خودکار (مرجع مفهومی): https://www.php-fig.org/psr/psr-4/
- PSR-7 — قرارداد پیام HTTP (مرجع مفهومی، بدون وابستگی): https://www.php-fig.org/psr/psr-7/
