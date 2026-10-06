# S-37 — IDOR

> پوشه‌ی حملات امنیتی · سطح خطر: حیاتی (Critical) · OWASP A01:2021 — Broken Access Control

## 1. هدف (Purpose)
جلوگیری از دسترسی افقی: کاربرِ واردشده نباید با تغییر شناسه در URL (`/invoice/1042`) به منابع کاربر دیگر برسد. خط پایه: اعتبارسنجی مالکیت در **هر** درخواست داخل خود کوئری (`WHERE id = ? AND owner_id = ?`) و استفاده از UUID/ULID غیرقابل‌حدس در URLهای حساس.

## 2. پیش‌نیازها (Prerequisites)
- اسکفولدها: `scaffolds/pdo-factory.php`، `scaffolds/ulid.php` (`Pure\Utils\Ulid`)، `scaffolds/test-runner.php` (`Pure\Testing\TestRunner/TestCase`)، `scaffolds/session.php`.
- خط پایه‌ی SQL: فقط Prepared Statement (سند S-11).
- معماری Middleware برای شناسایی کاربر جاری از Session (سند C-05).

## 3. مفهوم (Concept)
IDOR (Insecure Direct Object Reference) وقتی رخ می‌دهد که مرجع مستقیم (id عددی ترتیبی، نام فایل، شماره سفارش) به‌عنوان مجوز استفاده شود. idهای ترتیبی قابل‌حدس‌اند: مهاجم حلقه می‌زند (`/invoice/1001 … 9999`) و بدون هیچ الگوی مالکیت، داده‌های دیگران را می‌بیند. دو دفاع مکمل:
- **کنترل مالکیت سرورمحور**: شرط `owner_id` در همان کوئری؛ نمی‌توان آن را «بعداً» در ویو چک کرد.
- **مرجع غیرقابل‌حدس**: ULID/UUID در URL؛ احتمال حدس عملاً صفر و شمارش ساختاری مختل می‌شود — اما این دفاع جایگزین چک مالکیت نیست، فقط هزینه‌ی حمله را بالا می‌برد.

## 4. تحلیل گزینه‌ها (Trade-offs)

| گزینه | امنیت | پیامد UX/دیباگ | وضعیت |
|---|---|---|---|
| `WHERE id = ? AND owner_id = ?` | حذف کامل مسیر افقی | خطا نامشخص است؛ 404 می‌دهیم | ✅ خط پایه |
| ULID/UUID در URL | حدس‌ناپذیری؛ نشت آمار نمی‌دهد | URLها طولانی‌تر | ✅ برای منابع حساس |
| چک مالکیت در لایه‌ی ویو/JS | دورزدنی | — | ❌ |
| fetch بعد از کوئری بدون شرط + if در PHP | درست اما آهسته‌تر و فراموش‌پذیر | نتیجه یکسان | ⚠️ فقط وقتی join ممکن نیست |
| استفاده از id ترتیبی بدون چک | صفر | — | ❌ |

مقایسه با جایگزین: پاسخ 403 به‌جای 404 وجودِ منبع برای کاربر دیگر را افشا می‌کند (enumerator)؛ برای منابع حساس، 404 یکسان می‌دهیم. ACL مرکزی (middleware عمومی) خوب است اما شرطِ کوئری، «نزدیک‌ترین نقطه به داده» است و فراموش‌نکردنی.

## 5. طراحی (Design)
- قاعده‌ی ۱: هر کوئریِ خواندن/نوشتنِ منبع کاربر-متعلق، شناسه‌ی مالک را از Session می‌گیرد و در WHERE می‌گذارد؛ هرگز از ورودی کاربر نه.
- قاعده‌ی ۲: URLهای حساس (`invoice`, `order`, `document`) با ULID (`Ulid::ulid()`) ساخته می‌شوند و اعتبارسنجی فرمت با `Ulid::isUlid()` پیش از کوئری.
- قاعده‌ی ۳: پاسخ منفی، 404 یکسان برای «نبودن» و «مالکِ شما نیست»؛ پیام هم یکسان (سند S-35).
- قاعده‌ی ۴: برای منابعی که چند نقش مجاز دارند (مدیر کل)، شرط مالکیت با نقش در همان کوئری یا در Policy مرکزی ترکیب می‌شود — نه با دو کوئری جدا.

