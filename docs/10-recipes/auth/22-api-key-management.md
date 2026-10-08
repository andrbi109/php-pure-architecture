# R-22 — API Key Management

## 1. هدف (Purpose)
مدیریت کامل چرخه‌ی عمر کلیدهای API برای مصرف‌کننده‌های خارجی: ساخت کلید امن، ذخیره‌ی هش‌شده، Scope، ابطال و Rate Limit مجزا برای هر کلید — حفاظت از endpointهای ماشین‌به‌ماشین بدون نشست کاربر.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و `declare(strict_types=1)`؛ توابع `random_bytes`/`hash` در هسته موجودند.
- scaffoldهای `rate-limiter.php`، `logger.php` و `config.php` (برای pepper خارج‌ازکد)؛ ذخیره‌گاه: افزونه‌ی بومی SQLite3 یا MariaDB روی پورت 13306 — `pdo_sqlite` غایب است.

## 3. مفهوم (Concept)
کلید فقط یک‌بار به‌صورت متن آشکار نمایش داده می‌شود: `ak_live_` + prefix هشت‌نویسه‌ای + بخش تصادفی. در DB فقط هش SHA-256 کلید کامل همراه با pepper ذخیره می‌شود تا سرقت خودِ DB برای جعل کلید کافی نباشد. احراز هویت: هدر `X-API-Key` → یافتن رکورد با prefix → مقایسه‌ی زمان‌ثابت با `hash_equals`. Scope در ستون JSON ذخیره و در Middleware سنجیده می‌شود؛ هر کلید سهمیه‌ی نرخ مستقل دارد.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | هزینه | کاربرد |
| --- | --- | --- | --- |
| SHA-256 + pepper (انتخاب) | سریع، مقایسه‌ی زمان‌ثابت | pepper باید از config بیاید | کلید تصادفی ۱۲۸بیت |
| password_hash (argon2) | مقاوم به حدس گسترده | کند برای هر درخواست | کلید انسانی ضعیف |
| ذخیره‌ی متن آشکار | سادگی | غیرقابل‌قبول امنیتی | هرگز |

## 5. طراحی (Design)
فایل‌ها: `src/Api/ApiKeyService.php` (ساخت/ابطال)، `ApiKeyAuthenticator.php` (Middleware)، `KeyRateLimiter.php` و `scripts/api-keys.php` (CLI). رکورد: `id, name, prefix, key_hash, scopes(JSON), status(active|revoked), created_at, last_used_at`. جریان: Request → lookup با prefix → `hash_equals` → بررسی Scope → Rate Limit per key → next. ابطال یعنی تغییر `status`؛ رکورد حذف نمی‌شود تا مسیر Audit بماند.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — اسکیمای جدول api_keys
```php
<?php declare(strict_types=1);
// database/migrations/006_api_keys.php
$db = new SQLite3(__DIR__ . '/../../storage/app.db');
$db->exec("CREATE TABLE IF NOT EXISTS api_keys (
  id INTEGER PRIMARY KEY, name TEXT NOT NULL, prefix TEXT UNIQUE NOT NULL,
  key_hash TEXT NOT NULL, scopes TEXT NOT NULL DEFAULT '[]', status TEXT NOT NULL DEFAULT 'active',
  created_at TEXT NOT NULL, last_used_at TEXT)");
```

### گام ۲ — سرویس ساخت و ابطال
```php
<?php declare(strict_types=1);
namespace App\Api;
use RuntimeException;
final class ApiKeyService
{
    public function __construct(private readonly SQLite3 $db, private readonly string $pepper) {}
    public function create(string $name, array $scopes): string
    {
        $raw = 'ak_live_' . bin2hex(random_bytes(16)); // ۱۲۸ بیت آنتروپی؛ متن آشکار هیچ‌جا ذخیره نمی‌شود
        $stmt = $this->db->prepare('INSERT INTO api_keys (name, prefix, key_hash, scopes, status, created_at) VALUES (:n, :p, :h, :s, :st, :c)');
        $stmt->bindValue(':n', $name, SQLITE3_TEXT);
        $stmt->bindValue(':p', substr($raw, 8, 8), SQLITE3_TEXT);
        $stmt->bindValue(':h', hash('sha256', $raw . $this->pepper), SQLITE3_TEXT);
        $stmt->bindValue(':s', json_encode($scopes, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        $stmt->bindValue(':st', 'active', SQLITE3_TEXT); $stmt->bindValue(':c', date('c'), SQLITE3_TEXT);
        if ($stmt->execute() === false) { throw new RuntimeException('cannot store api key'); }
        return $raw;
    }
    public function revoke(int $id): void
    {
        $stmt = $this->db->prepare('UPDATE api_keys SET status = :st WHERE id = :id');
        $stmt->bindValue(':st', 'revoked', SQLITE3_TEXT); $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->execute();
    }
}
```

