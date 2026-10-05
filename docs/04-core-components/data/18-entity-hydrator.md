# C-18 — Entity Hydrator

## 1. هدف (Purpose)
تبدیل ردیف پایگاه‌داده به Entity دامنه بدون magic و بدون وابستگی: پر کردن پارامترهای constructor با Constructor Promotion، cast صریح انواع پایه و تبدیل مقادیر بک‌اند به `BackedEnum` با `BackedEnum::from`. پیاده‌سازی مرجع: `scaffolds/hydrator.php` (کلاس `Pure\Db\EntityHydrator`).

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.1 با Constructor Promotion و Enums (ADR-0006).
- کپی `scaffolds/hydrator.php` در `src/Pure/Db/EntityHydrator.php`؛ مصرف‌کنندگان: `EntityRepository` (سند C-15) و Unit of Work (سند C-19).

## 3. مفهوم (Concept)
Hydrator یعنی «ساخت شیء معتبر از داده‌ی خام». راه‌حل ما: فقط constructor entity را یک‌واحد امضا می‌کند؛ Hydrator با Reflection فهرست پارامترهای constructor را می‌گیرد و برای هر پارامتر:
1. اگر ستون هم‌نام در ردیف بود → cast به نوع اعلام‌شده.
2. اگر ستون غایب بود → مقدار پیش‌فرض پارامتر؛ اگر نبود و nullable بود → `null`؛ در غیر این صورت `RuntimeException` با نام ستون (fail-fast).
3. برای نوع شئ‌ای که `BackedEnum` است → `EnumClass::from($value)` با backing type سازگار (string/int).

مزیت کلیدی این روش: Entity همیشه در حالت معتبر ساخته می‌شود (چون از همان constructor که قواعد دامنه را اعمال می‌کند عبور می‌کند) و immutable بودن با `readonly` حفظ می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | ریسک | تصمیم |
|---|---|---|---|
| Hydrate constructor (Reflection) | entity معتبر و readonly می‌ماند | سربار Reflection؛ شکست با تغییر امضا | انتخاب |
| Hydrate setter | بدون Reflection؛ ساده | entity نیمه‌مقداردهی‌شده؛ readonly ناممکن | برای DTO متغیر |
| Property mapping خودکار با جدول‌های metadata | کنوانسیون‌محور | magic؛ mapping اشتباهی پنهان | رد |
| فیلدهای public مستقیم | کد کوتاه | قواعد دامنه دور زده می‌شوند | رد |

مقایسه با جایگزین کل: hydration با setter سریع‌تر (بدون Reflection) و برای entityهای mutable مثل فرم‌مودل‌ها مناسب است؛ اما برای Entityهای دامنه‌ی immutable، مسیر constructor تنها مسیر درست است — جدول §4 مقایسه‌ی تصمیم را خلاصه می‌کند.

## 5. طراحی (Design)
```
row (PDO::FETCH_ASSOC)
   │  EntityHydrator::hydrate(row, User::class)
   ▼
ReflectionClass(User) → constructor → parameters
 ├─ param id:int        ─ row['id']      ─► (int) cast
 ├─ param name:string   ─ row['name']    ─► (string)
 ├─ param status:Status ─ row['status']  ─► Status::from(v)   ← BackedEnum
 └─ param active:bool=… ─ row['active']؟ ─► (bool) یا default/null
   ▼
newInstanceArgs(args) → User (immutable، معتبر)
```
تصمیم‌ها: (۱) cast فقط برای انواع builtin با `match` انجام می‌شود؛ enumها با `is_subclass_of(BackedEnum::class)`. (۲) `null` فقط وقتی که مقدار DB واقعاً `null` است یا پارامتر nullable/optional. (۳) کلاس ناموجود با استثنای صریح. (۴) Hydrator stateless و static است تا در Repository قابل استفاده‌ی مستقیم باشد.

## 6. پیاده‌سازی (Implementation)
کد کامل در `scaffolds/hydrator.php`؛ هسته:

