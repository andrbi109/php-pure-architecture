# R-02 — وب‌اپلیکیشن MVC خالص

## 1. هدف (Purpose)
ساخت وب‌اپلیکیشن کامل با MVC خالص در PHP: Front Controller، Router، Controller، View با Layout، Session، Flash، Form Builder و Auth — بدون هیچ کتابخانه خارجی.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+ با session و pdo؛ scaffoldها: `autoloader.php`، `router.php`، `request.php`، `response.php`، `session.php`، `csrf.php`، `view.php`، `pdo-factory.php`.
- MariaDB کاربر-فضا روی پورت 13306 یا کلاس SQLite3؛ اجرا فقط با `bin/php` و `bin/php -S`.

## 3. مفهوم (Concept)
همه درخواست‌ها به Front Controller (`index.php`) می‌رسند؛ Router کنترلر را پیدا می‌کند، Controller داده را از Model می‌خواند و به View می‌دهد که درون Layout رندر می‌شود. Flash پیام یک‌بارمصرفِ Session است و Form Builder توکن CSRF و بازپروری مقادیر را خودکار جاسازی می‌کند. هیچ خروجی HTML بدون `htmlspecialchars(…, ENT_QUOTES, 'UTF-8')` مجاز نیست و پس از ورود، `session_regenerate_id(true)` اجرا می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | انتخاب |
| --- | --- | --- | --- |
| MVC با View خالص PHP | بدون موتور قالب؛ سریع و شفاف | انضباط escaping لازم است | ✅ |
| موتور قالب (Twig و…) | autoescape داخلی | نقض سیاست صفر-وابستگی | ❌ |
| echo پراکنده در کنترلر | سریع برای هک | XSS تضمینی و بی‌نظمی | ❌ |

## 5. طراحی (Design)
جریان: `Browser → index.php (Front Controller) → Router → Controller → Model(PDO) → View(Layout+Template) → Response`. ساختار: `app/bootstrap.php`، `app/models/UserModel.php`، `app/controllers/UserController.php`، `app/support/FormBuilder.php`، `app/support/Auth.php`، `app/views/layout.php`، `app/views/users/list.php` و `app/public/index.php`.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — Bootstrap و شروع Session
```php
<?php declare(strict_types=1); // app/bootstrap.php
foreach (['autoloader', 'request', 'response', 'router', 'session', 'csrf', 'view', 'pdo-factory'] as $s) {
    require __DIR__ . "/../../scaffolds/$s.php";
}
// Session/Csrf/View کلاس‌های instance هستند (سندهای C-23/S-24/C-33) — یک‌بار در bootstrap ساخته و تزریق می‌شوند
$session = (new Pure\Security\Session())->start(['cookie_httponly' => '1', 'cookie_samesite' => 'Lax']);
$csrf = new Pure\Security\Csrf((string) getenv('APP_SECRET'), $session); // توکن HMAC-signed
$view = new Pure\Web\View(__DIR__ . '/views');
$pdo = Pure\Db\PDOFactory::fromConfig([ // سندباکس: MariaDB کاربر-فضا روی پورت 13306
    'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13306,
    'database' => 'app_db', 'username' => 'app', 'password' => 'app', 'charset' => 'utf8mb4',
]);
```

### گام ۲ — Model و Controller
```php
<?php declare(strict_types=1); // app/models/UserModel.php
final class UserModel
{
    public function __construct(private \PDO $pdo) {}
    public function all(int $limit = 50): array
    {
        $st = $this->pdo->prepare('SELECT id, name, email FROM users ORDER BY id DESC LIMIT :l');
        $st->execute(['l' => $limit]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }
    public function findByEmail(string $email): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM users WHERE email = :e LIMIT 1');
        $st->execute(['e' => $email]);
        return $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    }
}
```
```php
<?php declare(strict_types=1); // app/controllers/UserController.php
final class UserController
{
    public function __construct(private UserModel $model, private Pure\Http\Request $req,
        private Pure\Security\Csrf $csrf, private Pure\Security\Session $session, private Pure\Web\View $view) {}
    public function list(): Pure\Http\Response
    { return Pure\Http\Response::html($this->view->render('users/list.php', ['users' => $this->model->all(), 'session' => $this->session], 'layout.php')); }
    public function save(): Pure\Http\Response
    {
        if (!$this->csrf->validate($this->req->postStr('_csrf'))) { // API واقعی Csrf: validate()/requireValid() (سند S-24)
            return Pure\Http\Response::html('توکن CSRF نامعتبر است', 419);
        }
        $name = htmlspecialchars(trim($this->req->postStr('name')), ENT_QUOTES, 'UTF-8');
        $this->session->flash($name === '' ? 'err' : 'ok', $name === '' ? 'نام الزامی است' : 'کاربر ذخیره شد');
        return Pure\Http\Response::redirect('/users');
    }
}
```

