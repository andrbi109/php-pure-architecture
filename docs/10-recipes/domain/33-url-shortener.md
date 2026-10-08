# R-33 — URL Shortener
## 1. هدف (Purpose)
ساخت سرویس کوتاه‌کننده لینک با تولید کد کوتاه امن، ذخیره‌سازی با Prepared Statement، Redirect، ثبت آمار بازدید و Rate Limit روی تولید لینک.
## 2. پیش‌نیازها (Prerequisites)
- PHP 8.x و اجرای تمام اسکریپت‌ها با `bin/php`
- scaffolds: `pdo-factory.php`، `rate-limiter.php` (Pure\Security\RateLimiter + FileRateLimiter)
- MariaDB روی پورت 13306 یا SQLite3؛ چون `pdo_sqlite` در sandbox غایب است
## 3. مفهوم (Concept)
هر URL با کد کوتاه یکتا (Base62 از random_bytes) نگاشت می‌شود؛ `POST /shorten` لینک می‌سازد (با Rate Limit روی IP) و `GET /s/{code}` با کد 302 ریدایرکت و آمار را ثبت می‌کند. برخورد کد با unique index و retry حل می‌شود و endpoint آمار با توکن ادمین و مقایسه `hash_equals` محافظت می‌شود.
## 4. تحلیل گزینه‌ها (Trade-offs)
| گزینه | مزیت | عیب |
|---|---|---|
| کد Base62 تصادفی | امن و غیرقابل حدس | احتمال برخورد (با retry حل می‌شود) |
| Auto-increment + Base62 | بدون برخورد | قابل حدس؛ کل دیتابیس کرال می‌شود |
| Hash کامل URL | یکتا برای URL یکسان | طول بلندتر و برخورد هش |
## 5. طراحی (Design)
- جدول `short_urls(id, code UNIQUE, url, created_at, hits)` و کلاس `Shortener`
- Redirect فقط با scheme های http/https پس از `filter_var`؛ کد با `random_bytes`
- Rate Limit با FileRateLimiter روی IP؛ آمار با هدر `X-Admin-Token` و `hash_equals`
## 6. پیاده‌سازی (Implementation)

