# L-01 — کاتالوگ ویژگی‌های PHP 8.0 تا 8.4

## 1. هدف (Purpose)
این سند ۱۲ ویژگی کلیدی PHP 8.0 تا 8.4 را که ستون فقرات «معماری PHP خالص» این مخزن هستند کاتالوگ می‌کند: نسخه‌ی معرفی، یک بلوک کد مستقل، و نکته/دام کاربردی هر ویژگی. سندهای دیگر (L-02، L-03 و scaffoldها) به همین تعریف‌ها ارجاع می‌دهند. خط پایه‌ی اجرا `bin/php` با PHP ≥ 8.2 است و کدهای 8.4 با گارد `PHP_VERSION_ID` مشخص می‌شوند.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.2+ به‌صورت `bin/php` (نصب: سند 0-2)؛ برای بخش 8.4 یک باینری 8.4.x.
- خواندن `SKILL.md` §Rules (الزام `declare(strict_types=1)`) و `scaffolds/container.php` (نمونه‌ی WeakMap).
- هر بلوک §6 فایل مستقل است: `bin/php /tmp/sXX.php`.

## 3. مفهوم (Concept)
PHP 8.x زبان را به سمت سبک «اعلامی» (Declarative) برد: Enum و readonly ناوردایها (Invariants) را در سطح زبان اجرا می‌کنند، Match تصمیم‌ها را strict و جامع می‌کند و Attributes متادیتا را کنار کد نگه می‌دارند تا Reflection جای پیکربندی بیرونی را بگیرد. دو ویژگی 8.4 — Property Hooks و Asymmetric Visibility — منطق خواندن/نوشتن property را در خود property منتقل می‌کنند.

در معماری بدون فریم‌ورک این ویژگی‌ها جایگزین ابزارهای خارجی می‌شوند؛ پس شناخت مرز هر یک ضروری است: Fiber همزمانی واقعی نمی‌سازد، WeakMap کش دائمی نیست و کد 8.4 بدون فایل جدا روی 8.2 حتی parse نمی‌شود. سند L-02 این ویژگی‌ها را به تصمیم‌های معماری نگاشت می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| ویژگی | نسخه | جایگزین قدیمی | چرا ویژگی بهتر است | دام اصلی |
|---|---|---|---|---|
| Match | 8.0 | switch/if | strict با `===`، عبارت است | عدم پوشش = UnhandledMatchError |
| Constructor Promotion | 8.0 | assign دستی در `__construct` | حذف boilerplate؛ سازگار readonly | منطق سنگین در constructor |
| Named Arguments | 8.0 | آرگومان ترتیبی | خودمستند؛ پرش از پارامتر اختیاری | تغییر نام = breaking |
| Nullsafe `?->` | 8.0 | چک‌های دستی null | زنجیره‌ی خواندن ایمن | فقط خواندن؛ assignment ندارد |
| Attributes | 8.0 | docblock parsing | کلاس واقعی؛ Reflection؛ lazy | Reader خودمان لازم است |
| Readonly Properties | 8.1 | private + getter | یک‌بار-نوشتن در سطح زبان | نوشتن بعدی = Error |
| Enum | 8.1 | ثابت کلاس | تایپ‌دار + متد + جامعیت در match | hydrate از DB دستی (C-18) |
| Fibers | 8.1 | curl_multi خام | suspend/resume سبک بین I/O | I/O بلاکینگ = سریال |
| readonly Class | 8.2 | final + props تک‌تک | DTO کامل با یک کلمه | props باید typed باشند |
| DNF Types | 8.2 | union ساده | ترکیب interfaceها `(A&B)|C` | scalar در `&` مجاز نیست |
| WeakMap/WeakReference | 8.0 | SplObjectStorage | حذف خودکار با GC — بدون نشت | کلید فقط object |
| Property Hooks | 8.4 | جفت getter/setter | validation/derived در لحظه‌ی دسترسی | نیاز 8.4؛ تداخل readonly |
| Asymmetric Visibility | 8.4 | public getter/private setter | یک خط: `public private(set)` | با readonly جمع نمی‌شود |

جمع‌بندی: در پروژه‌ی وابسته به Composer این کارها با ابزار خارجی انجام می‌شود؛ اینجا زبان مسئولیت را می‌پذیرد — کم‌وابستگی، اما دقت در جزئیات با ماست.

