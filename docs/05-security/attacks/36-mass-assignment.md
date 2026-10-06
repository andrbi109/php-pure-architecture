# S-36 — Mass Assignment

> پوشه‌ی حملات امنیتی · سطح خطر: بالا (High) · OWASP A01:2021 — Broken Access Control · مرتبط با سند S-29

## 1. هدف (Purpose)
جلوگیری از پرشدن فیلدهای حساس مدل (مانند `is_admin`, `role`, `price`, `status`) از ورودی کاربر. خط پایه: هیچ آرایه‌ی ورودی خام (`$_POST`, `Request::json()`) مستقیماً به insert/update نمی‌رود؛ فیلدهای قابل‌پر (fillable) **صریح** و از طریق DTO جدا تعیین می‌شوند.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولدها: `scaffolds/validator.php` (`Pure\Validation\Validator`) و `scaffolds/pdo-factory.php`.
- خط پایه‌ی SQL: فقط Prepared Statement با پارامترهای صریح (سند S-11).
- معماری DTO و `readonly` (ADR-0006).

## 3. مفهوم (Concept)
Mass Assignment وقتی رخ می‌دهد که کد «کل داده‌ی ورودی» را به مدل/کوئری ببندد: `new User($_POST)` یا `insert('users', $_POST)`. مهاجم فیلد اضافه‌ای مثل `is_admin=1` را به فرم اضافه می‌کند و چون کد حلقوی روی کلیدها می‌زند، در DB نوشته می‌شود — ارتقای خودکار سطح دسترسی. این الگو در APIهای JSON هم با بدنه‌ی اضافه‌شده (`{"price":0}`) تکرار می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | اطمینان | نگهداری | وضعیت |
|---|---|---|---|
| DTO جدا + ستون‌های صریح در کوئری | بالاترین؛ نوع‌ها در کامپایل/آنالیز ثابت | هر فیلد جدید دو نقطه؛ آگاهانه | ✅ خط پایه |
| لیست fillable صریح (allowlist) | بالا | فیلد جدید یک خط | ✅ مکمل |
| لیست guarded (denylist) | ضعیف؛ هر فیلد حساس جدید باید یادآوری شود | کم | ❌ برای فیلدهای امنیتی |
| bind آرایه‌ی خام به کوئری | صفر | — | ❌ ممنوع مطلق |

مقایسه با جایگزین: بعضی فریمورک‌ها guarded را پیش‌فرض دارند؛ مدل ذهنی «شکست‌ناپذیرِ» denylist غلط است چون تغییر دیتاسکیمای آینده را پوشش نمی‌دهد. DTO خطای پیش از اجرا می‌دهد و با `readonly` تغییرناپذیری را هم تضمین می‌کند.

## 5. طراحی (Design)
جریان ورودی در سه گام: (۱) دریافت خام از `Request`؛ (۲) اعتبارسنجی با `Validator` روی schema معلوم؛ (۳) ساخت DTO فقط با فیلدهای مجاز و بستنِ پارامترها به کوئری با نام‌های صریح. جدول نقش‌ها:

| لایه | مسئولیت | مثال |
|---|---|---|
| Request/DTO | تعیین فیلدهای مجاز + نوع | `CreateUserRequest::from($data)` |
| Validator | قواعد مقداری (طول/فرمت/بازه) | `rules([...])->validate($data)` |
| Repository | ستون‌های صریح در SQL | `INSERT (name, email) VALUES (:name, :email)` |
| Service/Policy | مجوزهای بیزینسی | «فقط admin می‌تواند role ست کند» |

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — بستن کل $_POST به مدل
$user = $db->insert('users', $_POST);   // یا new User($_POST)
// دلیل خطر: فرمِ عادی فقط name/email می‌فرستد، اما مهاجم یک فیلد اضافه می‌کند:
// name=Ali&email=a@b.c&is_admin=1&status=active
// حلقه‌ی روی کلیدها فیلد is_admin را هم می‌نویسد → ارتقای خودکار به مدیر.
```

```php
// ✅ امن — DTO جدا + Validator + ستون‌های صریح
use Pure\Validation\Validator;

final readonly class CreateUserRequest {
    public function __construct(public string $name, public string $email, public string $passwordHash) {}
    public static function from(array $input, string $hashedPassword): self {
        $v = (new Validator)->rules(['name' => 'required|string|max:80', 'email' => 'required|email']);
        if (!$v->validate($input)) { throw new InvalidArgumentException('ورودی نامعتبر'); }
        // فقط فیلدهای مجاز؛ کلیدهای دیگر (is_admin، role، status) دور ریخته می‌شوند
        return new self($input['name'], $input['email'], $hashedPassword);
    }
}
// در Repository: پارامترها یک‌به‌یک و صریح
// INSERT INTO users (name, email, password_hash) VALUES (:name, :email, :password_hash)
// دلیل امن بودن: نقش‌ها/وضعیت‌ها در DTO وجود ندارند؛ حتی اگر مهاجم فیلد تزریق کند،
// مسیر نوشتنش بسته است و SQL هم فقط ستون‌های معلوم را می‌بندد.
```

## 7. مثال استفاده (Usage)
از ریشه‌ی پروژه با `bin/php`:
```bash
$ bin/php -r '
$in = ["name" => "Ali", "email" => "a@b.c", "is_admin" => "1", "role" => "super"];
$allowed = ["name", "email"];
$clean = array_intersect_key($in, array_flip($allowed));
var_dump(array_key_exists("is_admin", $clean));'
bool(false)
```
خروجی انتظاری: فیلدهای تزریق‌شده (`is_admin`, `role`) در داده‌ی نهایی ظاهر نمی‌شوند؛ تنها کلیدهای تعریف‌شده در DTO عبور می‌کنند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- DTO مشکل «مجوز» را حل نمی‌کند؛ اگر کاربرِ عادی مجاز به تغییر فیلدی باشد که DTO بیرون می‌دهد، همچنان باید Policy/Service چک کند.
- برای فرم‌های داینامیک (فیلدهای متغیر)، allowlist باید از تعریف schema بیاید نه از ورودی؛ در غیر این صورت allowlist هم آلوده می‌شود.
- به‌روزرسانی دسته‌ای (`UPDATE ... WHERE id IN (...)`) هم باید ستون‌های صریح داشته باشد؛ حلقوی‌نویسی روی کلیدها در این مسیر معمول است.
- تفاوت DTO ورودی و Entity خروجی را حفظ کنید؛ یکی‌کردنشان مسیر بازگشتِ Mass Assignment را دوباره باز می‌کند.
- در APIهای patch، فیلدِ حاضر/غایب باید از فیلدِ null تمیز داده شود؛ DTO فقط فیلدهای حاضر را می‌پذیرد و Repository فقط همان‌ها را UPDATE می‌کند.
- گزارش‌های تولیدی از دیتابیس هم اعتماد ندارند؛ فیلدهای امنیتی در responses فقط با View/Serializer آگاهانه منتشر می‌شوند (نیمه‌ی خروجیِ همین حمله).

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هیچ insert/update با آرایه‌ی ورودی خام در کد وجود ندارد (فقط ستون‌های صریح)

## 10. منابع و ارجاعات (References)
- OWASP Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Mass_Assignment_Cheat_Sheet.html
- php.net (Validator و typed properties): https://www.php.net/manual/en/language.properties.type.php
- php.net (array_intersect_key برای allowlist): https://www.php.net/manual/en/function.array-intersect-key.php
