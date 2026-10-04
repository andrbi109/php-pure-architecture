# A-05 — معماری Vertical Slice

## 1. هدف (Purpose)
این سند معماری Vertical Slice را برای «سیستم سفارش‌های یک فروشگاه کوچک» مستند می‌کند: سازمان‌دهی کد بر اساس سناریو/Feature («ثبت سفارش»، «فهرست سفارش‌ها») به‌جای لایه‌های فنی. هر Slice از Action تا Response یک جریان کامل و مستقل است و کد مشترک فقط در پوشه‌ی Shared/ زندگی می‌کند. هدف، نشان‌دادن افزایش سرعت تحویل و هم‌زمان آگاه‌سازی از هزینه‌ی تکرار بین Sliceها است.

## 2. پیش‌نیازها (Prerequisites)
- `scaffolds/router.php` + `scaffolds/request.php` + `scaffolds/response.php` — مسیریابی و پیام HTTP (Pure\Http)
- `scaffolds/pdo-factory.php` + `scaffolds/autoloader.php` — اتصال PDO مشترک و بارگذاری دستی Featureها
- `scaffolds/validator.php` — اعتبارسنجی مرزی داخل Request هر Slice
- سند «A-01 — معماری لایه‌ای» — مبنای مقایسه در بخش Trade-offs

## 3. مفهوم (Concept)
در معماری لایه‌ای، یک تغییر کوچک (مثلاً افزودن فیلد «توضیح» به سفارش) دستش را به پوشه‌های Controller و Service و Repository و DTO می‌دهد؛ در Vertical Slice هر سناریو یک ستون عمودی کامل است و تغییر فقط داخل همان ستون می‌ماند. هر Slice چهار قطعه استاندارد دارد: **Request** (پارس و اعتبارسنجی ورودی HTTP)، **Handler** (منطق سناریو)، **Response** (ساخت پاسخ)، **Action** (ورودی مسیر که این سه را به هم می‌دوزد).

کد مشترک — اتصال دیتابیس، ابزار پول، Helperهای امنیتی — در پوشه‌ی `Shared/` می‌رود؛ قانون طلایی این است که Shared فقط «ابزار» نگه دارد نه «قواعد یک Feature». اگر دو Handler دقیقاً یک قاعده‌ی کسب‌وکار را تکرار کنند (مثلاً محاسبه‌ی جمع فاکتور)، آن قاعده باید به Shared منتقل شود؛ وگرنه دو نسخه‌ی واگرا از حقیقت خواهیم داشت.

Routing هم Feature-محور می‌شود: هر Slice خودش مسیر و متد HTTP خود را اعلام می‌کند (متد استاتیک `route()`) و یک حلقه‌ی کوچک در Front Controller همه‌ی Sliceها را در Router ثبت می‌کند. افزودن Feature جدید یعنی ساختن یک پوشه و افزودن یک عضو به آرایه‌ی ثبت — بدون دست‌زدن به بقیه‌ی سیستم.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| Vertical Slice (این سند) | تغییرات Feature-محور؛ مالکیت روشن؛ حداقل برخورد بین تغییرها | تکرار ساختار و گاه منطق بین Sliceها؛ حواس‌پرتی به سمت Shared | تیم کوچک با Featureهای مستقل و تحویل سریع |
| Layered (A-01) | مرزهای فنی یکنواخت؛ قاعده‌ی مشترک قوی | یک Feature در چند پوشه پخش است | وقتی قواعد فروشگاه بین Featureها به‌شدت مشترک‌اند |
| MVC + سرویس (A-02) | آشنا برای تیم‌های وب | گروه‌بندی بر اساس نقش، نه سناریو | سایت‌های ساده‌ی HTML-محور |
| CQRS (A-06) | تفکیک نوشتن/خواندن حتی تیزتر | هزینه‌ی مدل خواندن جداگانه | وقتی خواندن‌ها پیچیده می‌شوند |

مقایسه‌ی صریح با نزدیک‌ترین جایگزین — Layered:

| معیار | Layered | Vertical Slice |
|---|---|---|
| واحد تغییر | یک Feature بین ۳-۴ پوشه پخش است | یک Feature در یک پوشه جمع است |
| قانون مشترک | در لایه‌های عمودی، یک‌جا و سخت‌گیرانه | باید آگاهانه به Shared منتقل شود |
| تست سناریو | Test doubleهای لایه‌ای | هر Slice مستقل و کوچک تست می‌شود |
| مقیاس‌پذیری فایل‌ها | تعداد کلاس در هر لایه زیاد می‌شود | تعداد پوشه‌ی Feature زیاد می‌شود |

