# C-29 — Validator

## 1. هدف (Purpose)
این سند منطق کامپوننت اعتبارسنجی را مستند می‌کند: Rule Objects، قواعد داخلی (`required`، `email`، `min`، `max`، `regex`، `in`، `confirmed`، `date`، `numeric`، `int`، `url`)، Validator ترکیبی با رشته‌ی قواعد، Error Bag و قاعده‌ی `Unique` با Prepared Statement. پیاده‌سازی مرجع `Pure\Validation\Validator` در `scaffolds/validator.php` است. هدف: هیچ داده‌ی غیرمعتبر به لایه‌ی نوشتن نرسد و پیام خطا، مستقیم و قابل نمایش باشد.

## 2. پیش‌نیازها (Prerequisites)
- PHP ≥ 8.2 با `bin/php`؛ ext-pdo_sqlite برای UniqueRule.
- کپی `scaffolds/validator.php` در `src/Pure/Validation/Validator.php` (+ `RuleObject`، `UniqueRule`).
- ورودی HTTP از سند C-01؛ نمایش خطاها همیشه با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` (سند C-03).

## 3. مفهوم (Concept)
دو سبک قاعده وجود دارد: (۱) قواعد رشته‌ای — `'email' => 'required|email|max:190'` که با `explode('|')` و `explode(':')` پار می‌شوند و در یک `match` اجرا می‌شوند؛ سبک برای ۹۰٪ حالت‌ها. (۲) Rule Object — کلاسی که interface `RuleObject` را پیاده می‌کند (`passes(field, value, data): ?string`)؛ برای قواعدی که به DB یا state نیاز دارند مثل `UniqueRule`. ترکیب: قواعد رشته‌ای خودکار اجرا می‌شوند و قواعد کلاسی را می‌توان با یک حلقه‌ی کوچک روی فیلدها در صدا زننده اعمال کرد.

Error Bag ساختار `field => rule => message` دارد و `firstErrors()` فقط اولین خطای هر فیلد را می‌دهد — مناسب فرم HTML. نکته‌ی امنیتی: `confirmed` مقایسه را با `===` انجام می‌دهد (بدون coercion) و UniqueRule مقدار را فقط به‌صورت پارامتر bind می‌کند — هیچ‌گاه نام ستون از ورودی کاربر ساخته نمی‌شود؛ نام جدول/ستون در کد ثابت است.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه‌ی اعتبارسنجی | مزیت | ریسک/هزینه | تصمیم |
|---|---|---|---|
| چک‌های دستی if/else در controller | شفاف | تکرار؛ بدون Error Bag یکنواخت؛ فراموش‌شدنی | رد |
| رشته‌ی قواعد (`required|email`) | کوتاه؛ خوانا؛ سبک | typo در نام قاعده → «قاعده‌ی ناشناخته» | انتخاب برای فیلدهای ساده |
| Rule Object | type-safe؛ وابستگی تزریق‌پذیر (PDO) | کد بیشتر | انتخاب برای قواعد DB/پیچیده |
| کتابخانه‌ی validation خارجی | امکانات کامل | وابستگی خارجی (نقض ADR-0001) | رد شده |

مقایسه با جایگزین: کلاس‌های schema-based (اعلان فیلد در آرایه‌ی ساختاری) خطای کمتری از رشته دارند ولی برای فرم‌های کوچک کد شلوغ‌تر می‌سازند؛ ما ترکیب هر دو را داریم: رشته برای ساده، کلاس برای پیچیده — بدون وابستگی.

## 5. طراحی (Design)
```
Validator
├─ rules(map): field => "rule1|rule2:arg"
├─ validate(data) → bool
│   ├─ برای هر فیلد، value = data[field] ?? null
│   ├ـ present = value ≠ null/''/[]   ← قواعد غیر required روی خالی skip می‌شوند
│   └ـ apply(rule, arg): match → خطا یا null → errors[field][rule]
├─ errors() → Error Bag | firstErrors() → پیام اول هر فیلد
└ـ RuleObject: passes(field, value, data): ?string   ← UniqueRule, ...
UniqueRule(pdo, table, column, ignoreId)
└─ SELECT COUNT(*) FROM {table} WHERE {column} = ? [AND id <> ?]  ← Prepared
```
تصمیم‌ها: (۱) قاعده‌ی `min`/`max` دووجهی است: عددی برای مقدار عددی، `mb_strlen` برای رشته — پس پیام «کمتر از حداقل» هم برای طول هم مقدار کار می‌کند. (۲) خطاها بر اساس نام قاعده کلید می‌خورند تا ترجمه/انتخاب پیام ممکن باشد. (۳) `unique` در قواعد رشته‌ای فقط رد می‌شود (no-op) تا فراموشی Rule Object خودش را لو ندهد؛ اعمال واقعی فقط با `UniqueRule`.

## 6. پیاده‌سازی (Implementation)
کد کامل فرم ثبت‌نام با Error Bag و UniqueRule (Prepared Statement):
```php
<?php
declare(strict_types=1);

