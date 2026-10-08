# PT-01 — کاتالوگ الگوهای طراحی در PHP خالص

## 1. هدف (Purpose)
این سند ۱۱ الگوی طراحی (Design Pattern) پرکاربرد را برای PHP 8.x خالص کاتالوگ می‌کند: هر الگو یک بلوک کد مستقل ۵-۱۵ خطی و یک ردیف در جدول «مسئله/سیگنال/دام» دارد. هدف، انتخاب آگاهانه است نه اعمال کورکورانه: برای هر الگو جایگزین ساده‌تر هم مستند می‌شود تا از مهندسی اضافی (Overengineering) جلوگیری شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 به‌صورت `bin/php`؛ هر بلوک §6 فایل مستقل و اجراشدنی است.
- scaffoldها: `container.php` (Registry واقعی)، `event-dispatcher.php` (Observer)، `query-builder.php` (Builder)، `repository.php` (Repository).
- خواندن L-01 (Enum/match) و PT-02 (الگوهای یکپارچه‌سازی).

## 3. مفهوم (Concept)
الگوی طراحی، راه‌حل نام‌دار برای مساله‌ای تکرارشونده در چیدمان کلاس‌ها و وابستگی‌هاست. در PHP 8.x بسیاری از الگوها سبک‌تر شده‌اند: Strategy با «final class + interface تکی»، Builder با Named Arguments و Constructor Promotion، Observer با scaffold رویداد و Specification با closureهای ترکیب‌پذیر — کاتالوگ ما فقط الگوهایی را برمی‌دارد که در معماری لایه‌ای بدون فریم‌ورک واقعاً تکرار می‌شوند.

دو معیار حاکم است: (۱) الگو باید مساله‌ای واقعی در کد فعلی حل کند — سیگنال استفاده در جدول §5؛ (۲) هزینه‌ی الگو (کلاس بیشتر، indirection) باید کمتر از پیچیدگی حذف‌شده باشد؛ در PHP خالص، ترجیح با ساده‌ترین راه‌حل صحیح است.

## 4. تحلیل گزینه‌ها (Trade-offs)
| الگو | جایگزین ساده‌تر | جایگزین چه وقت کافی است |
|---|---|---|
| Repository | QueryBuilder/SQL مستقیم | CRUD بدون قاعده‌ی دامنه و بدون تست واحد |
| Factory Method | `new` مستقیم | یک پیاده‌سازی که قرار نیست تغییر کند |
| Abstract Factory | آرایه‌ی config + if | محصولات لازم نیست باهم سازگار باشند |
| Strategy | match روی کد | راهبرد کم و پایدار، بدون state |
| Observer | فراخوانی مستقیم | فقط یک مصرف‌کننده |
| Decorator | کلاس دوم جدا | فقط یک ترکیب رفتاری لازم است |
| Adapter | تبدیل inline | فقط یک نقطه‌ی تماس با بیرون |
| Builder | Promotion + Named Args | پارامترهای < ۴، بدون گام اختیاری |
| Registry | متغیر global/static | هیچ‌وقت — global ممنوع (S-01) |
| Null Object | nullable + nullsafe `?->` | مصرف‌کننده‌ها کم و متمرکز |
| Specification | closure فیلتر | یک قاعده، بدون ترکیب‌پذیری |

## 5. طراحی (Design)
| الگو | مسئله | سیگنال استفاده | دام |
|---|---|---|---|
| Repository | دسترسی داده بدون فاش شدن PDO در دامنه | تست واحد که DB نمی‌خواهد | Repository جنریک همه‌کاره |
| Factory Method | تعیین نوع آبجکت توسط زیرکلاس | ساخت در چند نقطه با نوع وابسته | درخت ارث‌بری بیهوده |
| Abstract Factory | تولید خانواده‌ی سازگار | تعویض backend باهم (SQL/InMemory) | factoryهای رشدناپذیر |
| Strategy | الگوریتم قابل‌تعویض | تخفیف/امتیازدهی چندگانه | state مشترک مخفی |
| Observer | اطلاع‌رسانی به N مصرف‌کننده | رسید سفارش → ایمیل+لاگ | حلقه‌ی رویداد؛ ترتیب نامشخص |
| Decorator | افزودن رفتار بدون تغییر اصلی | لاگ/کش/متریک روی سرویس | زنجیره‌ی بلند غیرقابل‌دیباگ |
| Adapter | تطبیق قرارداد ما با API بیرونی | کلاینت legacy، SDK ثالث | Adapter همه‌کاره |
| Builder | ساخت شیء پیچیده گام‌به‌گام | کوئری با گزینه‌های اختیاری زیاد | builder stateful بی‌finalize |
| Registry | lookup مرکزی سرویس‌ها | سیم‌کشی Boot → مصرف در اعماق | lifecycle نامعلوم |
| Null Object | حذف چک‌های null پراکنده | نوتیفایر اختیاری در زنجیره | پنهان شدن «کاری نکردن» |
| Specification | قواعد دامنه ترکیب‌پذیر | فیلتر گزارش، سیاست دسترسی | spec با I/O مخفی |

