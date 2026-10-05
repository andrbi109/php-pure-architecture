# C-30 — Serializer سبک

## 1. هدف (Purpose)
این سند یک Serializer سبک برای تبدیل Entity به آرایه و JSON را مستند می‌کند: مدیریت `DateTimeImmutable` به ISO8601، `Enum` به مقدار (value)، فیلدهای Null، فیلدهای Hidden و Groupها. چون این کامپوننت scaffold اختصاصی ندارد، پیاده‌سازی کامل همین‌جا ارائه می‌شود؛ الگوی Entity از `scaffolds/repository.php` گرفته شده است. هدف: خروجی JSON پایدار و قراردادی برای API — نه JSON پیش‌فرض PHP که تاریخ و Enum را با ریخته‌گری خام سریالایز می‌کند.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 با `bin/php` (enum، readonly، `JsonSerializable`).
- الگوی Entity در `scaffolds/repository.php` و hydration در `scaffolds/hydrator.php`؛ خواندن ADR-0001 (بدون وابستگی).

## 3. مفهوم (Concept)
`json_encode` خام سه مشکل دارد: (۱) `DateTimeImmutable` فقط با `DateTimeInterface::ISO8601` کنترل‌شده قابل تبدیل است وگرنه یا exception می‌دهد یا آبجکت ناقص خروجی می‌شود؛ (۲) Enum با `json_encode` به مقدارِ case (برای UnitEnum نام و برای BackedEnum مقدار) تبدیل می‌شود ولی نتیجه پایدار مستند نیست؛ (۳) همه‌ی propertyها — حتی رمز/hash و فیلدهای داخلی — خروجی می‌روند، و `private`ها کلاً حذف می‌شوند که رفتاری غیرقراردادی است.

Serializer ما یک قرارداد صریح می‌سازد: Entity یک متد mapping یا Serializer با فهرست فیلد دارد؛ هر فیلد می‌تواند `hidden` یا در `group` باشد (`list`, `detail`, `public`); تاریخ همیشه ISO8601 (`ATOM`) می‌شود؛ Enum با `->value` (Backed) یا `->name` (Unit)؛ Null بر اساس پرچم `omitNull` حذف یا نگه داشته می‌شود. کلاس‌های Entity با پیاده‌سازی `JsonSerializable` می‌توانند مستقیماً به `json_encode` سپرده شوند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه‌ی سریالایز | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| `json_encode($entity)` خام | صفر کد | فاش شدن فیلد حساس؛ تاریخ ناپایدار؛ رفتار private نامعلوم | رد برای API |
| متد `toArray()` دستی در هر Entity | کنترل کامل | تکرار الگوی تاریخ/Enum در همه‌جا | مکمل برای Entityهای کوچک |
| Serializer مشترک + مپ فیلد | یک قاعده برای همه؛ hidden/group | یک کامپوننت بیشتر | انتخاب پیش‌فرض |
| JMS/Serializer خارجی | annotationها، nested کامل | وابستگی خارجی (نقض ADR-0001) | رد شده |

مقایسه با جایگزین: reflection-based کامل مثل JMS با metadata کار می‌کند و پیکربندی annotation لازم دارد؛ ما قرارداد فیلد را صریح در کد Entity نگه می‌داریم — قابل خواندن، بدون کش metadata و بدون جادو.

## 5. طراحی (Design)
```
Serializer::toArray($entity, group: 'list', omitNull: true)
├─ برای هر فیلد تعریف‌شده در $fields (name => [groups, hidden])
├─ مقدار: property عمومی/accessible از آبجکت
├─ normalize(value):
│   ├─ DateTimeImmutable/Interface → ->format(DATE_ATOM)     (ISO8601)
│   ├ـ BackedEnum → ->value        |  UnitEnum → ->name
│   ├ـ null → با omitNull حذف
│   └ـ array/nested → بازگشتی normalize
└ـ toJson(): json_encode($arr, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)
Entity با JsonSerializable → toArray همین Serializer را صدا می‌زند
```
تصمیم‌ها: (۱) فهرست فیلد صریح است، نه reflection بر همه‌ی propertyها — چیزی که نیامده، خروجی نمی‌رود (allow-list امنیتی، برخلاف deny-list). (۲) `hidden` فیلد را حتی در groupهای دیگر هم حذف می‌کند. (۳) خروجی JSON با `JSON_THROW_ON_ERROR` است تا خطای سریالایز بی‌صدا گم نشود؛ و UTF-8 unescaped حفظ شود. (۴) type-sensitive: فقط انواع شناخته‌شده normalize می‌شوند؛ بقیه همان‌طور پاس می‌شوند.

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);

namespace App\Support;

final class Serializer
{
    /** تعریف فیلد: name => ['groups' => [...], 'hidden' => bool] */
    public function __construct(
        private readonly array $fields,
        private readonly array $getters = [], // name => callable($entity): mixed
    ) {}