## 6. پیاده‌سازی (Implementation)
```php
// ❌ ناامن — اعتماد به id در URL
$id = (int)$_GET['id'];
$row = $pdo->prepare('SELECT * FROM invoices WHERE id = :id')
           ->execute(['id' => $id]);
// دلیل خطر: هر کاربرِ لاگین‌شده با حلقه روی id، فاکتور بقیه را می‌خواند؛
// چک مالکیت وجود ندارد و 403/404 تمایز هم نمی‌دهد.
```

```php
// ✅ امن — مالکیت در کوئری + ULID + پاسخ یکسان
use Pure\Utils\Ulid;

function findOwnedInvoice(\PDO $pdo, string $ulid, int $currentUserId): ?array
{
    if (!Ulid::isUlid($ulid)) { return null; }                    // فرمت معتبر
    $st = $pdo->prepare(
        'SELECT * FROM invoices WHERE ulid = :ulid AND owner_id = :owner_id'
    );                                                             // مالکیت داخل شرط
    $st->execute(['ulid' => $ulid, 'owner_id' => $currentUserId]);
    $row = $st->fetch(\PDO::FETCH_ASSOC);
    return $row ?: null;                                           // نبودن = نبودن
}
// نسل مرجع: $ulid = Ulid::ulid();  ← غیرترتیبی‌وارِ غیرقابل‌حدس در URL
// دلیل امن بودن: هر دو شرط در یک Statement؛ خروجی null برای «مالکِ دیگر» و
// «وجود ندارد» یکسان است و هیچ تفاوتی قابل اندازه‌گیری نیست.
```

## 7. مثال استفاده (Usage)
تست کوچک با اسکفولد test-runner (`Pure\Testing\TestCase`) در `tests/security/37-idor-test.php`:
```php
final class IdorTest extends Pure\Testing\TestCase {
    public function testOwnership(): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE invoices (ulid TEXT, owner_id INT, amount INT)');
        $ulid = Pure\Utils\Ulid::ulid();
        $pdo->prepare('INSERT INTO invoices VALUES (?,?,150)')->execute([$ulid, 7]);
        $this->assertSame(150, findOwnedInvoice($pdo, $ulid, 7)['amount']);   // مالک: می‌بیند
        $this->assertNull(findOwnedInvoice($pdo, $ulid, 99));                  // دیگری: null
    }
}
echo 'OK';
```
اجرای از ریشه با `bin/php`:
```bash
$ bin/php tests/security/37-idor-test.php
OK
```
خروجی انتظاری: برای مالک مقدار برمی‌گردد و برای هر کاربر دیگر `null`؛ تست نیز همان رفتار را تثبیت می‌کند.

## 8. محدودیت‌ها و هشدارها (Limitations)
- ULID نشتیِ زمانی جزئی دارد (مسیر ms در خودش است)؛ برای نیازهای بالاتر، UUIDv4 (`Ulid::uuid4`) انتخاب شود.
- فایل‌های دانلودی با «نام در query» (`?file=report.pdf`) نیز IDOR هستند؛ مسیر را مالکیت‌دار و درون ریشه‌ی storage ببندید.
- نقش‌های سطح بالا (admin) با شرط مالکیت کار نمی‌کنند؛ مسیر مجوز آن‌ها باید Policy مستقل و لاگ‌شده داشته باشد.
- این سند فقط دسترسی افقی را می‌پوشاند؛ دسترسی عمودی (فیلدهای حساس در پاسخ مشترک) با Mass Assignment (سند S-36) و View-level escape حل می‌شود.

## 9. چک‌لیست کیفیت (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن
- [ ] هر کوئری منابع کاربر-متعلق شرط owner_id دارد و پاسخ منفی‌ها 404 یکسان است

## 10. منابع و ارجاعات (References)
- OWASP (IDOR / BAC): https://owasp.org/www-project-web-security-testing-guide/latest/4-Web_Application_Security_Testing/05-Authorization_Testing/04-Testing_for_Insecure_Direct_Object_References
- php.net (PDO::prepare — خط پایه): https://www.php.net/manual/en/pdo.prepare.php
- php.net (رمزنگاری‌ناپذیری شناسه‌ها و random): https://www.php.net/manual/en/function.random-bytes.php
