# R-38 — Payment Gateway Abstraction
## 1. هدف (Purpose)
ساخت لایه انتزاعی درگاه پرداخت: یک Interface ثابت، Adapter برای هر درگاه، Fake برای تست، ثبت تراکنش در دیتابیس و تضمین Idempotency تا هیچ سفارشی دوبار کسر نشود.
## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای تمام اسکریپت‌ها با `bin/php`
- scaffolds: `pdo-factory.php`، `transaction-manager.php`، `http-client.php`، `logger.php`
- مبلغ همیشه Integer (ریال)؛ استفاده از float برای پول ممنوع
## 3. مفهوم (Concept)
درگاه‌ها API های ناسازگار دارند؛ پس قرارداد `PaymentGateway::charge(int $amount, string $idempotencyKey): PaymentResult` تعریف می‌کنیم و هر درگاه را Adapter می‌کنیم. کلید Idempotency با `random_bytes` تولید و با UNIQUE index ذخیره می‌شود؛ اگر همان کلید دوباره بیاید، نتیجه قبلی برگردانده می‌شود نه کسر جدید. امضای callback درگاه فقط با `hash_equals` در زمان ثابت مقایسه می‌شود تا حمله Timing بی‌اثر باشد.
## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| فراخوانی مستقیم API درگاه | شروع سریع | قفل به یک درگاه، تست‌ناپذیر |
| Interface + Adapter | تست‌پذیری، تعویض درگاه | کد بیشتر |
| فقط Fake بدون Adapter واقعی | سادگی | برای production کافی نیست |
## 5. طراحی (Design)
- `PaymentResult`: کلاس readonly با `status` (paid|failed) و `reference`
- `FakeGateway` رفتار قطعی برای تست؛ `ZarinStubAdapter` شبیه‌سازی درگاه با امضای HMAC
- جدول `payments(id, order_id, amount, idempotency_key UNIQUE, status, gateway, created_at)`
## 6. پیاده‌سازی (Implementation)

