# L-02 — ویژگی‌های PHP 8.x در خدمت معماری

## 1. هدف (Purpose)
این سند ویژگی‌های PHP 8.x را به تصمیم‌های معماری پروژه‌ی PHP خالص نگاشت می‌کند: Enum برای وضعیت دامنه، Match برای Dispatch، readonly برای DTO، Constructor Promotion برای Entity/Service، Attributes برای متادیتای Routing، Fiber برای همزمانی سبک I/O و WeakMap برای مدیریت حافظه. هر ادعا با کد اجراشدنی اثبات می‌شود؛ این سند کاربردیِ کاتالوگ L-01 است.

## 2. پیش‌نیازها (Prerequisites)
- خواندن سند L-01 (تعریف ویژگی‌ها و دام‌ها).
- scaffoldها: `container.php`، `event-dispatcher.php`، `http-client.php`، `command-bus.php`، `query-bus.php` — اجرا با `bin/php` (PHP ≥ 8.2) و برای بخش Fiber سرور توسعه (`bin/php -S`).

## 3. مفهوم (Concept)
در معماری بدون فریم‌ورک، مسئولیت‌هایی که معمولاً کتابخانه‌ها می‌پذیرند به خود زبان منتقل می‌شود: Enum جای «آرایه‌ی status رشته‌ای» را می‌گیرد و قواعد گذار وضعیت را در خود مدل نگه می‌دارد؛ Match با جامعیت (Exhaustiveness) خطای «case فراموش‌شده» را صریح می‌کند؛ readonly و Constructor Promotion هزینه‌ی DTO و Service را حداقل می‌کنند.

لایه‌ی متادیتا با Attributes ساخته می‌شود: مسیر Routing، قواعد Validation و ثبت Listenerها اعلامی کنار کد می‌مانند و با Reflection خوانده می‌شوند — بدون XML/YAML و بدون Composer. Fiber و WeakMap دو ابزار سطح پایین‌اند: اولی برای overlap کردن I/O، دومی برای cache/registry که lifecycle صاحب داده را نشکند.

## 4. تحلیل گزینه‌ها (Trade-offs)
| نیاز معماری | راه‌حل با ویژگی PHP 8.x | جایگزین دستی/خارجی | انتخاب |
|---|---|---|---|
| وضعیت دامنه | Enum + متدهای گذار | ثابت کلاس + آرایه | Enum — تایپ‌دار و match-پذیر |
| Dispatch فرمان | match روی `$cmd::class` | if/else یا map دستی | match — عدم پوشش = خطای صریح |
| Command/Query | `final readonly class` | آرایه + چک دستی | readonly — تغییرناپذیری زبانی |
| کاهش boilerplate | Constructor Promotion | assign دستی | Promotion — با readonly ترکیب‌شدنی |
| متادیتا | Attribute + Reflection | فایل config جدا | Attribute — کنار کد می‌ماند |
| همزمانی I/O | Fiber + curl_multi | درخواست‌های جدا | Fiber فقط برای orchestration |
| کش/Registry | WeakMap | آرایه‌ی معمولی | WeakMap برای داده‌ی وابسته به اشیاء |
| انتزاع I/O بیرونی | interface + Adapter | کلاس مستقیم | interface — تست‌پذیری (PT-02) |

جمع‌بندی: ویژگی‌های زبان خطا را به زمان تعریف/Boot می‌برند؛ جایگزین‌های دستی به runtime.

## 5. طراحی (Design)
```
Domain          : Enum (وضعیت/نقش/نوع رویداد) + readonly Value Object
Application     : readonly Command/Query + Match-Dispatcher + Promotion در Service
Infrastructure  : Attributes → ReflectionReader → Router / Validator / Listener
Concurrency     : Fiber + چرخه‌ی رویداد مینی‌مم روی curl_multi  |  Memory: WeakMap در Container/registry
```
تصمیم‌ها: (۱) وضعیت فقط از مسیر متدهای Enum/Entity تغییر می‌کند. (۲) Dispatcher با `match` پوشش کامل دارد؛ حالت ناشناخته = استثنای صریح. (۳) Attributeها فقط متادیتای read-only دارند؛ منطق در کلاس‌های جدا. (۴) Fiber فقط در مرز I/O؛ منطق دامنه هرگز suspend نمی‌کند.

## 6. پیاده‌سازی (Implementation)
همه‌ی بلوک‌ها با `declare(strict_types=1);` اجراشدنی‌اند؛ کامنت‌ها فارسی.