    /** @param list<string> $groups گروه‌های فعال (list/detail/public) */
    public function toArray(object $entity, array $groups = ['detail'], bool $omitNull = true): array
    {
        $out = [];
        foreach ($this->fields as $name => $def) {
            if (!empty($def['hidden'])) { continue; }             // فیلد مخفی: هیچ‌گروه
            if (array_intersect($def['groups'] ?? [], $groups) === []) { continue; }
            $value = isset($this->getters[$name])
                ? ($this->getters[$name])($entity)
                : $entity->{$name} ?? null;
            $value = self::normalize($value, $groups, $omitNull);
            if ($value === null && $omitNull) { continue; }
            $out[$name] = $value;
        }
        return $out;
    }

    public function toJson(object $entity, array $groups = ['detail'], bool $omitNull = true): string
    {
        return json_encode($this->toArray($entity, $groups, $omitNull),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** نرمال‌سازی مقادیر به قرارداد JSON — بازگشتی */
    private static function normalize(mixed $v, array $groups, bool $omitNull): mixed
    {
        if ($v instanceof \DateTimeInterface) { return $v->format(DATE_ATOM); } // ISO8601
        if ($v instanceof \BackedEnum) { return $v->value; }                    // Enum → مقدار
        if ($v instanceof \UnitEnum) { return $v->name; }
        if (is_array($v)) { return array_map(fn ($x) => self::normalize($x, $groups, $omitNull), $v); }
        if (is_object($v) && method_exists($v, 'id')) { return self::normalize($v->id, $groups, $omitNull); }
        return $v; // null/scalar پاس می‌شود؛ omitNull در سطح فراخوان اعمال می‌شود
    }
}
```
مصرف در Entity (الگوی `scaffolds/repository.php`):
```php
final class User { public readonly string $passwordHash; /* حساس */ }
$user->toSerializer(): // فیلد passwordHash در فهرست فیلد اصلاً نیست = allow-list
```

## 7. مثال استفاده (Usage)
```bash
# فایل: examples/c30-serializer-demo.php
bin/php examples/c30-serializer-demo.php
```
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';
use App\Support\Serializer;
enum Plan: string { case Free = 'free'; case Pro = 'pro'; }
final class User {
    public string $passwordHash = 'demo-hash'; // حساس — در مپ hidden است
    public function __construct(
        public readonly int $id = 1,
        public readonly string $email = 'ali@example.com',
        public readonly ?string $phone = null,
        public readonly Plan $plan = Plan::Pro,
        public readonly \DateTimeImmutable $createdAt = new \DateTimeImmutable('2025-01-01T10:00:00+00:00'),
    ) {}
}
$s = new Serializer([
    'id'    => ['groups' => ['list', 'detail']],
    'email' => ['groups' => ['list', 'detail']],
    'phone' => ['groups' => ['detail']],
    'plan'  => ['groups' => ['list', 'detail']],
    'createdAt' => ['groups' => ['detail']],
    'passwordHash' => ['hidden' => true],
]);
echo $s->toJson(new User(), ['list']), PHP_EOL;   // بدون phone/createdAt
echo $s->toJson(new User(), ['detail']), PHP_EOL; // با createdAt؛ phone حذف (omitNull)
```
خروجی انتظاری:
```
{"id":1,"email":"ali@example.com","plan":"pro"}
{"id":1,"email":"ali@example.com","plan":"pro","createdAt":"2025-01-01T10:00:00+00:00"}
```
مقایسه با `json_encode(new User())` خام: حالت خام propertyهای public را می‌گیرد، `passwordHash` را هم فاش می‌کند و `phone:null` را نگه می‌دارد — همین دو تفاوت، دلیل وجود این کامپوننت است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Serializer خودش propertyهای private را نمی‌خواند؛ فیلد خصوصی باید با getter تعریف شود (`$getters`).
- قرارداد فیلد در هر Entity تکرار می‌شود؛ برای ده‌ها Entity یک Factory مشترک برای مپ‌های تکراری بسازید.
- `DateTimeInterface` فرمت ثابت DATE_ATOM دارد؛ برای فرمت دیگر، getter اختصاصی تعریف کنید.
- Nested object ها فقط با `id()` یا getter حل می‌شوند؛ graphهای عمیق نیازمند DTO projection هستند (سند C-27).
- خروجی JSON برای API است؛ در HTML باید با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` درج شود تا XSS نشود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x (enum، readonly، JsonSerializable، JSON_THROW_ON_ERROR)
- [ ] اجراشدنی با bin/php
- [ ] امن (allow-list فیلد؛ hidden برای hash/secret؛ بدون eval/exec)
- [ ] اختصاصی: تاریخ همیشه ISO8601 و Enum همیشه value است — رفتار پایدار و مستند
- [ ] اختصاصی: فیلد تعریف‌نشده هرگز به خروجی نمی‌رود

## 10. منابع و ارجاعات (References)
- الگوهای مرتبط: `scaffolds/repository.php`، `scaffolds/hydrator.php`
- php.net: https://www.php.net/manual/en/class.jsonserializable.php
- php.net: https://www.php.net/manual/en/function.json-encode.php
- php.net: https://www.php.net/manual/en/class.datetimeinterface.php
- اسناد مرتبط: C-27 (Read Model)، C-03 (Response)، C-26 (Command DTO)، ADR-0001