## 5. طراحی (Design)
```
Value Object / DTO :  readonly class + Constructor Promotion + Named Arguments
کنترل جریان        :  match (Dispatch جامع) + Enum (وضعیت/نقش/نوع رویداد)
فراداده            :  Attributes → Reflection → Router/Validator/Listener
همزمانی سبک        :  Fiber + I/O غیربلاکینگ (curl_multi)
حافظه              :  WeakMap در Container/Event Registry (سند L-02 §6.7)
گارد نسخه          :  فایل جداگانه‌ی 8.4 + require مشروط با PHP_VERSION_ID >= 80400 (سند L-03)
```
تصمیم‌ها: (۱) هر بلوک مستقل با `declare(strict_types=1);` اجرا می‌شود. (۲) کد 8.4 همیشه با گارد `PHP_VERSION_ID >= 80400` نشان داده می‌شود؛ چون خطا parse-time است، سازگاری واقعی با 8.2 فقط با فایل جدا + require مشروط است (سند L-03 §6). (۳) scaffoldها فقط ویژگی‌های درون خط پایه‌ی 8.2 را بی‌گارد استفاده می‌کنند.

## 6. پیاده‌سازی (Implementation)
هر بلوک مستقل است: `bin/php /tmp/sXX.php`.

### 6.1) Match — PHP 8.0
```php
declare(strict_types=1);
$code = 'paid';
echo match ($code) { 'new' => 'جدید', 'paid' => 'پرداخت‌شده', default => 'نامشخص' }; // مقایسه ===
```
نکته: `match` عبارت است و مقدار برمی‌گرداند؛ بدون `default`، حالت پوشش‌نیافته = `UnhandledMatchError` — همین جامعیت برای Dispatch معماری مطلوب است (L-02 §6.3).

### 6.2) Enum — PHP 8.1
```php
declare(strict_types=1);
enum OrderStatus: string { case New = 'new'; case Paid = 'paid'; case Shipped = 'shipped';
    public function isOpen(): bool { return $this === self::New || $this === self::Paid; } }
var_dump(OrderStatus::from('paid')->isOpen()); // bool(true)
```
دام: `from()` با مقدار نامعتبر استثنا می‌دهد؛ خواندن از DB با `tryFrom()` و hydrate دستی در `scaffolds/repository.php`.

### 6.3) Constructor Promotion — PHP 8.0
```php
declare(strict_types=1);
final class Point { public function __construct(private readonly float $x, public readonly float $y = 0.0) {} }
var_dump((new Point(1.0))->y); // float(0)
```
نکته: پارامتر promoted هم‌زمان property است؛ هیچ assign پنهان باقی نمی‌ماند و readonly مستقیم می‌نشیند.

### 6.4) Named Arguments — PHP 8.0
```php
declare(strict_types=1);
final class Retry { public function run(callable $fn, int $times = 3, float $delay = 0.2): mixed { return $fn(); } }
var_dump((new Retry())->run(fn () => 'ok', delay: 1.5)); // پارامتر times رد شد
```
دام: تغییر نام پارامتر عمومی، همه‌ی صدا زننده‌ها را می‌شکند؛ در مرز بیرونی محتاط باشید.

### 6.5) Nullsafe Operator — PHP 8.0
```php
declare(strict_types=1);
final class Address { public function __construct(public readonly ?string $city = null) {} }
final class User { public function __construct(public readonly ?Address $address = null) {} }
var_dump((new User())?->address?->city); // NULL — کل زنجیره کوتاه می‌شود، نه فقط حلقه‌ی فعلی
```
دام: `$a?->x = 1` نامعتبر است؛ nullsafe فقط برای خواندن و فراخوانی متد.

### 6.6) Readonly Properties (8.1) / readonly Class (8.2)
```php
declare(strict_types=1);
final readonly class Money { public function __construct(public int $cents, public string $currency) {} }
$m = new Money(1000, 'IRR');   // هر نوشتن بعدی روی $m->cents = Error؛ اصلاح فقط با clone...with (8.3+)
```
نکته: همین ترکیب، Command/Query/Value Object می‌سازد (L-02 §6.2)؛ در 8.2 همه‌ی properties باید typed باشند.

### 6.7) Attributes — PHP 8.0
```php
declare(strict_types=1);
#[\Attribute(\Attribute::TARGET_CLASS)] final class Route { public function __construct(public string $path, public string $method = 'GET') {} }
#[Route('/health')] final class HealthAction {}
var_dump((new ReflectionClass(HealthAction::class))->getAttributes(Route::class)[0]->newInstance()->path); // "/health"
```
نکته: تا `newInstance()`، Attribute هزینه‌ی اجرا ندارد — متادیتای ارزان برای Router/Validator (L-02 §6.5).

### 6.8) Fibers — PHP 8.1
```php
declare(strict_types=1);
$f = new Fiber(fn (): string => 'after-' . Fiber::suspend('paused'));
var_dump($f->start());       // string(6) "paused" — کنترل به بیرون برگشت
var_dump($f->resume('go'));  // string(8) "after-go"
```
دام: Fiber همزمانی نمی‌سازد؛ I/O بلاکینگ بدون suspend = اجرای سریال. نمونه‌ی واقعی: L-02 §6.6.

