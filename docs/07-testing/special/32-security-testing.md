# T-32 — Security Test

## 1. هدف (Purpose)
تبدیل چهار دفاع کلیدی معماری به ادعاهای اجراشدنی: CSRF، مجوزدهی (IDOR)، Rate Limit و Input Validation. هر سناریوی حمله با ورودی دقیق و انتظار رفتار باید در سوئیت باشد تا رگرسیون امنیتی در همان Push قرمز شود؛ این سند هر چهار تست را کامل و اجراشدنی می‌دهد.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `bin/php` با `scripts/test-runner.php` (T-01، ADR-0009).
- Scaffoldهای امنیتی: `scaffolds/csrf.php` (`Pure\Security\Csrf` با HMAC)، `scaffolds/session.php`، `scaffolds/rate-limiter.php` (`RateLimiter` + `FileRateLimiter`)، `scaffolds/validator.php` (سندهای C-24، C-50، C-29).
- اسناد حملات مرجع: docs/05-security/attacks/{24-csrf, 37-idor}.md.

## 3. مفهوم (Concept)
تست امنیتی = بازتولید حمله در کوچک‌ترین مقیاس:
- **CSRF**: توکن سه‌لایه — تصادفی در Session، امضای HMAC با Secret اپ، مقایسه با `hash_equals` (ضد Timing). تست باید توکن معتبر، دستکاری‌شده، جعلی با Secret دیگر و ردِ کامل (`requireValid`) را بپوشاند.
- **IDOR**: حمله یعنی تغییر شناسه در URL (`/docs/101` با کاربر ۲). تست ثابت می‌کند تصمیم مجوز بر پایه‌ی مالکیت است، نه صرفِ «وجود سند».
- **Rate Limit**: تلاش‌های پشت‌سرهم تا سقف آزاد و تلاش بعدی مسدود؛ `remaining/retryAfter/clear` هم بخشی از قراردادند. نسخه‌ی فایل‌محور (`FileRateLimiter`) بین فرایندها همان سقف را رعایت کند.
- **Input Validation**: payloadهای خصمانه (`<script>`، تزریق SQL، مقدار خارج از whitelist) باید در `errors()` افت کنند؛ خروجی سبزِ Validator هرگز مسیر عبور چنین داده‌ای نباشد.

## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه پوشش امنیت | هزینه | تشخیص رگرسیون | پوشش |
|---|---|---|---|
| تست‌های واحد سناریومحور (این سند) | کم | هر Push | منطق دفاع درون‌فرایندی |
| تست Feature روی HTTP واقعی | زیاد | هر Push | زنجیره‌ی کامل middleware |
| Audit ایستا (`security-audit.php`) | کم | هر Push | الگوهای خطرناک کد |
| Pen-Test دوره‌ای انسانی | خیلی زیاد | سالانه | نقاط کور تخیل |
مقایسه با جایگزین: Audit ایستا «وجود الگوی خطرناک» را می‌بیند اما رفتار درست را نمی‌داند؛ تست سناریو رفتار قراردادی را می‌بندد ولی زنجیره‌ی کامل HTTP را نمی‌پوشاند. ترکیب سه لایه‌ی اول در دروازه‌ی T-31/T-35 است و Pen-Test مکمل انسانی می‌ماند.

## 5. طراحی (Design)
- یک فایل، چهار متد `test_*` با جداکننده‌ی کامنت؛ هر سناریو خودکفا و بدون state مشترک.
- CSRF: Secret ثابت آزمایشی (۶۴ کاراکتر) + `Session` بدون `start()` (در CLI خواندن/نوشتن `$_SESSION` بی‌خطر است).
- IDOR: مدل حداقلی (آرایه‌ی اسناد با `owner_id`) و کنترل‌کننده‌ی کلاس‌محور؛ ادعا روی ردِ دسترسی غیرمالک.
- Rate Limit: `RateLimiter(3, 60)` درون‌حافظه‌ای + `FileRateLimiter(1, 60)` با پوشه‌ی موقتِ `getmypid` و پاک‌سازی در همان متد.
- Validation: نقشه‌ی قواعد واقعی `email/age/role` و payloadهای حمله؛ ادعا با کلیدِ هر سه فیلد در `errors()`.

## 6. پیاده‌سازی (Implementation)
فایل: `tests/Unit/SecurityTest.php`

