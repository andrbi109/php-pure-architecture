# R-16 — Registration Flow

## 1. هدف (Purpose)
جریان کامل ثبت‌نام: فرم با CSRF، اعتبارسنجی ورودی، بررسی یکتایی ایمیل با پیام یکسانِ ضد User Enumeration، هش گذرواژه با ARGON2ID، ارسال ایمیل تأیید و فعال‌سازی حساب؛ اجرا با bin/php.

## 2. پیش‌نیازها (Prerequisites)
- scaffolds/pdo-factory.php، scaffolds/csrf.php و scaffolds/validator.php
- scaffolds/mailer.php (Pure\Mail\Mailer) برای ارسال پیوند فعال‌سازی
- scaffolds/migrator.php برای جدول‌های users و email_tokens
- MariaDB روی پورت 13306

## 3. مفهوم (Concept)
ثبت‌نام دو نقطهٔ حساس دارد: یکتایی ایمیل و ذخیرهٔ گذرواژه. برای یکتایی به‌جای گفتن «ایمیل تکراری است» همیشه یک پیام ثابت برمی‌گردیم تا مهاجم نتواند موجودیِ ایمیل‌ها را حدس بزند (ضد Enumeration). گذرواژه با password_hash و PASSWORD_ARGON2ID هش می‌شود و هرگز ذخیره یا لاگ نمی‌شود. فعال‌سازی با توکن تصادفی ۳۲بایتی از random_bytes انجام می‌شود که فقط هش SHA-256 آن در DB ذخیره، با hash_equals مقایسه و پس از ۲۴ ساعت منقضی و یک‌بارمصرف می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب |
| --- | --- | --- |
| فعال‌سازی فوری بدون ایمیل | ساده | ثبت‌نام با ایمیل جعلی |
| ایمیل تأیید با توکن DB | ابطال‌پذیر؛ یک‌بارمصرف | جدول و پاک‌سازی (این Recipe) |
| ARGON2ID | مقاوم به GPU در PHP 8.x | مصرف حافظهٔ بیشتر |

## 5. طراحی (Design)
- جدول users(id, email UNIQUE, password_hash, status) و email_tokens(email, token_hash INDEXED, expires_at)؛ توکن فقط هش‌شده ذخیره می‌شود
- کلاس Registration با register(string,string): string و activate(string): bool؛ پیام ثابت همه‌جا: «درخواست شما ثبت شد…»

## 6. پیاده‌سازی (Implementation)

### گام ۱: مهاجرت جدول‌ها
```php
declare(strict_types=1);
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../scaffolds/csrf.php';
require __DIR__ . '/../scaffolds/mailer.php';
require __DIR__ . '/../scaffolds/migrator.php';

$migrator->add('001_users', 'CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    status ENUM("pending","active") NOT NULL DEFAULT "pending"
) ENGINE=InnoDB');
$migrator->add('002_email_tokens', 'CREATE TABLE IF NOT EXISTS email_tokens (
    email VARCHAR(190) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX idx_token (token_hash)
) ENGINE=InnoDB');
$migrator->run();
```

### گام ۲: کلاس Registration و اعتبارسنجی ورودی
```php
final class Registration
{
    public const REPLY = 'درخواست شما ثبت شد';

    public function __construct(private \PDO $pdo, private \Pure\Mail\Mailer $mailer) {}

    public function register(string $email, string $password): string
    {
        $email = mb_strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190
            || strlen($password) < 8 || strlen($password) > 200) {
            return self::REPLY; // پیام یکسان؛ بدون افشای دلیل
        }
        return $this->persist($email, $password);
    }
}
```

