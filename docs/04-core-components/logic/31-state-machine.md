# C-31 — State Machine سبک

## 1. هدف (Purpose)
این سند منطق ماشین وضعیت سبک را مستند می‌کند: تعریف وضعیت‌ها و گذارها با Enum، Guard برای شرط‌گذاری گذار، Action پس از گذار، و ممنوعیت گذار نامعتبر با استثنای صریح. پیاده‌سازی مرجع `Pure\State\StateMachine` در `scaffolds/state-machine.php` است (هسته با string کار می‌کند) و یک لایه‌ی Enum-محور روی آن می‌سازیم. هدف: چرخه‌ی وضعیتِ سفارش یا سند، فقط از مسیرهای تعریف‌شده جلو برود — نه با UPDATE آزاد در DB.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 با `bin/php` (BackedEnum از PHP 8.1).
- کپی `scaffolds/state-machine.php` در `src/Pure/State/StateMachine.php`.
- الگوی enum در `examples/snippets/enum-state.php`؛ ذخیره‌ی وضعیت در DB با `scaffolds/repository.php` (سند C-11).

## 3. مفهوم (Concept)
ماشین وضعیت دو موجودیت دارد: State (وضعیت فعلی سیستم) و Transition (رویداد → وضعیت مقصد از یک وضعیت مبدا). در مدل ما transitions یک map است: `fromState => [event => toState]`. هسته‌ی scaffold با رشته کار می‌کند (سادگی و مقایسه‌ی سریع در DB)، اما لایه‌ی Enum دو مزیت می‌دهد: (۱) مجموعه‌ی وضعیت‌ها در نوعِ زبان بسته است — no-op و مقدار نامعتبر، runtime ساخته نمی‌شود؛ (۲) متادیتا (برچسب فارسی، رنگ، انتقال به‌چه‌وضعیت‌ها) را روی خود case نگه می‌دارد.

Guard تابعی با امضای `fn(from, event, to): bool` است و `false` یعنی ردِ گذار با استثنای `guard rejected transition`؛ مثلاً «گذار به paid فقط اگر amount پرداخت‌شده == کل فاکتور». Action با امضای `fn(from, to, event): void` پس از تغییر وضعیت اجرا می‌شود و جای درستِ dispatch رویداد دامنه (سند C-25) است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه‌ی مدیریت وضعیت | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| رشته‌ی آزاد + UPDATE در handler | سریع‌ترین نوشتن | وضعیت‌های تایپی/غیرمجاز؛ بدون history | رد |
| Enum + StateMachine هسته‌ی string | type-safe در مرزهای کد؛ ساده در DB | نگاشت enum↔string باید یک‌جا باشد | انتخاب پیش‌فرض |
| StateMachine با enum به‌عنوان state واقعی | تمیزترین امضا | هسته‌ی scaffold را بازنویسی می‌کند | لایه‌ی نازک پیشنهادی §6 |
| کتابخانه‌ی FSM خارجی | گراف، history، async | وابستگی خارجی (نقض ADR-0001) | رد شده |

مقایسه با جایگزین: جدول وضعیت در DB با CHECK constraint فقط «وضعیت نامعتبر» را می‌گیرد، نه «گذار نامعتبر» (pending→paid از روی shipped هم CHECK را رد می‌کند ولی ما نمی‌خواهیم حذف رکورد، بلکه ردِ مسیر را بخواهیم). FSM این منطق را در کد، قابل‌تست و بدون فراخوانی DB دارد.

## 5. طراحی (Design)
```
OrderStatus (BackedEnum: string)
├─ Pending, Paid, Shipped, Delivered, Cancelled
OrderFsm (لایه Enum روی StateMachine)
├─ map() → ['pending' => ['pay' => 'paid', 'cancel' => 'cancelled'], ...]
├─ can(OrderStatus, Event) → bool   |  apply(...) → OrderStatus
StateMachine (هسته)
├─ can(event): isset(transitions[current][event])
├─ apply(event, guard?, action?): !can → RuntimeException | guard=false → RuntimeException
│   ├ـ state = to  ← گذار اتمی؛ پس از آن action اجرا می‌شود
│   └ـ action($from, $to, $event) → جای dispatch رویداد دامنه
└ـ reset(): بازگشت به initial
```
تصمیم‌ها: (۱) state در DB به‌صورت رشته‌ی `->value` ذخیره می‌شود تا SQL/JOIN ساده بماند؛ تبدیل فقط در مرز hydrate. (۲) گذار نامعتبر هرگز «ساکت» رد نمی‌شود — RuntimeException است، تا مسیر کدِ خراب لو برود. (۳) Guard را فقط برای منطق حاکم بر گذار می‌گذاریم، نه برای side-effect؛ side-effectها در action یا event هستند. (۴) چرخه‌ی رویه‌ایِ وضعیت در یک کلاس (FsmFactory) متمرکز است — هیچ handler دیگری map را تکرار نمی‌کند.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace App\Order;