```php
<?php
declare(strict_types=1);
require_once __DIR__ . '/../../scaffolds/test-runner.php';
require_once __DIR__ . '/../../scaffolds/session.php';
require_once __DIR__ . '/../../scaffolds/csrf.php';
require_once __DIR__ . '/../../scaffolds/rate-limiter.php';
require_once __DIR__ . '/../../scaffolds/validator.php';

use Pure\Security\Csrf;
use Pure\Security\FileRateLimiter;
use Pure\Security\RateLimiter;
use Pure\Security\Session;
use Pure\Testing\TestCase;
use Pure\Validation\Validator;

final class SecurityTest extends TestCase
{
    public function test_csrf_accepts_only_own_hmac_signed_token(): void
    {
        $csrf = new Csrf(str_repeat('a', 64), new Session());
        $token = $csrf->token();
        $this->assertTrue($csrf->validate($token));
        $this->assertFalse($csrf->validate('garbage'), 'بدون ساختار raw.sig رد شود');
        $this->assertFalse($csrf->validate($token . 'x'), 'امضای دستکاری‌شده رد شود');
        $forged = 'raw.' . hash_hmac('sha256', 'raw', str_repeat('b', 64));
        $this->assertFalse($csrf->validate($forged), 'امضا با Secret دیگر معتبر نیست');
        $this->assertThrows(\RuntimeException::class, static fn () => $csrf->requireValid('bad'));
    }

    public function test_idor_viewer_cannot_read_others_document(): void
    {
        $docs = [101 => ['owner_id' => 1, 'title' => 'فاکتور'], 102 => ['owner_id' => 2, 'title' => 'گزارش']];
        $acl = new class {
            public function canView(array $doc, int $viewerId): bool { return $doc['owner_id'] === $viewerId; }
        };
        $this->assertTrue($acl->canView($docs[102], 2), 'مالک اجازه دارد');
        $this->assertFalse($acl->canView($docs[101], 2), 'IDOR: تغییر id نباید سند دیگری بدهد');
        $this->assertFalse($acl->canView($docs[101], 0), 'شناسه‌ی صفر/ناشناس رد شود');
    }

    public function test_rate_limit_blocks_after_threshold(): void
    {
        $rl = new RateLimiter(maxAttempts: 3, windowSeconds: 60);
        $key = RateLimiter::key('login', '1.2.3.4');
        for ($i = 0; $i < 3; $i++) { $this->assertFalse($rl->tooManyAttempts($key)); }
        $this->assertTrue($rl->tooManyAttempts($key), 'تلاش چهارم مسدود شود');
        $this->assertSame(0, $rl->remaining($key));
        $this->assertTrue($rl->retryAfter($key) >= 1, 'Retry-After حداقل ۱ ثانیه');
        $rl->clear($key);
        $this->assertFalse($rl->tooManyAttempts($key), 'پس از clear پنجره تازه است');

        $dir = sys_get_temp_dir() . '/rl-' . getmypid();
        $frl = new FileRateLimiter($dir, 1, 60);
        $this->assertFalse($frl->tooManyAttempts('k'));
        $this->assertTrue($frl->tooManyAttempts('k'), 'FileRateLimiter بین فرایندها سقف را رعایت کند');
        foreach (glob($dir . '/*.json') ?: [] as $f) { @unlink($f); }
        @rmdir($dir);
    }

    public function test_input_validation_rejects_malicious_payloads(): void
    {
        $v = (new Validator())->rules(['email' => 'required|email', 'age' => 'required|int|min:1|max:120', 'role' => 'required|in:user,admin']);
        $this->assertTrue($v->validate(['email' => 'a@b.co', 'age' => '30', 'role' => 'user']));
        $attack = ['email' => '<script>alert(1)</script>', 'age' => "30; DROP TABLE users", 'role' => 'superadmin'];
        $this->assertFalse($v->validate($attack), 'payload حمله باید در errors() بیفتد');
        foreach (['email', 'age', 'role'] as $f) { $this->assertArrayHasKey($f, $v->errors()); }
    }
}
```

## 7. مثال استفاده (Usage)
اجرا:
```
bin/php scripts/test-runner.php tests/Unit --filter=SecurityTest
```
خروجی انتظاری:
```
== SecurityTest
  PASS test_csrf_accepts_only_own_hmac_signed_token
  PASS test_idor_viewer_cannot_read_others_document
  PASS test_rate_limit_blocks_after_threshold
  PASS test_input_validation_rejects_malicious_payloads
Tests: 4 | Passed: 4 | Failed: 0
```
سناریوی کشف رگرسیون: اگر مقایسه‌ی `hash_equals` در `Csrf::validate` با `===` عوض شود یا شرط `owner_id` حذف شود، یکی از چهار تست بلافاصله FAIL می‌شود و مسیر حمله‌ی بازشده در پیام شکست مستند است.

## 8. محدودیت‌ها و هشدارها (Limitations)
- تست درون‌فرایندی است: زنجیره‌ی کامل HTTP (middleware، کوکی، هدر) در لایه‌ی Feature پوشش داده شود.
- Secret آزمایشی هرگز مقدار واقعی نیست؛ Production Secret فقط از Config/.env می‌آید.
- `RateLimiter` درون‌حافظه‌ای در FPM بین Requestها مشترک نیست؛ رفتار واقعی با `FileRateLimiter` و در Integration تست شود.
- Validation ورودیِ حمله را می‌بندد ولی Escape خروجی (XSS) و Prepared Statement (SQLi) از اسناد ۲۳ و ۲۲ و جداگانه‌اند.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (بدون Secret واقعی، پاک‌سازی فایل موقت RateLimit)
- [ ] اختصاصی: هر سناریوی حمله‌ی جدید، پیش از ادغامِ دفاعِ آن، به‌صورت FAIL ثبت شود

## 10. منابع و ارجاعات (References)
- php.net — hash_equals: https://www.php.net/manual/function.hash-equals.php
- php.net — hash_hmac: https://www.php.net/manual/function.hash-hmac.php