### گام ۱: نتیجه و قرارداد
```php
<?php
declare(strict_types=1);
// src/Pay/PaymentResult.php
namespace App\Pay;
final class PaymentResult
{
    public function __construct(
        public readonly string $status, // paid | failed
        public readonly string $reference,
    ) {}
}
// —————————————————————— src/Pay/PaymentGateway.php
interface PaymentGateway
{
    public function charge(int $amount, string $idempotencyKey): PaymentResult;
    public function name(): string;
}
```
### گام ۲: درگاه Fake و Adapter درگاه واقعی (stub)
```php
<?php
declare(strict_types=1);
// src/Pay/FakeGateway.php
namespace App\Pay;
final class FakeGateway implements PaymentGateway
{
    public function __construct(private bool $alwaysSucceed = true) {}
    public function name(): string { return 'fake'; }
    public function charge(int $amount, string $idempotencyKey): PaymentResult
    {
        if ($amount <= 0) { return new PaymentResult('failed', 'invalid-amount'); }
        return $this->alwaysSucceed
            ? new PaymentResult('paid', 'FAKE-' . substr($idempotencyKey, 0, 12))
            : new PaymentResult('failed', 'declined');
    }
}
// —————————————————————— src/Pay/ZarinStubAdapter.php
final class ZarinStubAdapter implements PaymentGateway
{
    public function __construct(private string $secret) {}
    public function name(): string { return 'zarin-stub'; }
    public function charge(int $amount, string $idempotencyKey): PaymentResult
    {
        // درگاه واقعی: درخواست HTTPS با scaffolds/http-client.php
        return new PaymentResult('paid', hash_hmac('sha256', $idempotencyKey . $amount, $this->secret));
    }
    /** مقایسه امضای callback در زمان ثابت — هرگز از === استفاده نکنید */
    public static function verifySignature(string $payload, string $given, string $secret): bool
    {
        return hash_equals(hash_hmac('sha256', $payload, $secret), $given);
    }
}
```
### گام ۳: سرویس پرداخت با Idempotency
```php
<?php
declare(strict_types=1);
// src/Pay/PaymentService.php
namespace App\Pay;
use PDO;
final class PaymentService
{
    public function __construct(private PDO $pdo, private PaymentGateway $gateway) {}
    public function pay(int $orderId, int $amount, ?string $key = null): PaymentResult
    {
        $key ??= bin2hex(random_bytes(16));
        $stmt = $this->pdo->prepare('SELECT status FROM payments WHERE idempotency_key = ?');
        $stmt->execute([$key]);
        if (($existing = $stmt->fetchColumn()) !== false) {
            return new PaymentResult((string) $existing, 'idempotent-replay'); // بدون کسر مجدد
        }
        $result = $this->gateway->charge($amount, $key);
        try {
            $this->pdo->prepare('INSERT INTO payments (order_id, amount, idempotency_key, status, gateway, created_at) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$orderId, $amount, $key, $result->status, $this->gateway->name(), time()]);
        } catch (PDOException) {
            return new PaymentResult('paid', 'idempotent-race'); // برخورد UNIQUE در همزمانی
        }
        return $result;
    }
}
```
### گام ۴: نصب و تست
```php
<?php
declare(strict_types=1);
// tests/payment_test.php — اجرا با bin/php
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../src/Pay/PaymentResult.php';
require __DIR__ . '/../src/Pay/PaymentGateway.php';
require __DIR__ . '/../src/Pay/FakeGateway.php';
require __DIR__ . '/../src/Pay/PaymentService.php';
use App\Pay\FakeGateway;
use App\Pay\PaymentService;
$pdo = App\pdo();
$pdo->query('CREATE TABLE IF NOT EXISTS payments (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER, amount INTEGER, idempotency_key TEXT UNIQUE, status TEXT, gateway TEXT, created_at INTEGER)');
$svc = new PaymentService($pdo, new FakeGateway());
$key = bin2hex(random_bytes(16));
$r1 = $svc->pay(10, 50000, $key);
$r2 = $svc->pay(10, 50000, $key); // همان کلید — نباید دوبار کسر شود
assert($r1->status === 'paid' && $r2->status === 'paid');
assert((int) $pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn() === 1);
echo "OK\n";
```
## 7. مثال استفاده (Usage)
```bash
bin/php tests/payment_test.php
```
خروجی انتظاری:
```
OK
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` غایب است؛ UNIQUE روی idempotency_key را با SQLite3 یا MariaDB (پورت 13306) تست کنید.
- در MariaDB برای همزمانی واقعی، SELECT کلید را داخل تراکنش با `FOR UPDATE` بزنید یا برخورد UNIQUE را با retry بخوانید.
- ZarinStubAdapter هیچ درخواست HTTP واقعی نمی‌زند؛ Adapter واقعی به http-client scaffold و HTTPS نیاز دارد.
- مبلغ نهایی را هرگز از کاربر نپذیرید؛ همیشه از جدول سفارش بخوانید.
- پردازش‌ها ephemeral اند؛ رفرش صفحه پس از پرداخت فقط به لطف idempotency_key بی‌خطر است.
- مقایسه امضا فقط با `hash_equals`؛ secret از config.php نه از repo عمومی.
## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes برای کلید، hash_equals برای امضا، Prepared Statement)
- [ ] تکرار کلید idempotency منجر به کسر مجدد نمی‌شود
- [ ] تعویض درگاه بدون تغییر PaymentService ممکن است
## 10. منابع و ارجاعات (References)
- php.net — `hash_equals`: https://www.php.net/manual/en/function.hash-equals.php
- php.net — `hash_hmac`: https://www.php.net/manual/en/function.hash-hmac.php
- php.net — readonly properties: https://www.php.net/manual/en/language.oop5.properties.php