namespace App\Form;

use Pure\Validation\Validator;
use Pure\Validation\UniqueRule;
use PDO;

final class RegisterForm
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return array{ok:bool, errors:array<string,string>} */
    public function process(array $input): array
    {
        $v = new Validator();
        $v->rules([
            'name'  => 'required|min:3|max:50',
            'email' => 'required|email|max:190',
            'pass'  => 'required|min:8|regex:/^(?=.*[a-z])(?=.*\d).+$/',
            'pass2' => 'required',
            'age'   => 'numeric|min:13|max:120',
            'plan'  => 'in:free,pro',
            'birth' => 'date',
        ]);
        // تأیید رمز: مقدار pass با pass_confirmation مقایسه می‌شود
        $input['pass_confirmation'] = $input['pass2'] ?? null;
        $ok = $v->validate($input);
        // قاعده‌ی DB: یکتایی ایمیل (Prepared Statement در UniqueRule)
        $uniqueErr = (new UniqueRule($this->pdo, 'users', 'email'))
            ->passes('email', $input['email'] ?? null, $input);
        if ($uniqueErr !== null) { $ok = false; }
        return ['ok' => $ok && $uniqueErr === null,
                'errors' => $v->firstErrors() + ($uniqueErr ? ['email' => $uniqueErr] : [])];
    }
}
// نمایش در view: echo htmlspecialchars($errors['email'] ?? '', ENT_QUOTES, 'UTF-8');
// سپس رمز فقط با password_hash ذخیره می‌شود — هرگز hash دستی/MD5.
```

## 7. مثال استفاده (Usage)
```bash
# آماده‌سازی: scaffolds/validator.php → src/Pure/Validation/
# فایل: examples/c29-validator-demo.php
bin/php examples/c29-validator-demo.php
```
```php
<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';
use Pure\Validation\Validator;
$v = new Validator();
$v->rules(['email' => 'required|email', 'age' => 'numeric|min:13', 'plan' => 'in:free,pro']);
var_dump($v->validate(['email' => 'bad', 'age' => 9, 'plan' => 'vip']));
print_r($v->firstErrors());
```
خروجی انتظاری:
```
bool(false)
Array ( [email] => ایمیل معتبر نیست [age] => کمتر از حداقل است [plan] => مقدار مجاز نیست )
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `confirmed` فقط با کلید `{field}_confirmation` کار می‌کند و در scaffold به `$_POST` وابسته است؛ در معماری تمیز، مقدار را قبل از validate در `$input` ست کنید (مطابق §6).
- پارسر رشته‌ی قواعد، `|` و `:` را در آرگومان نمی‌پذیرد؛ regex دارای این کاراکترها باید Rule Object باشد.
- `date` با `strtotime` محدود است؛ قالب‌های خاص (Jalali) نیاز به Rule Object دارد.
- مقایسه‌ی `in` با `===` (strict) است؛ مقدار عددی از فرم (رشته‌ی '1') با int 1 نمی‌خواند.
- UniqueRule روی بار بالا هر validate یک SELECT می‌زند؛ برای عملکرد از cache کوتاه (سند C-09) استفاده کنید و همیشه با UNIQUE constraint در DB پشتیبانی شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x (match، union types)
- [ ] اجراشدنی با bin/php
- [ ] امن (UniqueRule با Prepared Statement؛ نام جدول/ستون ثابت؛ خروجی با htmlspecialchars(ENT_QUOTES,'UTF-8'))
- [ ] اختصاصی: قاعده‌ی ناشناخته خطا می‌دهد، نه بی‌صدا رد (typo-safe)
- [ ] اختصاصی: Error Bag ساختار ثابت field=>rule=>message دارد

## 10. منابع و ارجاعات (References)
- پیاده‌سازی مرجع: `scaffolds/validator.php` — `Pure\Validation\Validator` + `UniqueRule`
- php.net: https://www.php.net/manual/en/function.filter-var.php
- php.net: https://www.php.net/manual/en/function.preg-match.php
- اسناد مرتبط: C-01 (Request)، C-03 (Response/HTML escape)، C-28 (Config)، C-13 (Transaction)