use Pure\State\StateMachine;

/** وضعیت‌های سفارش — BackedEnum: مقدار همان چیزی است که در DB می‌ماند */
enum OrderStatus: string
{
    case Pending   = 'pending';
    case Paid      = 'paid';
    case Shipped   = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
}

final class OrderFsm
{
    private StateMachine $sm;

    public function __construct(OrderStatus $initial = OrderStatus::Pending)
    {
        // نگاشت گذارها — تنها منبع حقیقت چرخه‌ی سفارش
        $map = [
            'pending'   => ['pay' => 'paid', 'cancel' => 'cancelled'],
            'paid'      => ['ship' => 'shipped', 'cancel' => 'cancelled'],
            'shipped'   => ['deliver' => 'delivered'],
            'delivered' => [],
            'cancelled' => [],
        ];
        $this->sm = new StateMachine($initial->value, $map);
    }

    public function current(): OrderStatus
    { return OrderStatus::from($this->sm->current()); }

    public function can(string $event): bool { return $this->sm->can($event); }

    /** گذار با Guard و Action اختیاری — خروجی همیشه یک case معتبر */
    public function apply(string $event, ?callable $guard = null, ?callable $action = null): OrderStatus
    { return OrderStatus::from($this->sm->apply($event, $guard, $action)); }
}

// مصرف در handler پرداخت — Guard واقعی:
// $fsm->apply('pay',
//     guard:  fn (string $f, string $e, string $t): bool => $paidTotal >= $orderTotal,
//     action: fn (string $f, string $t, string $e): void =>
//         $dispatcher->dispatch(new OrderPaid($orderId, $t))); // رویداد دامنه (C-25)
// ذخیره در DB با Prepared Statement:
// $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$fsm->current()->value, $id]);
```

## 7. مثال استفاده (Usage)
```bash
# فایل: examples/c31-state-machine-demo.php
bin/php examples/c31-state-machine-demo.php
```
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';
use App\Order\OrderFsm;
use App\Order\OrderStatus;
$fsm = new OrderFsm();                       // pending
var_dump($fsm->can('pay'), $fsm->can('ship')); // true, false
echo $fsm->apply('pay')->value, PHP_EOL;     // paid
echo $fsm->apply('ship')->value, PHP_EOL;    // shipped
try { $fsm->apply('pay'); } catch (\RuntimeException $e) { echo $e->getMessage(), PHP_EOL; }
var_dump($fsm->current() === OrderStatus::Shipped);
```
خروجی انتظاری:
```
bool(true)
bool(false)
paid
shipped
transition not allowed: pay from shipped
bool(true)
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- StateMachine نمونه‌ی حافظه‌ای است؛ برای مدلِ «وضعیت چند موجودیت»، FSM باید از رکورد hydrate و بعد از گذار persist شود — بدون persist، گذار فقط در RAM بود.
- Concurrency دو درخواست هم‌زمان روی یک سفارش با FSM خام حل نمی‌شود؛ شرط رقابتی را با UPDATE شرطی (`WHERE status = ?`) یا قفل (سند C-15) ببندید.
- هسته گذارهای ساده (event→state) دارد؛ گذار شرطی چندشاخه (یک event به چند مقصد) باید با guardهای جدا یا eventهای نام‌دار مدل شود.
- reset() به وضعیت آغازین برمی‌گردد؛ برای undo واقعی در دامنه‌ی مالی، از Event Store (سند C-14) استفاده کنید، نه reset.
- تاریخ گذارها ثبت نمی‌شود؛ اگر audit لازم است، در action یک ردیف history بنویسید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x (BackedEnum، named arguments، first-class callable)
- [ ] اجراشدنی با bin/php
- [ ] امن (ذخیره‌ی وضعیت با Prepared Statement؛ بدون eval/exec)
- [ ] اختصاصی: مجموعه‌ی وضعیت‌ها با Enum بسته است و مقدار بیرون از enum ساخته نمی‌شود
- [ ] اختصاصی: گذار نامعتبر و ردِ Guard هر دو استثنای صریح می‌دهند، نه سکوت

## 10. منابع و ارجاعات (References)
- پیاده‌سازی مرجع: `scaffolds/state-machine.php` — `Pure\State\StateMachine`
- الگوی Enum: `examples/snippets/enum-state.php`
- php.net: https://www.php.net/manual/en/language.enumerations.php
- php.net: https://www.php.net/manual/en/class.runtimeexception.php
- اسناد مرتبط: C-25 (Event)، C-26 (Command)، C-32 (Workflow)، C-11 (Repository)، C-15 (Mutex)
