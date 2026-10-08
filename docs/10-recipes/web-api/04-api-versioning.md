# R-04 — API Versioning

## 1. هدف (Purpose)
طراحی و پیاده‌سازی نسخه‌بندی API به دو روش (نسخه در URL و نسخه در Header)، مدیریت سازگاری بین نسخه‌ها، اعلام Deprecation با هدرهای استاندارد و تضمین قرارداد نسخه‌های قدیمی با تست قراردادی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+؛ scaffoldها: `autoloader.php`، `router.php`، `request.php`، `response.php`، `test-runner.php`؛ خواندن R-01 و نگه‌داشتن سیاست نسخه‌ها در Config توصیه می‌شود.

## 3. مفهوم (Concept)
دو استراتژی رایج: نسخه در مسیر (`/api/v1/users`) — صریح، کش‌پذیر و ساده — و نسخه در هدر (`Accept: application/vnd.pure.v2+json`) — URL پایدار اما کش و اشکال‌زدایی سخت‌تر. یک **VersionNegotiator** واحد نسخه را تشخیص می‌دهد (URL → Header → پیش‌فرض)، به نزدیک‌ترین نسخه پشتیبانی‌شده نگاشت می‌کند و برای نسخه‌های منسوخ هدرهای `Deprecation`/`Sunset`/`Link` می‌فرستد. قانون سازگاری: افزودن فیلد مجاز است؛ حذف یا تغییر معنای فیلد = نسخه جدید.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| روش | مزیت | عیب | انتخاب |
| --- | --- | --- | --- |
| نسخه در URL | ساده، کش‌پذیر، تست آسان | دو URL برای یک منبع | ✅ پیش‌فرض |
| نسخه در Header | URL پایدار و «تمیز» | کش/CDN نیاز به Vary: Accept دارد | ✅ override |
| Query (?v=2) | سریع برای آزمایش | کش را دور می‌زند؛ رسمی نیست | ❌ |
| نسخه بر اساس تاریخ | دقت بالا برای APIهای بزرگ | دردناک برای کلاینت‌ها | ❌ |

## 5. طراحی (Design)
جریان: `Request → VersionNegotiator (URL → Header → fallback latest) → VersionedHandler map[v] → Responder` و برای نسخه منسوخ: + هدرهای Deprecation/Sunset/Link. ساختار: `app/versioning/VersionFromUrl.php`، `VersionFromHeader.php`، `VersionNegotiator.php`، `VersionedHandler.php`، `DeprecationHeaders.php`، `app/handlers/UserGetV1.php`، `UserGetV2.php` و `app/tests/ContractTest.php`.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — تشخیص نسخه از URL و هدر Accept
```php
<?php declare(strict_types=1); // app/versioning/VersionFromUrl.php
final class VersionFromUrl
{
    public static function detect(string $path): ?int
    {
        return preg_match('#^/api/v(\d+)/#', $path, $m) === 1 ? max(1, min(9, (int) $m[1])) : null;
    }
}
```
```php
<?php declare(strict_types=1); // app/versioning/VersionFromHeader.php
final class VersionFromHeader
{
    public static function detect(?string $accept): ?int
    {
        return $accept !== null && preg_match('/application\/vnd\.pure\.v(\d+)\+json/', $accept, $m) === 1
            ? (int) $m[1] : null;
    }
}
```

### گام ۲ — Negotiator و نگاشت نسخه به Handler
```php
<?php declare(strict_types=1); // app/versioning/VersionNegotiator.php
final class VersionNegotiator
{
    public function __construct(
        private int $latest = 2,
        private array $supported = [1, 2],
        private array $deprecated = [1],
    ) {}

    public function resolve(string $path, ?string $accept): array
    {
        $v = VersionFromUrl::detect($path) ?? VersionFromHeader::detect($accept) ?? $this->latest;
        if (!in_array($v, $this->supported, true)) $v = $this->latest; // نسخه ناشناخته → آخرین پایدار
        return [$v, in_array($v, $this->deprecated, true)];
    }
}
```
```php
<?php declare(strict_types=1); // app/handlers/UserGetV1.php
final class UserGetV1
{
    public function __invoke(array $u): array { return ['id' => $u['id'], 'name' => $u['name']]; } // قرارداد flat
}
```
```php
<?php declare(strict_types=1); // app/handlers/UserGetV2.php
final class UserGetV2
{
    public function __invoke(array $u): array
    {
        return ['data' => ['id' => $u['id'], 'name' => $u['name']], 'links' => ['self' => '/users/' . $u['id']]];
    }
}
```
```php
<?php declare(strict_types=1); // app/versioning/VersionedHandler.php
final class VersionedHandler
{
    private array $map = [1 => UserGetV1::class, 2 => UserGetV2::class];
    public function for(int $v): callable { return [new ($this->map[$v] ?? $this->map[1])(), '__invoke']; }
}
```