### 6.9) Property Hooks — PHP 8.4
```php
declare(strict_types=1);
if (PHP_VERSION_ID >= 80400) {   // گارد نسخه
    final class Price { public int $cents { set => max(0, $value); } }   // validation در لحظه‌ی نوشتن
    $p = new Price(); $p->cents = -5; var_dump($p->cents); // int(0)
}
```
هشدار: گارد درون‌فایلی از خطای parse جلوگیری نمی‌کند؛ برای اجرای واقعی روی 8.2 فایل جدا + require مشروط لازم است (L-03 §6). مثال کامل Money در همان سند.

### 6.10) Asymmetric Visibility — PHP 8.4
```php
declare(strict_types=1);
if (PHP_VERSION_ID >= 80400) {   // گارد نسخه
    final class Token { public function __construct(public private(set) string $value) {} } // خواندن عمومی، نوشتن خصوصی
    var_dump((new Token('secret'))->value); // string(6) "secret"
}
```
دام: `private(set)` با readonly جمع نمی‌شود؛ ملاک انتخاب در L-03 §5.

### 6.11) DNF Types — PHP 8.2
```php
declare(strict_types=1);
function caption((Countable&Stringable)|null $bag): string { return $bag === null ? 'بدون سبد' : 'سبد با ' . count($bag) . ' قلم'; }
final class Basket implements Countable, Stringable { private array $items = ['a'];
    public function count(): int { return count($this->items); } public function __toString(): string { return 'Basket'; } }
var_dump(caption(new Basket()), caption(null)); // "سبد با 1 قلم" و "بدون سبد"
```
نکته: فقط class/interface در `&` ترکیب می‌شوند؛ scalar در انجمن (Intersection) مجاز نیست.

### 6.12) WeakMap / WeakReference — PHP 8.0
```php
declare(strict_types=1);
$cache = new WeakMap(); $obj = new stdClass();
$cache[$obj] = ['ctx' => 'request'];
unset($obj); var_dump(count($cache)); // int(0) — کلید و مقدار با نابودی شیء حذف شدند
```
نکته: برای کش Reflection در Container و registry رویدادها عالی است؛ lifecycle صاحب داده را نمی‌شکند (L-02 §6.7).

## 7. مثال استفاده (Usage)
```bash
bin/php /tmp/s62.php    # Enum → bool(true)
bin/php /tmp/s68.php    # Fiber → string(6) "paused" و string(8) "after-go"
bin/php /tmp/s69.php    # روی باینری 8.4 → int(0) | روی 8.2 → Syntax error (§6.9)
bin/php /tmp/s611.php   # DNF → "سبد با 1 قلم" و "بدون سبد"
bin/php -r 'echo PHP_VERSION_ID, PHP_EOL;'   # مثلاً 80412 — مبنای گارد همین عدد است
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Property Hooks و Asymmetric Visibility فقط 8.4+؛ روی 8.2 خطای Syntax در parse-time می‌دهند، حتی داخل `if` — راه‌حل: فایل جدا + require مشروط (L-03 §6).
- Fiber بدون چرخه‌ی رویداد non-blocking ارزش عملی ندارد؛ I/O بلاکینگ = اجرای سریال.
- WeakMap کلید object می‌گیرد و serialize نمی‌شود؛ مزیتش در دامنه‌ی یک درخواست/Worker است نه کش دائمی.
- hydrate خودکار Enum از DB وجود ندارد؛ پارسر دستی در `scaffolds/repository.php` (C-18).
- `match` مقدار برگشتی اجباری دارد؛ برای افکت جانبی از `default => null` یا switch استفاده کنید.
- readonly در serialize و clone با احتیاط: اصلاح فقط با `clone ... with [...]` در PHP 8.3+.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] کدهای 8.4 با گارد `PHP_VERSION_ID >= 80400` مشخص شده‌اند

## 10. منابع و ارجاعات (References)
- Match: https://www.php.net/manual/en/control-structures.match.php — Enum: https://www.php.net/manual/en/language.enumerations.php
- Constructor Promotion: https://www.php.net/manual/en/language.oop5.decon.php — Named Arguments: https://www.php.net/manual/en/functions.arguments.php
- Nullsafe: https://www.php.net/manual/en/language.oop5.basic.php — Attributes: https://www.php.net/manual/en/language.attributes.php
- Fibers: https://www.php.net/manual/en/language.fibers.php — Properties/readonly: https://www.php.net/manual/en/language.oop5.properties.php
- Property Hooks: https://www.php.net/manual/en/language.oop5.property-hooks.php — Asymmetric Visibility: https://www.php.net/manual/en/language.oop5.asymmetric-visibility.php
- DNF Types: https://www.php.net/manual/en/migration82.new-features.php
- WeakMap: https://www.php.net/manual/en/class.weakmap.php — WeakReference: https://www.php.net/manual/en/class.weakreference.php