## 5. طراحی (Design)
```
┌──────────────┐  ┌──────────────┐
│ CreateOrder  │  │ ListOrders   │
│ Request      │  │ Request      │
│ Handler      │  │ Handler      │
│ Response     │  │ Response     │
│ Action       │  │ Action       │
└──────┬───────┘  └──────┬───────┘
       └────────►▼◄───────┘
┌─────────────────────────────────────┐
│ Shared/  Db · Money · Validator …   │  ← فقط ابزار، نه قاعده‌ی Feature
└─────────────────────────────────────┘
```
```
src/Shared/Db.php
src/Orders/CreateOrder/{CreateOrderRequest · CreateOrderHandler · CreateOrderResponse · CreateOrderAction}.php
src/Orders/ListOrders/{…Request · …Handler · …Action}.php
public/index.php — Front Controller با Routing مبتنی بر Feature
```
تصمیمات کلیدی:
- هر Slice با متد استاتیک `route()` مسیر خود را اعلام می‌کند؛ Front Controller فقط ثبت و اجرا می‌کند.
- Handler هر Slice با Prepared Statement مستقیم کار می‌کند؛ Repository اشتراکی اجباری نیست. قاعده‌ی تکراری یا به Shared می‌رود یا Handler مشترک می‌شود — هرگز دو جا کپی نمی‌شود.
- Response هر Slice مسئول وضعیت HTTP و شکل JSON است؛ خطای مرزی با 422 برمی‌گردد.