## 6. پیاده‌سازی (Implementation)
هر بلوک فایل مستقل است و با `bin/php /tmp/pXX.php` اجرا می‌شود؛ `declare(strict_types=1)` ابتدای فایل.

### 6.1) Repository — زبان دامنه روی داده
```php
declare(strict_types=1);
final class UserRepository {                       // PDO در دامنه فاش نمی‌شود (سند C-15)
    public function __construct(private readonly \PDO $pdo) {}
    public function findActiveByEmail(string $email): ?array {
        $st = $this->pdo->prepare('SELECT id, name FROM users WHERE email = ? AND active = 1');
        $st->execute([$email]); return $st->fetch() ?: null;   // prepared statement — امن
    } }
```

### 6.2) Factory Method — تصمیم ساخت به زیرکلاس
```php
declare(strict_types=1);
abstract class Notifier {
    abstract protected function channel(): string; public function send(string $msg): string { return "[{$this->channel()}] {$msg}"; } }
final class SmsNotifier extends Notifier { protected function channel(): string { return 'SMS'; } }
echo (new SmsNotifier())->send('کد شما: 1234');             // [SMS] کد شما: 1234
```

### 6.3) Abstract Factory — خانواده‌ی سازگار
```php
declare(strict_types=1);
interface RepoFactory { public function users(): object; public function orders(): object; }
final class SqlRepoFactory implements RepoFactory {         // همه‌ی محصول‌ها باهم SQL و سازگار
    public function __construct(private readonly \PDO $pdo) {}
    public function users(): object { return new UserRepository($this->pdo); } public function orders(): object { return new OrderRepository($this->pdo); } }
// تعویض کل خانواده فقط با ثبت factory دیگر (InMemoryRepoFactory) در Boot/Container
```

### 6.4) Strategy — الگوریتم قابل‌تعویض
```php
declare(strict_types=1);
interface Discount { public function apply(int $cents): int; }
final class PercentDiscount implements Discount {
    public function __construct(private readonly int $percent) {}   // state صریح
    public function apply(int $cents): int { return intdiv($cents * (100 - $this->percent), 100); } }
var_dump((new PercentDiscount(20))->apply(5000));           // int(4000)
```

### 6.5) Observer — با scaffold رویداد
```php
declare(strict_types=1);
$events = new Pure\Core\EventDispatcher();                  // scaffold آماده (سند C-25)
$events->listen('order.paid', static function (array $p): void {
    echo "رسید سفارش {$p['id']} ارسال شد\n";
}, 10);
$events->dispatch('order.paid', ['id' => 'ORD-1']);         // ارسال رسید سفارش ORD-1 ارسال شد
```

### 6.6) Decorator — پوشاندن رفتار
```php
declare(strict_types=1);
interface PaymentGateway { public function charge(int $cents): string; }
final class RealGateway implements PaymentGateway { public function charge(int $cents): string { return "charged:{$cents}"; } }
final class LoggingGateway implements PaymentGateway {      // همان قرارداد؛ لاگ می‌افزاید
    public function __construct(private readonly PaymentGateway $inner) {}
    public function charge(int $cents): string { echo "[log] charge {$cents}\n"; return $this->inner->charge($cents); } }
echo (new LoggingGateway(new RealGateway()))->charge(1500);
```

### 6.7) Adapter — تطبیق قرارداد با سیستم بیرونی
```php
declare(strict_types=1);
interface Mailer { public function send(string $to, string $body): bool; }
final class LegacySmtpApi { public function transmit(string $recipient, string $payload): int { return 1; } } // سیستم بیرونی
final class SmtpAdapter implements Mailer {                 // قرارداد ما ↔ API قدیمی — نسخه‌ی کامل با ACL: PT-02
    public function __construct(private readonly LegacySmtpApi $api) {}
    public function send(string $to, string $body): bool { return $this->api->transmit($to, $body) === 1; } }
```