### گام ۳: یکتایی، هش ARGON2ID و توکن تأیید
```php
private function persist(string $email, string $password): string
{
    $exists = $this->pdo->prepare('SELECT 1 FROM users WHERE email = :e');
    $exists->execute([':e' => $email]);
    if ($exists->fetchColumn() !== false) {
        return self::REPLY; // ضد User Enumeration؛ پیام عیناً یکسان
    }
    $hash  = password_hash($password, PASSWORD_ARGON2ID);
    $token = bin2hex(random_bytes(32));
    $this->pdo->beginTransaction();
    try {
        $this->pdo->prepare('INSERT INTO users (email, password_hash, status) VALUES (:e, :p, "pending")')
            ->execute([':e' => $email, ':p' => $hash]);
        $this->pdo->prepare('INSERT INTO email_tokens (email, token_hash, expires_at) VALUES (:e, :t, DATE_ADD(NOW(), INTERVAL 24 HOUR))')
            ->execute([':e' => $email, ':t' => hash('sha256', $token)]);
        $this->pdo->commit();
    } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
    $this->mailer->send($email, 'فعال‌سازی حساب', 'لینک: https://example.com/activate?token=' . $token);
    return self::REPLY;
}
```

### گام ۴: فعال‌سازی حساب با hash_equals و انقضا
```php
public function activate(string $token): bool
{
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return false;
    }
    $st = $this->pdo->prepare('SELECT email, token_hash, expires_at FROM email_tokens WHERE token_hash = :t');
    $st->execute([':t' => hash('sha256', $token)]);
    $row = $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    if ($row === null
        || !hash_equals((string) $row['token_hash'], hash('sha256', $token))
        || strtotime((string) $row['expires_at']) < time()) {
        return false; // پیام عمومی: «پیوند نامعتبر یا منقضی است»
    }
    $email = (string) $row['email'];
    $this->pdo->beginTransaction();
    try {
        $this->pdo->prepare('UPDATE users SET status = "active" WHERE email = :e')
            ->execute([':e' => $email]);
        $this->pdo->prepare('DELETE FROM email_tokens WHERE email = :e')
            ->execute([':e' => $email]); // یک‌بارمصرف
        $this->pdo->commit();
        return true;
    } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
}
```

### گام ۵: اجرای شبیه‌سازی‌شده
```php
$pdo = \Pure\Db\PDOFactory::fromConfig(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306, 'database' => 'app', 'username' => 'user', 'password' => 'pass', 'charset' => 'utf8mb4']);
$reg = new Registration($pdo, new \Pure\Mail\Mailer($cfg));
echo $reg->register('user@example.com', 'S3cure-Pass!'), PHP_EOL;
echo $reg->activate($token) ? 'activated=true' : 'پیوند نامعتبر یا منقضی است', PHP_EOL;
```

## 7. مثال استفاده (Usage)
```bash
bin/php bin/register-demo.php
# خروجی انتظاری:
# درخواست شما ثبت شد (ثبت دوباره: عیناً همان پیام؛ یکتایی افشا نمی‌شود)
# activate با توکن صحیح: activated=true  (status=active و توکن حذف شده)
# activate با توکن دستکاری‌شده: پیوند نامعتبر یا منقضی است
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- پیام یکسان حتی برای خطای اعتبارسنجی ممکن است UX را کم‌کیفیت کند؛ این معاوضهٔ امنیتی عمدی است.
- در sandbox ایمیل واقعی ارسال نمی‌شود؛ Mailer به‌صورت فایلی/درون‌حافظه‌ای شبیه‌سازی می‌شود.
- درایور pdo_sqlite غایب است (MariaDB پورت 13306)؛ پردازش‌ها ephemeral هستند و «ایمیل ارسال‌شده» بین اجراها ماندگار نیست مگر در فایل.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (ARGON2ID، random_bytes، hash_equals، CSRF، Prepared Statement، پیام یکسان)
- [ ] توکن فعال‌سازی فقط هش‌شده ذخیره و پس از استفاده حذف می‌شود

## 10. منابع و ارجاعات (References)
- PHP: password_hash — https://www.php.net/manual/function.password-hash.php
- PHP: random_bytes — https://www.php.net/manual/function.random-bytes.php
- PHP: hash_equals — https://www.php.net/manual/function.hash-equals.php