## 6. پیاده‌سازی (Implementation)
```php
<?php
// src/Shared/Db.php — تنها جای ساخت اتصال برای همه‌ی Sliceها
declare(strict_types=1);
namespace Shared;
use PDO;
final class Db
{
    private static ?PDO $pdo = null; // در هر Request ساخته می‌شود (بدون حافظه‌ی مشترک بین Requestها)
    public static function pdo(): PDO
    {
        return self::$pdo ??= new PDO('mysql:host=127.0.0.1;port=13306;dbname=shop;charset=utf8mb4', 'shop', 'shop',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    }
}
```
```php
<?php
// src/Orders/CreateOrder/… — چهار فایل Slice (برای اختصار یکجا؛ در مخزن فایل‌ها جداست)
declare(strict_types=1);
namespace Orders\CreateOrder;
use Pure\Http\Request;
use Pure\Http\Response;
use Shared\Db;
final readonly class CreateOrderRequest
{
    public function __construct(public string $customer, public int $qty, public int $unitPriceToman) {}
    public static function fromRequest(Request $r): self
    {
        $c = trim($r->postStr('customer'));
        $q = filter_var($r->postStr('qty'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $p = filter_var($r->postStr('price'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1000]]);
        if ($c === '' || mb_strlen($c) > 120 || $q === false || $p === false) {
            throw new \InvalidArgumentException('ورودی سفارش نامعتبر است');
        }
        return new self($c, $q, $p);
    }
}
final class CreateOrderHandler
{
    public function handle(CreateOrderRequest $in): array
    {
        $id = 'ORD-' . bin2hex(random_bytes(8));
        Db::pdo()->prepare('INSERT INTO orders (id, customer, qty, unit_price_toman, total_toman) VALUES (:id,:c,:q,:p,:t)')
            ->execute([':id' => $id, ':c' => $in->customer, ':q' => $in->qty, ':p' => $in->unitPriceToman, ':t' => $in->qty * $in->unitPriceToman]);
        return ['id' => $id, 'customer' => $in->customer, 'total_toman' => $in->qty * $in->unitPriceToman];
    }
}
final class CreateOrderResponse
{
    public static function created(array $o): Response { return Response::json($o, 201); }
    public static function invalid(string $msg): Response { return Response::json(['error' => $msg], 422); }
}
final class CreateOrderAction
{
    /** هر Slice مسیر خودش را اعلام می‌کند — پایه‌ی Routing مبتنی بر Feature */
    public static function route(): array { return ['POST', '/orders']; }
    public function __invoke(Request $req, array $params): Response
    {
        try {
            return CreateOrderResponse::created((new CreateOrderHandler())->handle(CreateOrderRequest::fromRequest($req)));
        } catch (\InvalidArgumentException $e) {
            return CreateOrderResponse::invalid($e->getMessage());
        }
    }
}
```
```php
<?php
// src/Orders/ListOrders/… — Slice دوم؛ در Slice خواندنی، Response داخل Action فرو می‌رود
declare(strict_types=1);
namespace Orders\ListOrders;
use Pure\Http\Request;
use Pure\Http\Response;
use Shared\Db;
final readonly class ListOrdersRequest
{
    public function __construct(public int $page) {}
    public static function fromRequest(Request $r): self { return new self(max(1, $r->queryInt('page', 1))); }
}
final class ListOrdersHandler
{
    public function handle(ListOrdersRequest $in): array
    {
        $st = Db::pdo()->prepare('SELECT id, customer, total_toman FROM orders ORDER BY id DESC LIMIT 20 OFFSET :o');
        $st->execute([':o' => ($in->page - 1) * 20]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }
}
final class ListOrdersAction
{
    public static function route(): array { return ['GET', '/orders']; }
    public function __invoke(Request $req, array $params): Response
    {
        $items = (new ListOrdersHandler())->handle(ListOrdersRequest::fromRequest($req));
        return Response::json(['page' => $req->queryInt('page', 1), 'items' => $items]);
    }
}
```
```php
<?php
// public/index.php — Routing مبتنی بر Feature: هر Slice خودش را ثبت می‌کند
declare(strict_types=1);
use Orders\CreateOrder\CreateOrderAction;
use Orders\ListOrders\ListOrdersAction;
use Pure\Http\{Router, Request, Response};
require __DIR__ . '/../scaffolds/autoloader.php';
$router = new Router();
foreach ([CreateOrderAction::class, ListOrdersAction::class] as $slice) {
    [$method, $path] = $slice::route();      // Slice مسیرش را خودش اعلام می‌کند
    $router->map($method, $path, new $slice());
}
$req = Request::fromGlobals();
$m = $router->match($req->method, $req->path);
$response = is_array($m) ? ($m[0]->handler)($req, $m[1]) : ($m === 'method_not_allowed' ? Response::text('متد مجاز نیست', 405) : Response::text('یافت نشد', 404));
$response->send();
```
## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t public
curl -s -X POST http://127.0.0.1:8080/orders -d 'customer=سارا&qty=2&price=1500000'
curl -s http://127.0.0.1:8080/orders?page=1
```
خروجی انتظاری:
```
{"id":"ORD-6b2a…","customer":"سارا","total_toman":3000000}   ← 201
{"page":1,"items":[{"id":"ORD-6b2a…","customer":"سارا","total_toman":3000000}]}
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- تکرار ساختار (و گاه منطق) بین Sliceها واقعی است؛ قواعد مشترک باید آگاهانه به Shared/ منتقل شوند. Shared/ خطر «زباله‌دان مشترک» دارد؛ اگر Handlerها به آن راه یابند به Layered ناقص برمی‌گردید.
- جریان‌های چندFeatureای (مثلاً «ثبت سفارش + کسر موجودی + صدور فاکتور») بین دو Slice تقسیم می‌شوند؛ برای آن‌ها Handler مشترک یا A-01/A-04 مناسب‌تر است.
- `php -S` تک‌نخی و فقط برای توسعه است؛ پردازش‌ها در هر نشست دوباره استارت می‌شوند و Static ساده در کلاس‌ها بین Requestها دوام ندارد. `pdo_sqlite` در بیلد استاتیک غایب است؛ از MariaDB کاربر-فضا (پورت 13306) یا اکستنشن SQLite3 استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط PHP خالص و scaffoldهای محلی)
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، اعتبارسنجی در Request، خروجی JSON امن)
- [ ] هر Slice چهار قطعه‌ی Request/Handler/Response/Action را دارد و مسیرش را خودش اعلام می‌کند
- [ ] هیچ قاعده‌ی کسب‌وکار بین دو Slice کپی نشده است

## 10. منابع و ارجاعات (References)
- برنامه‌نویسی شیءگرا و Final Class در PHP: https://www.php.net/manual/en/language.oop5.final.php
- PDO و Prepared Statementها: https://www.php.net/manual/en/book.pdo.php
- filter_var و اعتبارسنجی: https://www.php.net/manual/en/function.filter-var.php
- PSR-4 — قرارداد بارگذاری خودکار (مرجع مفهومی): https://www.php-fig.org/psr/psr-4/
- PSR-12 — قرارداد سبک کدنویسی (مرجع مفهومی): https://www.php-fig.org/psr/psr-12/