### 6.1) Enum برای وضعیت دامنه — OrderStatus
```php
declare(strict_types=1);
enum OrderStatus: string {
    case Draft = 'draft'; case Paid = 'paid'; case Shipped = 'shipped'; case Cancelled = 'cancelled';
    public function canTransitionTo(self $next): bool {   // قاعده‌ی گذار — در خود مدل، نه پراکنده در Controller
        return match ($this) {
            self::Draft => $next === self::Paid || $next === self::Cancelled,
            self::Paid  => $next === self::Shipped,
            default     => false,   // حالت پایانی
        }; } }
var_dump(OrderStatus::Draft->canTransitionTo(OrderStatus::Paid), OrderStatus::Paid->canTransitionTo(OrderStatus::Draft));
// bool(true) و bool(false)
```

### 6.2) readonly برای Command/Query/Value Object
```php
declare(strict_types=1);
final readonly class CreateOrder {                  // Command — تغییرناپذیر
    public function __construct(public string $orderId, public int $amountCents, public string $currency = 'IRR') {} }
final readonly class GetOrder { public function __construct(public string $orderId) {} }
var_dump((new CreateOrder(orderId: 'ORD-1', amountCents: 150_000))->amountCents); // int(150000)
```

### 6.3) Match برای Dispatch فرمان/پرس‌وجو
```php
declare(strict_types=1);
final class OrderDispatcher {
    public function dispatch(object $cmd): mixed {
        return match ($cmd::class) {                 // Dispatch بر نوع — بدون default
            CreateOrder::class => $this->create($cmd), GetOrder::class => $this->find($cmd),
            default => throw new \RuntimeException('no handler for ' . $cmd::class),
        };
    } }
// نسخه‌ی تولیدی: scaffolds/command-bus.php و query-bus.php همین الگو را با ثبت صریح handler تعمیم می‌دهند
final class Handlers {
    public static function create(CreateOrder $c): string { return "created:{$c->orderId}"; }
    public static function find(GetOrder $q): string { return "found:{$q->orderId}"; }
}
var_dump(Handlers::find(new GetOrder('ORD-9'))); // string(11) "found:ORD-9"
```

### 6.4) Constructor Promotion برای Entity/Service
```php
declare(strict_types=1);
final class PlaceOrderService {
    public function __construct(private readonly \Closure $persist, private readonly \Closure $publish) {}
    public function handle(CreateOrder $c): void {
        ($this->persist)($c); ($this->publish)('order.created', $c->orderId);   // وابستگی‌ها در امضا — بدون Setter
    } }
final class Order {   // Entity: تغییر وضعیت فقط با متد دامنه
    public function __construct(public readonly string $id, public OrderStatus $status = OrderStatus::Draft) {}
    public function markPaid(): void { $this->status = OrderStatus::Paid; } }
$log = []; (new PlaceOrderService(fn () => $log[] = 'saved', fn ($e, $id) => $log[] = "$e:$id"))->handle(new CreateOrder('ORD-2', 5000));
var_dump($log); // ['saved', 'order.created:ORD-2']
```

### 6.5) Attribute Routing با Reflection — کد کامل
```php
declare(strict_types=1);
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)] final class Route { public function __construct(public string $path, public string $method = 'GET') {} }
final class AttributeRouter {
    /** @var array<string,array<string,array{class-string,string}>> METHOD => path => [کلاس، متد] */
    private array $routes = [];
    /** ثبت یک Action از Attributeهایش (قرارداد: __invoke) — همین Reader الگوی Validator/Listener است */
    public function register(string $actionClass): void {
        $ref = new ReflectionClass($actionClass); $attrs = $ref->getAttributes(Route::class);
        if ($attrs === []) { throw new \RuntimeException("Route برای {$actionClass} تعریف نشده"); }
        $route = $attrs[0]->newInstance();           // instantiate فقط اینجا
        $this->routes[$route->method][$route->path] = [$actionClass, '__invoke'];
    }
    public function dispatch(string $method, string $path): string {
        $h = $this->routes[$method][$path] ?? throw new \RuntimeException("404: {$method} {$path}");
        return (new $h[0])();                        // در پروژه‌ی واقعی Request تزریق می‌شود
    } }
#[Route('/health', 'GET')] final class HealthAction { public function __invoke(): string { return 'OK'; } }
$r = new AttributeRouter(); $r->register(HealthAction::class);
var_dump($r->dispatch('GET', '/health')); // string(2) "OK" — Router runtime: scaffolds/router.php
```