### گام ۳ — View، FormBuilder و Auth
```php
<?php declare(strict_types=1); // app/views/layout.php ?>
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">
<title><?= htmlspecialchars($title ?? 'اپلیکیشن', ENT_QUOTES, 'UTF-8') ?></title></head><body>
<?php if (($m = ($session ?? null)?->flash('ok')) !== null): ?>
  <div class="alert"><?= htmlspecialchars($m, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?><main><?= $content ?></main></body></html>
<?php /* app/views/users/list.php */ ?>
<ul>
<?php foreach (($users ?? []) as $u): ?>
  <li><?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?></li>
<?php endforeach; ?></ul>
```
```php
<?php declare(strict_types=1); // app/support/FormBuilder.php
final class FormBuilder
{
    public static function open(string $action, Pure\Security\Csrf $csrf): string
    {
        $t = $csrf->token(); // توکن از instance تزریق‌شده (سند S-24)
        return '<form method="post" action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '">'
             . '<input type="hidden" name="_csrf" value="' . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . '">';
    }
    public static function text(string $name, string $label, string $old = ''): string
    {
        return '<label>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</label>'
             . '<input name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" value="' . htmlspecialchars($old, ENT_QUOTES, 'UTF-8') . '">';
    }
}
```
```php
<?php declare(strict_types=1); // app/support/Auth.php
final class Auth
{
    public function __construct(private UserModel $model, private Pure\Security\Session $session) {}
    public function login(string $email, string $password): bool
    {
        $u = $this->model->findByEmail($email);
        if ($u !== null && password_verify($password, $u['password_hash'])) {
            $this->session->regenerate();             // ضد Session Fixation (سند C-23)
            $this->session->set('uid', (int) $u['id']);
            return true;
        }
        usleep(random_int(50_000, 150_000));          // یکنواخت‌سازی زمان پاسخ
        return false;
    }
}
```

### گام ۴ — Routes و Front Controller
```php
<?php declare(strict_types=1); // app/public/index.php
require __DIR__ . '/../bootstrap.php';
$req  = Pure\Http\Request::fromGlobals(); // ساخت از سوپرگلوبال‌ها
$ctrl = new UserController(new UserModel($pdo), $req, $csrf, $session, $view);
$router = new Pure\Http\Router();
$router->get('/users',  fn(): Pure\Http\Response => $ctrl->list());
$router->post('/users', fn(): Pure\Http\Response => $ctrl->save());
// API واقعی Router: match (سند C-04) — dispatch وجود ندارد؛ 404/405 دستی
$match = $router->match($req->method, $req->path);
$response = match (true) {
    $match === null => Pure\Http\Response::html('یافت نشد', 404),
    $match === 'method_not_allowed' => Pure\Http\Response::html('متد مجاز نیست', 405),
    default => ($match[0]->handler)($match[1]),
};
try { $response->send(); }
catch (Throwable) { Pure\Http\Response::html('خطای داخلی سرور', 500)->send(); }
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t app/public
curl localhost:8080/users
curl -X POST localhost:8080/users -d "name=علی&_csrf=نامعتبر"
```
خروجی انتظاری `GET /users`: صفحه RTL فارسی با `<li>علی — ali@example.com</li>`؛ ارسال با CSRF غلط → کد 419؛ Flash پس از ذخیره موفق یک‌بار نمایش و سپس حذف می‌شود.

## 8. محدودیت‌ها و هشدارها (Limitations)
- `pdo_sqlite` غایب است؛ از کلاس SQLite3 یا MariaDB کاربر-فضا روی پورت 13306 استفاده کنید.
- `php -S` تک‌نخی است؛ مناسب دمو تک‌کاربره نه بار همزمان.
- پردازش‌ها ephemeral هستند؛ فایل‌های Session را در مسیر پایدار پروژه ذخیره کنید.
- دسترسی بیرونی فقط با تونل موقت؛ Cookie با HttpOnly و SameSite=Lax؛ اجرا فقط با bin/php و بدون eval/exec/shell_exec/system/passthru/proc_open/popen.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Prepared Statement، htmlspecialchars ENT_QUOTES، CSRF، ARGON2ID، session_regenerate_id)
- [ ] همه خروجی‌های View از escaping امن عبور می‌کنند و Flash پس از یک بار نمایش حذف می‌شود

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.htmlspecialchars.php
- https://www.php.net/manual/en/function.session-regenerate-id.php
- https://www.php.net/manual/en/function.password-verify.php