```php
<?php
declare(strict_types=1);

namespace Pure\Db;

use BackedEnum; use ReflectionClass; use ReflectionNamedType; use ReflectionParameter; use RuntimeException;

final class EntityHydrator
{
    /** ساخت شیء از ردیف با پر کردن پارامترهای constructor */
    public static function hydrate(array $row, string $class): object
    {
        if (!class_exists($class)) {
            throw new RuntimeException('class not found: ' . $class);
        }
        $ref = new ReflectionClass($class);
        $ctor = $ref->getConstructor();
        if ($ctor === null) { return $ref->newInstance(); }
        $args = [];
        foreach ($ctor->getParameters() as $param) {
            $name = $param->getName();
            if (array_key_exists($name, $row)) {
                $args[] = self::cast($row[$name], $param);
                continue;
            }
            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();   // ستون غایب + default
            } elseif ($param->allowsNull()) {
                $args[] = null;                        // ستون غایب + nullable
            } else {
                throw new RuntimeException('missing column for constructor parameter: ' . $name);
            }
        }
        return $ref->newInstanceArgs($args);
    }

    /** تبدیل مقدار خام به نوع پارامتر؛ Enum با BackedEnum::from */
    private static function cast(mixed $value, ReflectionParameter $param): mixed
    {
        if ($value === null) { return null; }
        $type = $param->getType();
        if (!$type instanceof ReflectionNamedType) { return $value; }
        if ($type->isBuiltin()) { // cast صریح انواع پایه
            return match ($type->getName()) { 'int' => (int) $value, 'float' => (float) $value,
                'bool' => (bool) $value, 'string' => (string) $value, default => $value };
        }
        $class = $type->getName();
        if (is_subclass_of($class, BackedEnum::class)) {
            return $class::from($value);        // مقدار باید با backing type سازگار باشد
        }
        return $value;
    }
}
```

Entity هدف (نمونه با Constructor Promotion):

```php
final class User
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly UserStatus $status,   // enum UserStatus: string { Active='active', Blocked='blocked' }
        public readonly bool $active = false, // ستون اختیاری
    ) {}
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php -r '
require "src/autoload.php";
use Pure\Db\EntityHydrator;
$row = ["id" => "7", "name" => "مریم", "status" => "active"];
$u = EntityHydrator::hydrate($row, App\Models\User::class);
var_dump($u->id, $u->status->value, $u->active);
try { EntityHydrator::hydrate(["id" => 1], App\Models\User::class); } catch (RuntimeException $e) { echo "fail-fast: ", $e->getMessage(), "\n"; }
'
```
خروجی انتظاری: `int(7)`، `string(6) "active"`، `bool(false)` (default) و سپس `fail-fast: missing column for constructor parameter: name` — یعنی cast و default و خطای صریح هر سه کار می‌کنند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- امضای constructor قرارداد است: تغییر نام پارامتر = تغییر نام ستون مورد انتظار؛ همیشه با مهاجرت هماهنگ کنید.
- Union types پشتیبانی نمی‌شود (فقط `ReflectionNamedType`) و `BackedEnum::from` روی مقدار ناسازگار `ValueError` می‌دهد — داده‌ی خارجی را قبل از hydrate با Validator پاک کنید (سند S-30).
- مقایسه‌ی معماری: hydrate constructor در مقابل hydrate setter —

| معیار | Hydrate constructor | Hydrate setter |
|---|---|---|
| Immutability (readonly) | ممکن | ناممکن |
| Entity همیشه معتبر | بله (قواعد constructor) | خیر — حالت نیمه‌مقداردهی |
| سربار عملکرد | Reflection در هر ردیف | سریع‌تر |
| DTO فرم‌محور | سخت‌گیرانه | مناسب |

- امنیت: hydrate هیچ SQL و هیچ ورودی shell ندارد و توابع ممنوع استفاده نشده‌اند؛ sandbox: تست روی MariaDB کاربر-فضا، SQLite با PDO نیست (سند C-12 §8).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی (فقط Reflection هسته‌ی PHP)
- [ ] سازگار با PHP 8.x (Promotion، Enum، readonly)
- [ ] اجراشدنی با bin/php
- [ ] امن (خطای صریح روی ستون غایب؛ بدون eval/dynamic include)
- [ ] Enum casting با BackedEnum::from و fail-fast کامل مستند شده

## 10. منابع و ارجاعات (References)
- php.net/manual/language.enumerations.backed.php — BackedEnum::from
- php.net/manual/language.oop5.decon.php#language.oop5.decon.constructor.promotion — Constructor Promotion
- php.net/manual/book.reflection.php — ReflectionClass و ReflectionParameter
- `scaffolds/hydrator.php` — پیاده‌سازی کامل
- سند C-15 (مصرف در Repository)، سند C-19 (Identity Map)، ADR-0006