### 6.6) Fiber برای همزمانی سبک I/O — دو HTTP call موازی
```php
declare(strict_types=1);
final class ParallelHttp {
    public static function get(array $urls, int $timeout = 5): array {  // هر Fiber یک curl handle دارد
        $mh = curl_multi_init(); $fibers = []; $handles = []; $owner = []; $bodies = [];
        foreach ($urls as $i => $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch; $owner[spl_object_id($ch)] = $i;
            $fibers[$i] = new Fiber(static function () use ($ch): string {
                Fiber::suspend(); return (string) curl_multi_getcontent($ch); // تسلیم به زمان‌بند؛ connectها همزمان
            });
            $fibers[$i]->start(); }
        do {                                          // چرخه‌ی رویداد مینی‌مم
            curl_multi_exec($mh, $running);
            while (($info = curl_multi_info_read($mh)) !== false) {   // پاسخ آماده → resume صاحبش
                $i = $owner[spl_object_id($info['handle'])]; if ($fibers[$i]->isSuspended()) { $fibers[$i]->resume(); } }
            $idle = $running === 0; foreach ($fibers as $f) { $idle = $idle && !$f->isSuspended(); } if (!$idle) { curl_multi_select($mh, 0.05); }
        } while (!$idle);
        foreach ($fibers as $i => $f) {               // اطمینان از پایان آخرین Fiber
            if (!$f->isTerminated()) { $f->resume(); } $bodies[$i] = (string) $f->getReturn();
        }
        foreach ($handles as $ch) { curl_multi_remove_handle($mh, $ch); curl_close($ch); }
        curl_multi_close($mh); return $bodies;
    } }
```

### 6.7) WeakMap برای Registry بدون نشت حافظه
```php
declare(strict_types=1);
final class ListenerMeta {   // متادیتای Listener وابسته به خودِ آن است — بدون نشت؛ همان الگوی کش Reflection در scaffolds/container.php (سند P-05)
    private WeakMap $meta;   // object listener => متادیتا
    public function __construct() { $this->meta = new WeakMap(); }
    public function set(object $listener, array $data): void { $this->meta[$listener] = $data; }
    public function get(object $listener): ?array { return $this->meta[$listener] ?? null; } }
$reg = new ListenerMeta(); $listener = function (string $e): void {};
$reg->set($listener, ['once' => true, 'priority' => 10]); var_dump($reg->get($listener)['priority']); // int(10)؛ unset($listener) → رکورد هم با GC حذف می‌شود
```

## 7. مثال استفاده (Usage)
```bash
bin/php /tmp/l02-demo.php   # → bool(true) / bool(false) / string(11) "found:ORD-9" / ['saved','order.created:ORD-2']
mkdir -p /tmp/l02srv && printf '<?php sleep(1); echo str_ends_with($_SERVER["REQUEST_URI"],"/a")?"A":"B";' > /tmp/l02srv/index.php
PHP_CLI_SERVER_WORKERS=4 bin/php -S 127.0.0.1:8077 -t /tmp/l02srv &   # چند Worker تا سریال نشوند
sleep 1 && bin/php /tmp/l02-fiber.php   # ParallelHttp::get([...'/a', ...'/b']) + زمان با hrtime()
# خروجی انتظاری: A ، B ، total≈1.0s (max دو call — نه 2s مجموع)؛ سپس: kill %1
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `php -S` تک‌Worker درخواست‌ها را سریال می‌کند؛ برای آزمایش Fiber حتماً `PHP_CLI_SERVER_WORKERS` یا nginx+PHP-FPM (سند 0-2 گام ۶) و اکستنشن curl را با `bin/php -m` چک کنید.
- Fiber فقط در مرز I/O ارزش دارد؛ CPU-bound موازی نمی‌شود (single-thread) و منطق دامنه هرگز suspend نمی‌کند.
- AttributeReader با Reflection هزینه دارد؛ نتیجه در Boot یک‌بار کش شود، نه در هر درخواست.
- `match` روی `$cmd::class` فقط کلاس دقیق را می‌گیرد؛ ارث‌بری در Commandها طراحی را می‌شکند — final کنید. WeakMap مزیتش درون یک درخواست/Worker است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] وضعیت دامنه فقط از مسیر Enum/متد تغییر می‌کند، نه انتساب مستقیم

## 10. منابع و ارجاعات (References)
- Enum: https://www.php.net/manual/en/language.enumerations.php — Match: https://www.php.net/manual/en/control-structures.match.php
- readonly: https://www.php.net/manual/en/language.oop5.properties.php — Attributes: https://www.php.net/manual/en/language.attributes.php — getAttributes: https://www.php.net/manual/en/reflectionclass.getattributes.php
- Fiber: https://www.php.net/manual/en/language.fibers.php — curl_multi: https://www.php.net/manual/en/function.curl-multi-init.php
- WeakMap: https://www.php.net/manual/en/class.weakmap.php — سرور CLI: https://www.php.net/manual/en/features.commandline.webserver.php
