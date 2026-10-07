# T-16 — Test Data Builder

## 1. هدف (Purpose)
ساخت Entity (آرایه یا آبجکت) با «پیش‌فرض‌های معقول» برای تست، به‌طوری که هر تست فقط فیلدهای مؤثر را Override کند. با این الگو، افزودن فیلد جدید به Entity همه تست‌ها را نمی‌شکند و قصد تست (Intent) در یک نگاه خوانده می‌شود.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ و Mini Test Runner: `bin/php scripts/test-runner.php tests/testing`
- آشنایی با متدهای زنجیره‌ای (Fluent API) و بازگشت `$this`
- الگوی Object Mother به‌عنوان لایه‌ی بالای Builder (متدهای استاتیک معنادار)

## 3. مفهوم (Concept)
بدون Builder، هر تست با آرایه کامل کاربر نوشته می‌شود و تغییر اسکیمای کاربر ده‌ها تست را می‌شکند. Builder یک‌بار پیش‌فرض‌های معقول (کاربر فعال ۳۰ ساله با ایمیل معتبر) را تعریف می‌کند؛ تست فقط تفاوت را می‌گوید: `UserBuilder::aUser()->withName('سارا')`. متد `but()` نسخه کلون می‌سازد تا واریانت‌های متعدد از یک پایه مشترک بدون آلودگی حالت ساخته شوند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | قصد تست | مقاومت به تغییر اسکیما | حجم کد |
|---|---|---|---|
| آرایه کامل در هر تست | کم | شکننده | کم در ابتدا، زیاد بعداً |
| Test Data Builder | بالا | بالا | متوسط |
| Fixture فایل (JSON) | متوسط | متوسط | نیاز به مدیریت فایل |

مقایسه با جایگزین: Fixture ثابت برای داده حجیم (payload های بزرگ) بهتر است اما برای Entity های دامنه صلب است؛ Builder انعطاف Override انتخابی می‌دهد و چون کد PHP است، refactor خودکار (rename) روی آن اعمال می‌شود.

## 5. طراحی (Design)
- `UserBuilder` با آرایه خصوصی `attrs` شامل پیش‌فرض‌ها؛ هر `withX()` فقط همان کلید را عوض می‌کند و `$this` برمی‌گرداند.
- `build(): array` نتیجه نهایی را می‌دهد؛ `but()` با `clone` نسخه مستقل می‌سازد.
- نقاط شروع معنادار: `aUser()` و `aSuspendedUser()` (ترکیب Object Mother + Builder).

## 6. پیاده‌سازی (Implementation)
```php
<?php
declare(strict_types=1);
// tests/testing/T16UserBuilderTest.php — Test Data Builder (سند T-16)
require_once __DIR__ . '/../../scaffolds/test-runner.php';
use Pure\Testing\TestCase;

/** UserBuilder — پیش‌فرض‌های معقول + Override انتخابی */
final class UserBuilder
{
    /** @var array<string, mixed> */
    private array $attrs;
    public function __construct()
    {
        $this->attrs = [
            'name'   => 'کاربر پیش‌فرض',
            'email'  => 'user@example.com',
            'status' => 'active',
            'age'    => 30,
        ];
    }

    public function withName(string $name): self { $this->attrs['name'] = $name; return $this; }
    public function withEmail(string $email): self { $this->attrs['email'] = $email; return $this; }
    public function withStatus(string $status): self { $this->attrs['status'] = $status; return $this; }
    public function withAge(int $age): self { $this->attrs['age'] = $age; return $this; }

    /** نسخه کلون برای ساخت واریانت از یک پایه مشترک */
    public function but(): self { return clone $this; }

    /** @return array<string, mixed> */
    public function build(): array { return $this->attrs; }

    // نقاط شروع معنادار (Object Mother):
    public static function aUser(): self { return new self(); }
    public static function aSuspendedUser(): self { return self::aUser()->withStatus('suspended'); }
}

/** سرویس تحت تست: فقط به چند فیلد کاربر وابسته است */
final class AccessService
{
    public function canLogin(array $user): bool
    { return $user['status'] === 'active' && $user['age'] >= 18; }
}

final class UserBuilderTest extends TestCase
{
    public function testDefaultsAreReasonable(): void
    {
        $u = UserBuilder::aUser()->build();
        $this->assertTrue((new AccessService())->canLogin($u));
        $this->assertSame('active', $u['status']);
    }

    public function testOverrideOnlyWhatMatters(): void
    {
        $u = UserBuilder::aUser()->withName('سارا')->withEmail('sara@example.com')->build();
        $this->assertSame('سارا', $u['name']);
        $this->assertSame('active', $u['status']); // بقیه فیلدها دست‌نخورده
    }

    public function testSuspendedUserCannotLogin(): void
    {
        $this->assertFalse((new AccessService())->canLogin(UserBuilder::aSuspendedUser()->build()));
    }

    public function testButClonesForVariants(): void
    {
        $base = UserBuilder::aUser()->withName('base');
        $a = $base->but()->withName('a')->build();
        $b = $base->but()->withName('b')->build();
        $this->assertSame('base', $base->build()['name']); // پایه آلوده نشده
        $this->assertSame('a', $a['name']);
        $this->assertSame('b', $b['name']);
    }
}
```

## 7. مثال استفاده (Usage)
فایل را در `tests/testing/` ذخیره کنید:

```bash
bin/php scripts/test-runner.php tests/testing
```

خروجی انتظاری:

```
== UserBuilderTest
  PASS testDefaultsAreReasonable
  PASS testOverrideOnlyWhatMatters
  PASS testSuspendedUserCannotLogin
  PASS testButClonesForVariants
--------------------------------------------------
Tests: 4 | Passed: 4 | Failed: 0
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- Builder برای Entity با روابط پیچیده به کد زیادی می‌رسد؛ فقط فیلدهای مؤثر در تست‌ها را Override پذیر کنید.
- پیش‌فرض‌های معقول باید «معتبر» باشند نه صرفاً غیرتهی؛ داده نامعتبر در پیش‌فرض، تست‌های بعدی را گمراه می‌کند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] تغییر پیش‌فرض‌های داده فقط از طریق Builder انجام می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/language.oop5.cloning.php
- https://www.php.net/manual/en/language.oop5.static.php
