# R-01 — REST API از صفر با ADR

## 1. هدف (Purpose)
ساخت REST API کامل و امن با معماری ADR (Action–Domain–Responder) در PHP خالص: Routing، Controller، Validation، Response، Error Handling، Versioning در مسیر، Pagination/Filtering/Sorting و احراز هویت با Token — بدون هیچ فریم‌ورک.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با pdo؛ scaffoldها: `autoloader.php`، `router.php`، `request.php`، `response.php`، `validator.php`، `pdo-factory.php`، `error-handler.php`.
- MariaDB کاربر-فضا روی پورت 13306 یا کلاس SQLite3 — درایور `pdo_sqlite` در sandbox غایب است.
- اجرای همه‌چیز فقط با `bin/php` و `bin/php -S`.

## 3. مفهوم (Concept)
**Action** درخواست را می‌گیرد و ورودی را اعتبارسنجی می‌کند، **Domain** منطق و دسترسی داده را اجرا می‌کند (Repository + Prepared Statement) و **Responder** پاسخ JSON استاندارد می‌سازد. هر خطا با فرمت واحد `{error, code, details}` برمی‌گردد؛ Sort فقط از فهرست سفید ستون‌ها پذیرفته می‌شود تا SQL Injection ناممکن باشد و توکن فقط به‌صورت هش ذخیره و با `hash_equals` مقایسه می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | انتخاب |
| --- | --- | --- | --- |
| ADR کلاس‌محور | تست‌پذیر؛ جداسازی کامل نگرانی‌ها | فایل‌های بیشتر | ✅ |
| MVC سنتی | آشنا برای تیم‌های وب | لایه View در API بی‌معناست | ❌ |
| Closure در Router | سریع برای نمونه‌سازی | تست‌ناپذیر و بی‌نظم | ❌ |
| فریم‌ورک آماده | امکانات کامل | نقض سیاست صفر-وابستگی | ❌ |

## 5. طراحی (Design)
جریان: `Request → Router → Action → Domain(Repository/PDO) → Responder → Response`؛ مسیر ناشناخته به 404 و هر Exception به 500 با Handler واحد می‌رود. ساختار: `app/bootstrap.php`، `app/routes.php`، `app/domain/UserRepository.php`، `app/actions/UserListAction.php`، `app/actions/UserCreateAction.php`، `app/auth/TokenAuth.php` و `app/public/index.php` (Front Controller).

## 6. پیاده‌سازی (Implementation)

### گام ۱ — Bootstrap و بارگذاری scaffoldها
```php
<?php declare(strict_types=1); // app/bootstrap.php
foreach (['autoloader', 'error-handler', 'request', 'response', 'router', 'validator', 'pdo-factory'] as $s) {
    require __DIR__ . "/../../scaffolds/$s.php";
}
$pdo    = Pure\Db\PDOFactory::fromConfig([              // سندباکس: MariaDB کاربر-فضا روی پورت 13306
    'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306,
    'database' => 'app_db', 'username' => 'app', 'password' => 'app', 'charset' => 'utf8mb4',
]);
$router = new Pure\Http\Router();
```

### گام ۲ — Repository با Prepared Statement و Sorting امن
```php
<?php declare(strict_types=1); // app/domain/UserRepository.php
final class UserRepository
{
    public function __construct(private \PDO $pdo) {}
    public function search(string $q, int $limit, int $offset, string $sort): array
    {
        $allowed = ['id', 'name', 'created_at'];              // فهرست سفید ستون‌ها
        $col = in_array($sort, $allowed, true) ? $sort : 'id';
        $st = $this->pdo->prepare("SELECT id, name, created_at FROM users
             WHERE name LIKE :q ORDER BY $col LIMIT :l OFFSET :o");
        $st->execute(['q' => "%$q%", 'l' => $limit, 'o' => $offset]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }
    public function create(string $name, string $hash): int
    {
        $st = $this->pdo->prepare('INSERT INTO users (name, password_hash) VALUES (:n, :p)');
        $st->execute(['n' => $name, 'p' => $hash]);
        return (int) $this->pdo->lastInsertId();
    }
}
```

