# S-12 — ABAC سبک (Attribute-Based Access Control)

## 1. هدف (Purpose)
قواعد دسترسی بر پایه‌ی ویژگی‌های Subject (کاربر)، Resource و Context (زمان/IP/مالکیت) با یک `PolicyEvaluator` سبک؛ کد کامل + مقایسه با RBAC.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+
- scaffolds/request.php، scaffolds/session.php، scaffolds/pdo-factory.php
- S-11 (RBAC) به‌عنوان لایه‌ی نقشِ زیرین؛ هویت از `$_SESSION['user_id']` نه ورودی کاربر

## 3. مفهوم (Concept)
ABAC تصمیم را از «نقش» به «صفت» می‌برد:
- `subject`: id، department، رتبه
- `resource`: ownerId، visibility، dept، sensitivity
- `action`: read/delete/…
- `context`: زمان، IP، رفرر
Policy تابعی است: `fn($subject, $resource, $context): bool`. در نسخه‌ی سبک، Policyها closureهای PHP ثبت‌شده‌اند — بدون زبان policy خارجی (XACML/OPA وابستگی سنگین دارد).
قاعده‌ی طلایی: **Deny پیش‌فرض**؛ منطق OR صریح داخل هر rule؛ مقایسه‌ها typed با `===`/`hash_equals` نه `==`.

## 4. تحلیل گزینه‌ها (Trade-offs)
| معیار | RBAC (S-11) | ABAC این سند |
|---|---|---|
| بیان قانون | «ادیتور اجازه‌ی حذف دارد» | «مالکِ سند یا هم‌دپارتمانی می‌تواند بخواند» |
| زمینه (زمان/IP/مالکیت) | ندارد | بومی |
| سادگی ممیزی و تست | بالا | متوسط — هر policy تست واحد لازم دارد |
| خطر خطای منطقی ترکیبی | کم | بیشتر (rules تو در تو) |
انتخاب ABAC به‌عنوان لایه‌ی بالای RBAC؛ عذر: قواعد مالکیت/زمینه در RBAC بیان‌ناپذیرند؛ در عوض RBAC حذف نمی‌شود بلکه داخل policy صدا زده می‌شود.

## 5. طراحی (Design)
- `PolicyEvaluator::register(action, rule)` — چند rule برای یک action = OR سطح بالا (اولین match کافی).
- `evaluate(action, subject, resource, context): Decision{allow, reason}` — reason فقط برای لاگ ممیزی.
- ثبت Policyها در یک Registration مرکزی (`DocumentPolicies::register`) تا فهرست قواعد یک‌جا قابل ممیزی باشد.
- Middleware مصرف‌کننده: log تصمیم → در صورت deny، ۴۰۳ بدون جزئیات.

## 6. پیاده‌سازی (Implementation)
❌ **کد ناامن:**
```php
if ($user['department'] == $doc['dept'] || $user['is_admin']) { // == loose + OR باز
    showDoc($doc);                       // deny پیش‌فرض وجود ندارد
}
if ($doc['ownerId'] == $_GET['uid']) {   // identity از ورودی کاربر!
    showDoc($doc);
}
```
دلیل: `==` با رشته‌ی عددی/بولی در PHP نتیجه‌ی نادرست می‌دهد (0 == 'dept' در نسخه‌های قدیمی true)؛ هویت از GET یعنی هر کس مالک هر سند می‌شود؛ نبود deny پیش‌فرض یعنی هر مسیر فراموش‌شده = دسترسی.

