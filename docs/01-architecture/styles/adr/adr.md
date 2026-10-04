# A-03 — معماری ADR (Action-Domain-Responder)

## 1. هدف (Purpose)
این سند الگوی ADR (Action-Domain-Responder) را برای «سیستم سفارش‌های یک فروشگاه کوچک» مستند می‌کند: برای هر مسیر HTTP یک Action تک‌مسئولیتی، یک Domain بدون اطلاع از HTTP، و یک Responder که تنها سازنده‌ی پاسخ است. هدف دوم، معرفی Payload به‌عنوان DTO تغییرناپذیر (readonly class) بین Action و Responder و نشان‌دادن اینکه ADR پالایش MVC برای دنیای Request/Response است.

## 2. پیش‌نیازها (Prerequisites)
- `scaffolds/router.php` + `scaffolds/request.php` + `scaffolds/response.php` — مسیریابی و پیام‌های HTTP (Pure\Http)
- `scaffolds/pipeline.php` — Middleware قبل از Action (احراز هویت، Rate Limit)
- `scaffolds/validator.php` — اعتبارسنجی مرزی در صورت ترجیح به Payload دستی
- `scaffolds/pdo-factory.php` + `scaffolds/repository.php` — اتصال DB و الگوی Repository
- سند «A-02 — معماری MVC در PHP خالص» برای مقایسه‌ی مرجع

## 3. مفهوم (Concept)
ADR سه نقش را با یک قرارداد ترتیبی تعریف می‌کند: **Action** تنها ورودی هر مسیر است؛ ورودی خام HTTP را به یک Payload معتبر تبدیل می‌کند و Domain را صدا می‌زند. **Domain** منطق کسب‌وکار («ثبت سفارش سارا با ۲ عدد قلم») را اجرا می‌کند و نتیجه‌ای دامنه‌محور برمی‌گرداند — هیچ type از Request/Response در امضایش نیست. **Responder** تنها جایی است که کد وضعیت، هدرها و بدنه ساخته می‌شود؛ JSON می‌دهد یا HTML، تصمیمش فقط آنجاست.

Payload حلقه‌ی اتصال است: یک `readonly class` که داده‌ی معتبر (یا پیام خطای مرزی) را حمل می‌کند و چون تغییرناپذیر است، از تغییر وضعیت پنهان بین لایه‌ها جلوگیری می‌کند. جریان داده یک‌طرفه است: `Request → Payload → Domain → نتیجه → Responder → Response` و هیچ گامی به عقب نمی‌خواند.

چرا «پالایش MVC»؟ در MVC کلاسیک Controller دو مسئولیت دارد: پردازش و پاسخ‌سازی؛ این دو در پروژه‌های واقعی جدا نمی‌شوند و Controller به کلاس چندمنظوره تبدیل می‌شود. ADR همین را می‌شکند، و چون در هر مسیر یک Action داریم (نه یک Controller با چند اکشن)، تست‌ها کوچک و رفتارها صریح می‌شوند؛ بهای آن، تعداد فایل‌های بیشتر است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | کی استفاده کنیم |
|---|---|---|---|
| ADR (این سند) | جداسازی کامل پردازش از پاسخ؛ Action تک‌مسئولیتی | فایل‌های پرشمار؛ برای هر مسیر سه قطعه | APIهای HTTP-محور با قواعد پاسخ متنوع |
| MVC + لایه‌ی سرویس (A-02) | فایل کمتر؛ آشناتر برای تیم‌های وب کلاسیک | مرز پاسخ‌سازی داخل Controller باقی می‌ماند | سایت‌های HTML-محور با اکشن‌های ساده |
| Layered (A-01) | نقشه‌ی ذهنی لایه‌ای پایدار | با تمرکز HTTP هماهنگ خودکار نیست | وقتی کانال‌های غیرHTTP هم دارید |
| Router Closure بدون لایه | سریع‌ترین راه برای دمو | منطق پخش در Routeها؛ تست‌ناپذیر | اسکریپت‌های یک‌باره |

مقایسه‌ی صریح با نزدیک‌ترین جایگزین — MVC:

| معیار | MVC کلاسیک | ADR |
|---|---|---|
| واحد مسیر | Controller با چند اکشن | یک Action به‌ازای هر مسیر |
| ساخت پاسخ | در Controller (در کنار منطق) | فقط در Responder |
| داده‌ی بین‌لایه | آرایه‌های loose | Payload تغییرناپذیر (readonly) |

## 5. طراحی (Design)
```
Request → Router → Action
                    │ ۱) CreateOrderPayload::fromArray($req)   ← اعتبارسنجی مرزی
                    │ ۲) Domain: CreateOrderService::place()   ← بدون HTTP
                    ▼ ۳) CreateOrderResponder::created()/invalid()
                 Response (201 JSON | 422 JSON)
```
```
src/Adr/Order/CreateOrderPayload.php    — readonly DTO بین Action و Responder
src/Domain/Order/…                      — Order · OrderRepositoryInterface · CreateOrderService
src/Adr/Order/CreateOrderResponder.php — تنها جایی که HTTP ساخته می‌شود
src/Adr/Order/CreateOrderAction.php     — ورودی مسیر POST /orders
public/index.php                        — Wiring (مطابق الگوی A-02)
```
تصمیمات کلیدی:
- Domain هیچ type از `Pure\Http\*` در امضا ندارد؛ Payload و نتیجه‌ی دامنه مرزها را می‌سازند.
- Payload با `readonly class` تغییرناپذیر است (نیازمند PHP ≥ 8.2؛ برای 8.1 فقط propertyهای readonly).
- خطای اعتبارسنجی مرزی در خود Payload حمل می‌شود تا Responder تصمیم نمایش بگیرد.
- Responder برای هر مسیر یک کلاس است؛ افزودن قالب/نسخه‌ی پاسخ فقط آنجا تغییر می‌کند.

