# S-14 — Policy Pattern

## 1. هدف (Purpose)
متمرکزسازی تمام تصمیم‌های مجوزدهی (Authorization) در کلاس‌های «Policy» به‌ازای هر مدل، به‌همراه helper سراسری `can()` و امکان ترکیب Policyها — بدون وابستگی خارجی و فقط با PHP خالص 8.x.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با `declare(strict_types=1)` و آشنایی با `match` و property promotion
- احراز هویت انجام‌شده باشد؛ کاربر جاری از Session خوانده شود (scaffolds/session.php)
- آشنایی با اصل deny-by-default در کنترل دسترسی
- آشنایی با mini TestRunner (scaffolds/test-runner.php) برای تست تصمیم‌ها

## 3. مفهوم (Concept)
Policy یعنی «قرارداد تصمیم‌گیری مجوز» برای یک مدل: متدهایی مانند `view`، `update`، `delete` که کاربر (و در صورت نیاز رکورد هدف) را می‌گیرند و `bool` برمی‌گردانند. کنترلر فقط می‌پرسد `can($user, 'update', $post)`؛ منطق کسب‌وکار مجوز در یک نقطه متمرکز، تست‌پذیر و قابل ترکیب می‌ماند. ترکیب Policyها با `AllPolicy` (AND) و `AnyPolicy` (OR) ساخت قوانین پیچیده از قوانین ساده را ممکن می‌کند.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | مزیت | عیب | وضعیت |
|---|---|---|---|
| Policy per Model (این سند) | متمرکز، تست‌پذیر، قابل ترکیب، deny-by-default آسان | تعداد کلاس‌ها بیشتر | ✅ انتخاب‌شده |
| چک inline در کنترلر/نما | نوشتن سریع | پراکندگی، تکرار، فراموشی چک، بدون تست | ❌ ناامن در مقیاس |
| RBAC جدول‌محور در DB | تغییر نقش در زمان اجرا | پیچیدگی query و cache | ⚠️ برای نقش‌های دینامیک |
| ACL ریزدانه | کنترل در سطح رکورد | کندی و نگهداشت سخت | ⚠️ موارد خاص |

مقایسه با جایگزین: برخلاف چک inline، Policy تست واحد دارد و با `can()` نقطه ورود یکسان برای همه‌ی لایه‌ها می‌سازد؛ در برابر RBAC دینامیک ساده‌تر و سریع‌تر است اما تغییر قوانین نیازمند تغییر کد است.

## 5. طراحی (Design)
- رابط مشترک: `interface Policy { check(string $ability, object $actor, ?object $target): bool; }`
- رجیستری: `PolicyRegistry` نگاشت نام مدل به Policy و شکست سریع برای مدل بدون Policy
- ترکیب‌کننده‌ها: `AllPolicy([...])` (همه باید true) و `AnyPolicy([...])` (حداقل یکی)
- helper سراسری: `can($gate, $model, $ability, $actor, $target)`
- هر ability تعریف‌نشده در `match` به `default => false` می‌رسد (deny-by-default)

## 6. پیاده‌سازی (Implementation)

```php
<?php
declare(strict_types=1);
namespace Pure\Security;

interface Policy {
    public function check(string $ability, object $actor, ?object $target): bool;
}

final class PostPolicy implements Policy {
    public function check(string $ability, object $actor, ?object $target): bool {
        return match ($ability) {
            'view'    => $target === null || $target->published || $target->authorId === $actor->id,
            'update',
            'delete'  => $actor->role === 'admin' || $target->authorId === $actor->id,
            'publish' => $actor->role === 'admin',
            default   => false, // ability ناشناخته = اجازه نیست
        };
    }
}

final class PolicyRegistry {
    /** @var array<string, Policy> */
    private array $policies = [];
    public function register(string $model, Policy $p): void { $this->policies[$model] = $p; }
    public function for(string $model): Policy {
        if (!isset($this->policies[$model])) {
            throw new \RuntimeException("Policy ثبت‌نشده برای مدل {$model}");
        }
        return $this->policies[$model];
    }
}

/** AND — همه باید اجازه بدهند */
final class AllPolicy implements Policy {
    public function __construct(private readonly array $policies) {}
    public function check(string $ability, object $actor, ?object $t): bool {
        foreach ($this->policies as $p) { if (!$p->check($ability, $actor, $t)) { return false; } }
        return true;
    }
}

/** OR — حداقل یکی اجازه بدهد */
final class AnyPolicy implements Policy {
    public function __construct(private readonly array $policies) {}
    public function check(string $ability, object $actor, ?object $t): bool {
        foreach ($this->policies as $p) { if ($p->check($ability, $actor, $t)) { return true; } }
        return false;
    }
}

final class Gatekeeper {
    public function __construct(public readonly PolicyRegistry $registry) {}
    public function allows(string $model, string $ability, object $actor, ?object $target = null): bool {
        return $this->registry->for($model)->check($ability, $actor, $target);
    }
}

/** helper سراسری */
function can(Gatekeeper $gate, string $model, string $ability, object $actor, ?object $target = null): bool {
    return $gate->allows($model, $ability, $actor, $target);
}
```

❌ **ناامن:** چک پراکنده در کنترلر — `if ($post->authorId == $_SESSION['id']) { ... }` بدون توجه به نقش admin و بدون default deny؛ چک‌ها با هر تغییر فراموش می‌شوند.
✅ **امن:** `if (!can($gate, 'Post', 'delete', $user, $post)) { return $res->status(403); }` — دلیل: تصمیم در یک نقطه، تست‌پذیر و deny-by-default.

## 7. مثال استفاده (Usage)
کد بخش ۶ را در `src/Pure/Security/Policy.php` ذخیره کنید:

```bash
bin/php -r '
require "src/Pure/Security/Policy.php";
$gate = new \Pure\Security\Gatekeeper(new \Pure\Security\PolicyRegistry());
$gate->registry->register("Post", new \Pure\Security\PostPolicy());
$user = (object)["id" => 2, "role" => "editor"];
$post = (object)["authorId" => 2, "published" => false];
var_dump(can($gate, "Post", "update", $user, $post));
var_dump(can($gate, "Post", "publish", $user, $post));
var_dump(can($gate, "Post", "purge", $user, $post));
'
```

خروجی انتظاری:
```
bool(true)
bool(false)
bool(false)
```

ترکیب دو Policy: `new AllPolicy([new PostPolicy(), new AuditPolicy()])` و ثبت آن به‌جای PostPolicy.

## 8. محدودیت‌ها و هشدارها (Limitations)
- Policy جای احراز هویت را نمی‌گیرد؛ ترتیب همیشه: اول هویت، بعد مجوز.
- هرگز مجوز را در سمت کلاینت (hidden field یا JS) اعمال نکنید؛ سرور مرجع نهایی است.
- `AnyPolicy` با abilityهای ناسازگار ممکن است ناخواسته اجازه دهد؛ ترکیب‌ها را مستند و تست کنید.
- تغییر قوانین در زمان اجرا (hot reload) پشتیبانی نمی‌شود؛ برای نقش‌های دینامیک RBAC جدولی لازم است.
- `$target` nullable است؛ برای abilityهای سطح مدل (بدون رکورد) از null و چک صریح استفاده کنید.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] deny-by-default در default شاخه match رعایت شده
- [ ] برای هر ability حداقل یک تست مجوز (allow + deny) وجود دارد

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/language.types.declarations.php
- https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html
- https://owasp.org/www-project-application-security-verification-standard/ (V4: Access Control)