✅ **کد امن — PolicyEvaluator کامل:**
```php
<?php
declare(strict_types=1);
namespace App\Authz;

final class Decision
{
    public function __construct(public readonly bool $allow, public readonly string $reason) {}
}

final class PolicyEvaluator
{
    /** @var array<string, list<callable>> */
    private array $policies = [];

    public function register(string $action, callable $rule): void
    {
        $this->policies[$action][] = $rule;
    }

    public function evaluate(string $action, array $subject, array $resource,
                             array $context = []): Decision
    {
        $rules = $this->policies[$action] ?? null;
        if ($rules === null || $rules === []) {
            return new Decision(false, 'no-policy');       // deny پیش‌فرض
        }
        foreach ($rules as $rule) {
            if ((bool) $rule($subject, $resource, $context)) {
                return new Decision(true, 'matched');
            }
        }
        return new Decision(false, 'no-match');
    }
}

final class DocumentPolicies
{
    public static function register(PolicyEvaluator $ev, int $adminId): void
    {
        $ev->register('document.read', function (array $s, array $r, array $c) use ($adminId): bool {
            if ((int) $r['ownerId'] === (int) $s['id']) return true;      // مالک
            if (($r['visibility'] ?? '') === 'dept'
                && hash_equals((string) $r['dept'], (string) ($s['dept'] ?? ''))) {
                return true;                                              // هم‌دپارتمان
            }
            return (int) $s['id'] === $adminId;                           // ادمین مشخص
        });
        $ev->register('document.delete', fn(array $s, array $r, array $c): bool =>
            (int) $r['ownerId'] === (int) $s['id']                        // فقط مالک
            && isset($c['ip']) && str_starts_with($c['ip'], '10.'));      // زمینه: شبکه داخلی
    }
}
```
✅ **Middleware مصرف‌کننده:**
```php
$decision = $ev->evaluate('document.read', $subject, $resource, $ctx);
$this->log->info('authz', ['action' => 'document.read',
    'ok' => $decision->allow, 'why' => $decision->reason]);   // reason فقط در لاگ
if (!$decision->allow) {
    http_response_code(403);
    exit("Forbidden\n");                                      // بدون افشای reason
}
```

## 7. مثال استفاده (Usage)
```php
// bin/php examples/abac.php
$ev = new App\Authz\PolicyEvaluator();
App\Authz\DocumentPolicies::register($ev, adminId: 1);
$doc = ['ownerId' => 2, 'visibility' => 'dept', 'dept' => 'fin'];
var_dump($ev->evaluate('document.read',   ['id' => 2, 'dept' => 'fin'], $doc)->allow); // bool(true)
var_dump($ev->evaluate('document.read',   ['id' => 3, 'dept' => 'hr'],  $doc)->allow); // bool(false)
var_dump($ev->evaluate('document.audit',  ['id' => 2],                  $doc)->allow); // bool(false)
var_dump($ev->evaluate('document.delete', ['id' => 2], $doc, ['ip' => '8.8.8.8'])->allow); // bool(false)
```
خروجی انتظاری: `bool(true)`، `bool(false)`، `bool(false)`، `bool(false)` — مالک پذیرفته، غریبه رد، action بدون policy رد، حذف از IP خارجی رد (deny پیش‌فرض همه‌جا).

## 8. محدودیت‌ها و هشدارها (Limitations)
- Policyها کد PHP هستند؛ تغییرشان بدون deploy ممکن نیست — تنظیم runtime فقط با feature flags (خارج از قواعد امنیتی).
- پیچیدگی ترکیبی قواعد → تست واحد برای هر policy اجباری؛ rule تودرتو ممنوع.
- reason هرگز در پاسخ ۴۰۳ نمایش داده نمی‌شود (اطلاع‌رسانی به مهاجم درباره‌ی منطق تصمیم).
- مقایسه‌ی صفت‌ها باید typed باشد؛ `==` و جuggling ممنوع؛ رشته‌های حساس با `hash_equals`.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (deny پیش‌فرض، مقایسه‌ی typed، identity از نشست، لاگ ممیزی با reason داخلی)
- [ ] برای هر policy ثبت‌شده تست واحد وجود دارد

## 10. منابع و ارجاعات (References)
- NIST SP 800-162 — Guide to ABAC (مرجع مفهومی)
- OWASP Authorization Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html