## 6. پیاده‌سازی (Implementation)
```php
<?php
// src/Adr/Order/CreateOrderPayload.php — Payload: DTO تغییرناپذیر بین Action و Responder
declare(strict_types=1);
namespace Adr\Order;
final readonly class CreateOrderPayload
{
    public function __construct(
        public string $customer,
        public int $qty,
        public int $unitPriceToman,
        public ?string $error = null, // پیام اعتبارسنجی مرزی؛ null یعنی معتبر
    ) {}
    /** تنها جای پارس داده‌ی خام درخواست */
    public static function fromArray(array $in): self
    {
        $c = trim((string) ($in['customer'] ?? ''));
        $q = filter_var($in['qty'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $p = filter_var($in['price'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1000]]);
        if ($c === '' || mb_strlen($c) > 120) { return new self($c, 0, 0, 'نام مشتری الزامی و حداکثر ۱۲۰ کاراکتر است'); }
        if ($q === false || $p === false) { return new self($c, 0, 0, 'تعداد یا مبلغ نامعتبر است'); }
        return new self($c, $q, $p);
    }
}
```
```php
<?php
// src/Domain/Order/{Order.php · OrderRepositoryInterface.php · CreateOrderService.php} — برای اختصار یکجا
declare(strict_types=1);
namespace Domain\Order;
final class Order
{
    public function __construct(
        public readonly string $id,
        public readonly string $customer,
        public readonly int $qty,
        public readonly int $unitPriceToman,
    ) {}
    public function totalToman(): int { return $this->qty * $this->unitPriceToman; }
}
interface OrderRepositoryInterface
{
    public function nextId(): string;
    public function save(Order $order): void;
}
final class CreateOrderService
{
    public function __construct(private readonly OrderRepositoryInterface $orders) {}
    /** نتیجه‌ی دامنه — هیچ شیء HTTP در ورودی یا خروجی نیست */
    public function place(string $customer, int $qty, int $unitPriceToman): Order
    {
        $o = new Order($this->orders->nextId(), $customer, $qty, $unitPriceToman);
        $this->orders->save($o);
        return $o;
    }
}
```
```php
<?php
// src/Adr/Order/CreateOrderResponder.php — تنها جایی که HTTP ساخته می‌شود
declare(strict_types=1);
namespace Adr\Order;
use Domain\Order\Order;
use Pure\Http\Response;
final class CreateOrderResponder
{
    public function created(Order $o): Response
    {
        return Response::json(['id' => $o->id, 'customer' => $o->customer, 'total_toman' => $o->totalToman(), 'status' => 'created'], 201);
    }
    public function invalid(CreateOrderPayload $p): Response
    {
        return Response::json(['error' => $p->error], 422);
    }
}
```
```php
<?php
// src/Adr/Order/CreateOrderAction.php — Action تک‌مسئولیتی برای POST /orders
declare(strict_types=1);
namespace Adr\Order;
use Domain\Order\CreateOrderService;
use Pure\Http\Request;
use Pure\Http\Response;
final class CreateOrderAction
{
    public function __construct(private readonly CreateOrderService $domain) {}
    public function __invoke(Request $req, array $params): Response
    {
        $payload = CreateOrderPayload::fromArray($req->isJson() ? $req->json() : $req->post);
        if ($payload->error !== null) {
            return (new CreateOrderResponder())->invalid($payload);
        }
        $order = $this->domain->place($payload->customer, $payload->qty, $payload->unitPriceToman);
        return (new CreateOrderResponder())->created($order);
    }
}
```
```php
<?php
// public/index.php (گزیده) — Wiring مسیر POST /orders؛ Front Controller مطابق الگوی A-02
declare(strict_types=1);
use Adr\Order\CreateOrderAction;
use Domain\Order\CreateOrderService;
use Pure\Http\Router;
require __DIR__ . '/../scaffolds/autoloader.php';
// ... ثبت نگاشت‌های Autoloader طبق سند A-01 و ساخت $pdo با PDOFactory (پورت 13306) ...
$router = new Router();
$router->post('/orders', new CreateOrderAction(new CreateOrderService(new Infrastructure\Persistence\PdoOrderRepository($pdo))));
$req = Pure\Http\Request::fromGlobals();
$m = $router->match($req->method, $req->path);
$response = is_array($m) ? ($m[0]->handler)($req, $m[1]) : Pure\Http\Response::text('یافت نشد', 404);
$response->send();
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t public
curl -s -X POST http://127.0.0.1:8080/orders -d 'customer=سارا&qty=2&price=1500000'
curl -s -o /dev/null -w '%{http_code}\n' -X POST http://127.0.0.1:8080/orders -d 'qty=0'
```
خروجی انتظاری:
```
{"id":"ORD-7be1…","customer":"سارا","total_toman":3000000,"status":"created"}   ← 201
422
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- برای هر مسیر سه قطعه (Action/Payload/Responder) ساخته می‌شود؛ در پروژه‌های کوچک حجم فایل‌ها بیشتر از سود است.
- `readonly class` نیازمند PHP ≥ 8.2 است؛ روی 8.1 از `final class` با propertyهای readonly استفاده کنید.
- Payload برای هر مسیر جدا است و در مسیرهای شبیه هم تکرار می‌شود؛ گاهی یک Shared\Payload توجیه دارد.
- Domain نباید به Payload وابسته شود؛ اگر چنین شد، مرز ADR شکسته و به MVC برگشته‌اید.
- `php -S` تک‌نخی و فقط برای توسعه است؛ بدون حافظه‌ی مشترک بین Requestها و با ری‌استارت پردازش‌ها در هر نشست.
- `pdo_sqlite` غایب است؛ از MariaDB کاربر-فضا (پورت 13306) یا اکستنشن SQLite3 استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط PHP خالص و scaffoldهای محلی)
- [ ] سازگار با PHP 8.x (Payload با readonly class روی 8.2+)
- [ ] اجراشدنی با bin/php
- [ ] امن (اعتبارسنجی مرزی، Response::json با فلگ‌های امن XSS، Prepared Statement در Adapter)
- [ ] Domain هیچ type از Request/Response ندارد
- [ ] هر مسیر دقیقاً یک Action تک‌مسئولیتی دارد

## 10. منابع و ارجاعات (References)
- readonly class در PHP: https://www.php.net/manual/en/language.oop5.properties.php
- filter_var و FILTER_VALIDATE_INT: https://www.php.net/manual/en/function.filter-var.php
- PDO و Prepared Statementها: https://www.php.net/manual/en/book.pdo.php
- PSR-7 — قرارداد پیام HTTP (مرجع مفهومی): https://www.php-fig.org/psr/psr-7/
- PSR-15 — قرارداد Middleware/Handler (مرجع مفهومی): https://www.php-fig.org/psr/psr-15/