### گام ۱: سرویس کوتاه‌سازی (نصب جدول، تولید کد، ذخیره، ریدایرکت، آمار)
```php
<?php
declare(strict_types=1);
// src/Short/Shortener.php
namespace App\Short;
use PDO;
final class Shortener
{
    private const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    public function __construct(private PDO $pdo) {}
    public static function install(PDO $pdo): void
    {
        $pdo->query('CREATE TABLE IF NOT EXISTS short_urls (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, url TEXT NOT NULL, created_at INTEGER NOT NULL, hits INTEGER NOT NULL DEFAULT 0)');
    }
    public static function makeCode(int $len = 6): string
    {
        $code = '';
        foreach (str_split(random_bytes($len)) as $b) { $code .= self::ALPHABET[ord($b) % 62]; }
        return $code;
    }
    public function shorten(string $url): array
    {
        if (!in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('URL نامعتبر');
        }
        for ($i = 0; $i < 5; $i++) {
            $code = self::makeCode();
            try {
                $this->pdo->prepare('INSERT INTO short_urls (code, url, created_at) VALUES (?, ?, ?)')->execute([$code, $url, time()]);
                return ['code' => $code, 'url' => $url];
            } catch (PDOException) { /* برخورد کد؛ تلاش مجدد */ }
        }
        throw new RuntimeException('کد یکتا تولید نشد');
    }
    public function resolve(string $code): ?string
    {
        if (!preg_match('/^[0-9a-zA-Z]{6}$/', $code)) { return null; }
        $stmt = $this->pdo->prepare('SELECT url FROM short_urls WHERE code = ?');
        $stmt->execute([$code]);
        if (($url = $stmt->fetchColumn()) === false) { return null; }
        $this->pdo->prepare('UPDATE short_urls SET hits = hits + 1 WHERE code = ?')->execute([$code]);
        return (string) $url;
    }
    public function stats(string $code): ?array
    {
        $stmt = $this->pdo->prepare('SELECT code, url, hits, created_at FROM short_urls WHERE code = ?');
        $stmt->execute([$code]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
```
### گام ۲: Endpointها (Rate Limit، Redirect، آمار محافظت‌شده)
```php
<?php
declare(strict_types=1);
// public/shorten.php — POST /shorten ، GET /s/{code} ، GET /stats?code=
require __DIR__ . '/../scaffolds/pdo-factory.php';
require __DIR__ . '/../scaffolds/rate-limiter.php';
require __DIR__ . '/../src/Short/Shortener.php';
use App\Short\Shortener;
use Pure\Security\FileRateLimiter;
header('Content-Type: application/json; charset=UTF-8');
$pdo = App\pdo(); // DSN در pdo-factory: MariaDB پورت 13306 یا SQLite3
Shortener::install($pdo);
$svc = new Shortener($pdo);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!(new FileRateLimiter(sys_get_temp_dir() . '/rl'))->allow("shorten:{$ip}", 10, 60)) {
        http_response_code(429); echo json_encode(['error' => 'محدودیت نرخ']); exit;
    }
    $body = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
    try {
        echo json_encode($svc->shorten((string) ($body['url'] ?? '')));
    } catch (Throwable) { http_response_code(400); echo json_encode(['error' => 'ورودی نامعتبر']); }
    exit;
}
if (str_starts_with($path, '/stats')) {
    $admin = getenv('SHORT_ADMIN_TOKEN') ?: '';
    if ($admin === '' || !hash_equals($admin, $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '')) {
        http_response_code(403); echo json_encode(['error' => 'دسترسی ممنوع']); exit;
    }
    echo json_encode($svc->stats((string) ($_GET['code'] ?? '')));
    exit;
}
$target = $svc->resolve(basename($path));
if ($target === null) { http_response_code(404); exit; }
http_response_code(302); header('Location: ' . $target);
```
### گام ۳: تست CLI
```php
<?php
declare(strict_types=1);
// tests/url_shortener_test.php — اجرا با bin/php
require __DIR__ . '/../src/Short/Shortener.php';
use App\Short\Shortener;
$code = Shortener::makeCode();
assert(preg_match('/^[0-9a-zA-Z]{6}$/', $code) === 1);
echo "کد: {$code}\nOK\n";
```
## 7. مثال استفاده (Usage)
```bash
bin/php tests/url_shortener_test.php
bin/php -S 127.0.0.1:8080 -t public
curl -X POST -d '{"url":"https://example.com/a"}' http://127.0.0.1:8080/shorten
curl -i http://127.0.0.1:8080/s/Ab3x9K
```
خروجی انتظاری:
```
{"code":"Ab3x9K","url":"https://example.com/a"}
HTTP/1.1 302 Found
Location: https://example.com/a
```
## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` غایب است؛ DSN در pdo-factory به SQLite3 یا MariaDB (پورت 13306) تنظیم می‌شود.
- `php -S` تک‌نخی است؛ آمار hits زیر بار واقعی ممکن است از قلم بیفتد (بدون قفل ردیفی).
- Open Redirect: فقط http/https مجازند؛ URL ورودی هرگز بدون اعتبارسنجی در Location نمی‌رود.
- توکن ادمین از متغیر محیطی خوانده می‌شود؛ مقدار خالی یعنی endpoint آمار قفل است.
- این سرویس فقط JSON می‌دهد؛ هر خروجی HTML باید با `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` رندر شود.
- پردازش‌ها ephemeral اند؛ DB تنها منبع حقیقت است.
## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، random_bytes، hash_equals، Rate Limit)
- [ ] برخورد کد با retry محدود حل می‌شود
- [ ] آمار بازدید و endpoint محافظت‌شده آمار کار می‌کنند
## 10. منابع و ارجاعات (References)
- php.net — `random_bytes`: https://www.php.net/manual/en/function.random-bytes.php
- php.net — `hash_equals`: https://www.php.net/manual/en/function.hash-equals.php
- php.net — PDO Prepared Statements: https://www.php.net/manual/en/pdo.prepared-statements.php