### گام ۳ — Deprecation و Endpoint نسخه‌دار
```php
<?php declare(strict_types=1); // app/versioning/DeprecationHeaders.php
final class DeprecationHeaders
{
    public static function apply(Pure\Http\Response $res, int $v): Pure\Http\Response
    {
        if ($v !== 1) return $res;
        return $res->withHeader('Deprecation', 'true')
                   ->withHeader('Sunset', 'Wed, 31 Dec 2025 23:59:59 GMT')
                   ->withHeader('Link', '</api/v2/users>; rel="successor-version"');
    }
}
```
```php
<?php declare(strict_types=1); // app/routes.php
$req = Pure\Http\Request::fromGlobals(); // ساخت از سوپرگلوبال‌ها
$router->get('/api/v[1-9]/users/{id}', function (array $params) use ($req): Pure\Http\Response {
    [$v, $dep] = (new VersionNegotiator())->resolve($req->path, $req->header('Accept'));
    $shape = (new VersionedHandler())->for($v)(['id' => (int) $params['id'], 'name' => 'علی']); // در عمل از Repository
    $res   = Pure\Http\Response::json($shape, JSON_UNESCAPED_UNICODE);
    return $dep ? DeprecationHeaders::apply($res, $v) : $res;
});
```

### گام ۴ — تست قراردادی سازگاری
```php
<?php declare(strict_types=1); // app/tests/ContractTest.php
final class ContractTest extends Pure\Testing\TestCase
{
    public function testV1ContractFieldsNeverRemoved(): void
    {
        $shape = (new UserGetV1())(['id' => 7, 'name' => 'x']);
        $this->assertTrue(array_key_exists('id', $shape));   // قرارداد: id هرگز حذف نمی‌شود
        $this->assertTrue(array_key_exists('name', $shape)); // قرارداد: name هرگز حذف نمی‌شود
    }
    public function testUnknownVersionFallsBackToLatest(): void
    {
        $this->assertTrue((new VersionNegotiator())->resolve('/api/v9/users/1', null)[0] === 2);
    }
}
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t app/public
curl -i localhost:8080/api/v1/users/7
curl -i localhost:8080/api/users/7 -H "Accept: application/vnd.pure.v2+json"
bin/php app/tests/ContractTest.php
```
خروجی انتظاری v1: هدرهای `Deprecation: true` و `Sunset: …` با بدنه `{"id":7,"name":"علی"}`؛ v2: ساختار `data/links` بدون Sunset؛ تست‌ها: `OK (2 tests)`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- الگوی مسیر `/api/v[1-9]/users/{id}` باید با Regex در scaffold `router.php` هماهنگ باشد وگرنه 404 می‌گیرید؛ نسخه در Header بدون `Vary: Accept` پاسخ اشتباه کش می‌کند.
- `pdo_sqlite` غایب است؛ از کلاس SQLite3 یا MariaDB کاربر-فضا روی پورت 13306 استفاده کنید.
- `php -S` تک‌نخی است؛ تست‌های قراردادی متوالی اجرا شوند؛ پردازش‌ها ephemeral و دسترسی بیرونی فقط با تونل موقت؛ تاریخ Sunset در Config نه کد؛ اجرا فقط با bin/php.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (کپ نسخه 1..9، هدایت نسخه ناشناخته به latest، بدون ورودی نسخه در SQL)
- [ ] هدرهای Deprecation/Sunset/Link و تست قراردادی فیلدهای قدیمی فعال‌اند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.preg-match.php
- https://www.php.net/manual/en/function.header.php