### گام ۳ — Actionهای فهرست (Pagination + Filtering) و ایجاد
```php
<?php declare(strict_types=1); // app/actions/UserListAction.php
final class UserListAction
{
    public function __construct(private UserRepository $repo, private Pure\Http\Request $req) {}
    public function __invoke(): Pure\Http\Response
    {
        $v = (new Pure\Validation\Validator())
            ->rules(['page' => 'int|min:1', 'q' => 'max:100']);   // query پراپرتی آرایه‌ای است
        if (!$v->validate($this->req->query)) return Pure\Http\Response::json(
            ['error' => 'invalid_query', 'details' => $v->errors()], 422);
        $page = max(1, $this->req->queryInt('page', 1));
        $rows = $this->repo->search($this->req->queryStr('q'), 20, ($page - 1) * 20,
            $this->req->queryStr('sort', 'id'));
        return Pure\Http\Response::json(
            ['data' => $rows, 'meta' => ['page' => $page, 'limit' => 20]]);
    }
}
```
```php
<?php declare(strict_types=1); // app/actions/UserCreateAction.php
final class UserCreateAction
{
    public function __construct(private UserRepository $repo, private Pure\Http\Request $req) {}
    public function __invoke(): Pure\Http\Response
    {
        $body = $this->req->json();
        $v = (new Pure\Validation\Validator())
            ->rules(['name' => 'required|max:80', 'password' => 'required|min:8']);
        if (!$v->validate($body)) return Pure\Http\Response::json(
            ['error' => 'validation_failed', 'details' => $v->errors()], 422);
        $id = $this->repo->create((string) $body['name'],
            password_hash((string) $body['password'], PASSWORD_ARGON2ID));
        return Pure\Http\Response::json(['data' => ['id' => $id]], 201);
    }
}
```

### گام ۴ — احراز هویت با Token (random_bytes + hash_equals)
```php
<?php declare(strict_types=1); // app/auth/TokenAuth.php
final class TokenAuth
{
    public static function issue(): string { return 'tkn_' . bin2hex(random_bytes(32)); }
    public static function check(?string $header, string $storedHash): bool
    {
        if ($header === null || !str_starts_with($header, 'Bearer ')) return false;
        return hash_equals($storedHash, hash('sha256', substr($header, 7)));
    }
}
```

### گام ۵ — Routes، 404 و Front Controller
```php
<?php declare(strict_types=1); // app/routes.php — نسخه‌بندی در مسیر
$router->get('/api/v1/users',  fn(): Pure\Http\Response => (new UserListAction($repo, $req))());
$router->post('/api/v1/users', fn(): Pure\Http\Response => (new UserCreateAction($repo, $req))());
$router->setNotFound(fn(): Pure\Http\Response =>
    Pure\Http\Response::json(['error' => 'not_found', 'code' => 'R01-404'], 404));
```
```php
<?php declare(strict_types=1); // app/public/index.php
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../routes.php';
$req = Pure\Http\Request::fromGlobals(); // ساخت از سوپرگلوبال‌ها
try { $res = $router->dispatch($req); }
catch (Throwable) { $res = Pure\Http\Response::json(['error' => 'internal_error', 'code' => 'R01-500'], 500); }
$res->send();
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t app/public
curl "localhost:8080/api/v1/users?page=1&q=ali&sort=name"
curl -X POST localhost:8080/api/v1/users -d '{"name":"علی","password":"secret123"}'
```
خروجی انتظاری GET: `{"data":[{"id":1,"name":"علی","created_at":"…"}],"meta":{"page":1,"limit":20}}`
اعتبارسنجی ناموفق → 422 با `{"error":"validation_failed","details":{"name":"required"}}`؛ مسیر ناشناخته → 404 با `code: R01-404`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` غایب است؛ از کلاس SQLite3 یا MariaDB کاربر-فضا روی پورت 13306 استفاده کنید.
- `php -S` تک‌نخی است؛ درخواست موازی و Timeout طولانی پشتیبانی نمی‌شود.
- پردازش‌ها ephemeral هستند؛ لاگ/فایل‌ها در مسیر پایدار نگه داشته شوند و دسترسی بیرونی فقط با تونل موقت؛ توکن‌ها هرگز در URL یا لاگ ظاهر نمی‌شوند.
- اجرای همه‌چیز فقط با bin/php؛ از eval/exec/shell_exec/system/passthru/proc_open/popen استفاده نشده است.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، ARGON2ID، hash_equals، random_bytes)
- [ ] Sort فقط از فهرست سفید ستون‌ها انجام می‌شود
- [ ] همه خطاها با فرمت واحد error/code/details برمی‌گردند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/book.pdo.php
- https://www.php.net/manual/en/function.password-hash.php
- https://www.php.net/manual/en/function.hash-equals.php