### 6.8) Builder — ساخت گام‌به‌گام
```php
declare(strict_types=1);
final class QueryBuilder {                                  // سبک‌سازی سند C-16
    private array $where = []; private int $limit = 50;
    public function where(string $col, mixed $v): self { $this->where[] = [$col, $v]; return $this; }
    public function limit(int $n): self { $this->limit = $n; return $this; }
    public function build(): array { return ['where' => $this->where, 'limit' => $this->limit]; } }
var_dump((new QueryBuilder())->where('active', 1)->limit(10)->build());
```

### 6.9) Registry — lookup مرکزی
```php
declare(strict_types=1);
final class ServiceRegistry {                               // آموزشی؛ production: Container (C-24)
    private array $items = [];
    public function set(string $id, object $svc): void { $this->items[$id] = $svc; }
    public function get(string $id): object { return $this->items[$id] ?? throw new \RuntimeException("{$id} ثبت نشده"); } }   // lookup O(1)
$reg = new ServiceRegistry(); $reg->set('mailer', new SmtpAdapter(new LegacySmtpApi()));
var_dump($reg->get('mailer')::class);                       // string(11) "SmtpAdapter"
```

### 6.10) Null Object — حذف چک‌های null
```php
declare(strict_types=1);
interface Notifier { public function send(string $msg): void; }
final class EmailNotifier implements Notifier { public function send(string $m): void { echo "email: {$m}\n"; } }
final class NullNotifier implements Notifier { public function send(string $m): void {} } // هیچ‌کاری امن
/** @var Notifier $n — هرگز null نیست؛ کلاینت بدون if($n) کار می‌کند */
foreach ([new EmailNotifier(), new NullNotifier()] as $n) { $n->send('سلام'); }
// خروجی: یک خط "email: سلام" — Null Object بی‌صدا و بی‌خطر
```

### 6.11) Specification — قاعده‌ی ترکیب‌پذیر
```php
declare(strict_types=1);
final class Specs {                                          // قواعد دامنه به‌صورت شیء
    public static function ageAtLeast(int $min): \Closure { return static fn (array $u): bool => ($u['age'] ?? 0) >= $min; }
    public static function all(\Closure ...$specs): \Closure {  // ترکیب AND
        return static function (array $u) use ($specs): bool { foreach ($specs as $s) { if (!$s($u)) { return false; } } return true; }; } }
$eligible = Specs::all(Specs::ageAtLeast(18), static fn (array $u): bool => ($u['active'] ?? false) === true);
var_dump($eligible(['age' => 20, 'active' => true]));        // bool(true)
```

## 7. مثال استفاده (Usage)
```bash
bin/php /tmp/p65-observer.php     # §6.5 → رسید سفارش ORD-1 ارسال شد
bin/php /tmp/p66-decorator.php    # §6.6 → [log] charge 1500 و charged:1500
bin/php /tmp/p610-null.php        # §6.10 → email: سلام
bin/php /tmp/p611-spec.php        # §6.11 → bool(true)
```
جریان end-to-end: Container (§6.9 production) در Boot سرویس‌ها را ثبت می‌کند → Controller با interfaceها (§6.7) کار می‌کند → رویدادهای دامنه با Observer (§6.5) پخش می‌شوند → Repository (§6.1) داده را hydrate می‌کند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- الگو بدون مسئله = هزینه‌ی خالص؛ فقط با سیگنال جدول §5 وارد شوید و جایگزین §4 را رد کنید.
- Observer با ترتیب اجرا و حلقه‌ی رویداد حساس است؛ scaffold گارد عمق دارد (`MAX_DEPTH = 8`).
- Decorator زنجیره‌ای دیباگ را سخت می‌کند؛ بیش از دو لایه → بازطراحی.
- Registry آموزشی lifecycle ندارد؛ در پروژه فقط `Pure\Core\Container` به‌کار برود و namespaceهای سند PS-02 الزامی است.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هر الگو فقط با سیگنال جدول §5 و پس از رد جایگزین §4 انتخاب می‌شود

## 10. منابع و ارجاعات (References)
- کلاس‌ها و آبجکت‌ها: https://www.php.net/manual/en/language.oop5.php
- interfaceها: https://www.php.net/manual/en/language.oop5.interfaces.php — abstract: https://www.php.net/manual/en/language.oop5.abstract.php
- Closureها: https://www.php.net/manual/en/class.closure.php — Anonymous classes: https://www.php.net/manual/en/language.oop5.anonymous.php
- Throwable و استثناها: https://www.php.net/manual/en/class.throwable.php