### گام ۳ — Middleware احراز هویت + Scope
```php
<?php declare(strict_types=1);
namespace App\Api;
use Pure\Http\Request;
use Pure\Http\Response;
final class ApiKeyAuthenticator
{
    public function __construct(private readonly SQLite3 $db, private readonly string $pepper, private readonly array $requiredScopes) {}
    public function __invoke(Request $req, callable $next): Response
    {
        $key = (string) ($req->header('X-API-Key') ?? '');
        if (!str_starts_with($key, 'ak_live_')) { return new Response(401, [], '{"error":"missing key"}'); }
        $stmt = $this->db->prepare('SELECT id, key_hash, scopes, status FROM api_keys WHERE prefix = :p');
        $stmt->bindValue(':p', substr($key, 8, 8), SQLITE3_TEXT); $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
        $ok = is_array($row) && $row['status'] === 'active'
            && hash_equals((string) $row['key_hash'], hash('sha256', $key . $this->pepper));
        if (!$ok) { return new Response(401, [], '{"error":"invalid key"}'); }
        $scopes = json_decode((string) $row['scopes'], true, 512, JSON_THROW_ON_ERROR);
        foreach ($this->requiredScopes as $scope) {
            if (!in_array($scope, $scopes, true)) { return new Response(403, [], '{"error":"scope missing"}'); }
        }
        return $next($req);
    }
}
```

### گام ۴ — Rate Limit per Key
```php
<?php declare(strict_types=1);
namespace App\Api;
use Pure\Http\Response;
use Pure\Security\RateLimiter;
final class KeyRateLimiter
{
    private RateLimiter $limiter;
    public function __construct(int $maxPerMinute = 60) { $this->limiter = new RateLimiter($maxPerMinute, 60); }
    /** null یعنی مجاز؛ Response یعنی ردشده */
    public function gate(int $keyId): ?Response
    {
        if ($this->limiter->tooManyAttempts(RateLimiter::key('apikey', (string) $keyId))) {
            return new Response(429, ['Retry-After' => '60'], '{"error":"rate limited"}');
        }
        return null;
    }
}
```

### گام ۵ — فرمان CLI ساخت و ابطال
```php
<?php declare(strict_types=1);
// scripts/api-keys.php
declare(strict_types=1);
use App\Api\ApiKeyService;
use Pure\Console\CliRunner;
$svc = new ApiKeyService($db, (string) $config['api_key_pepper']);
$cli = new CliRunner();
$cli->add('create', function (array $args, array $opts) use ($svc): int {
    $scopes = array_filter(array_map('trim', explode(',', (string) ($opts['scopes'] ?? 'read'))));
    fwrite(STDOUT, "کلید (فقط این‌بار):\n" . $svc->create($args[0] ?? 'unnamed', $scopes) . "\n");
    return 0;
});
$cli->add('revoke', function (array $args) use ($svc): int {
    $svc->revoke((int) $args[0]);
    fwrite(STDOUT, "کلید ابطال شد\n");
    return 0;
});
exit($cli->run($argv));
```

## 7. مثال استفاده (Usage)
اجرا و خروجی انتظاری:
```
bin/php scripts/api-keys.php create reports --scopes=read,write  # کلید (فقط این‌بار): ak_live_xxxxxxxxxxxx...
curl -H "X-API-Key: ak_live_..." http://127.0.0.1:8000/api/report   # → 200
curl -H "X-API-Key: ak_live_revoked..." http://127.0.0.1:8000/api/report  # → 401
bin/php scripts/api-keys.php revoke 3   # → کلید ابطال شد
```

## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` در sandbox غایب است؛ از افزونه‌ی بومی SQLite3 یا MariaDB روی پورت 13306 استفاده کنید.
- پردازش‌ها ephemeral هستند؛ شمارنده‌ی Rate Limit برای دوام باید روی فایل/DB ذخیره شود و همه‌چیز با `bin/php` اجرا می‌شود (daemon ماندگار وجود ندارد).
- متن آشکار کلید بازیابی‌پذیر نیست؛ اگر گم شد کلید جدید بسازید و قدیمی را ابطال کنید؛ prefix محرمانه فرض نمی‌شود و امنیت فقط از هش + pepper می‌آید (pepper هرگز در Git کامیت نشود).

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (random_bytes، hash_equals، پارامتر بایند، pepper خارج‌ازکد)
- [ ] ابطال فوری: پس از revoke اولین درخواست با کلید ابطال‌شده 401 می‌دهد

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.random-bytes.php
- https://www.php.net/manual/en/function.hash-equals.php
- https://www.php.net/manual/en/book.sqlite3.php
