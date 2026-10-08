<?php

declare(strict_types=1);

/**
 * tests/smoke-test.php — تست دود مخزن: سلامت scaffolds و ابزارها
 * اجرا: bin/php tests/smoke-test.php
 * خروجی: PASS/FAIL هر بخش + exit code غیرصفر در صورت شکست.
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function section(string $name, callable $fn): void
{
    global $pass, $fail;
    try {
        $fn();
        $pass++;
        echo "  PASS  {$name}\n";
    } catch (\Throwable $e) {
        $fail++;
        echo "  FAIL  {$name} — " . $e->getMessage() . "\n";
    }
}
function expect(bool $cond, string $msg): void
{
    if (!$cond) { throw new RuntimeException($msg); }
}

echo "[smoke] PHP " . PHP_VERSION . " (" . PHP_SAPI . ")\n";

// ---------- ۱) Autoloader ----------
require $root . '/scaffolds/autoloader.php';
section('Autoloader::register + بارگذاری کلاس Pure', function () use ($root): void {
    Pure\Autoload\Autoloader::register([
        'Pure\\' => $root . '/scaffolds/_not_exists',
    ]);
    // کلاس‌ها را مستقیم require می‌کنیم (فایل‌ها با نام کلاس یکی نیستند)
    foreach (['router', 'request', 'response', 'pipeline', 'validator', 'config', 'container'] as $s) {
        expect(is_file($root . "/scaffolds/{$s}.php"), "scaffold {$s}.php missing");
        require_once $root . "/scaffolds/{$s}.php";
    }
    expect(class_exists('Pure\Http\Router'), 'Pure\Http\Router not loaded');
    expect(class_exists('Pure\Http\Request'), 'Pure\Http\Request not loaded');
});

// ---------- ۲) Router ----------
section('Router: match + params + reverse url', function (): void {
    $r = new Pure\Http\Router();
    $r->get('/users/{id}', 'h_user', 'user.show');
    $r->get('/users/{id}/files/{path:*}', 'h_file');
    $m = $r->match('GET', '/users/42');
    expect(is_array($m), 'route /users/42 should match');
    [$route, $params] = $m;
    expect($params['id'] === '42', 'param id wrong');
    $m2 = $r->match('GET', '/users/7/files/a/b/c.png');
    expect(is_array($m2) && $m2[1]['path'] === 'a/b/c.png', 'greedy param failed');
    expect($r->match('POST', '/users/42') === 'method_not_allowed', '405 failed');
    expect($r->match('GET', '/nope') === null, '404 failed');
    expect($r->url('user.show', ['id' => 9]) === '/users/9', 'reverse url failed');
});

// ---------- ۳) Request/Response ----------
section('Request::create + Response::json/html/redirect', function (): void {
    $req = Pure\Http\Request::create('GET', '/x', ['query' => ['q' => '1'], 'headers' => ['Accept' => 'application/json']]);
    expect($req->queryInt('q') === 1, 'queryInt failed');
    expect($req->wantsJson(), 'wantsJson failed');
    $res = Pure\Http\Response::json(['ok' => true], 201);
    expect($res->status() === 201, 'json status failed');
    expect(str_contains($res->body(), '"ok":true'), 'json body failed');
    $red = Pure\Http\Response::redirect('/home', 301);
    expect($red->status() === 301, 'redirect failed');
    // Header Injection باید رد شود
    $threw = false;
    try { Pure\Http\Response::redirect("/x\r\nEvil: 1"); } catch (\InvalidArgumentException) { $threw = true; }
    expect($threw, 'header injection not rejected');
});

// ---------- ۴) Pipeline ----------
section('Pipeline: ترتیب middleware + short-circuit', function (): void {
    $p = new Pure\Http\MiddlewarePipeline();
    $p->pipe(function ($req, $next) {
        if ($req->path === '/blocked') {
            return Pure\Http\Response::json(['blocked' => true], 403); // short-circuit
        }
        $res = $next($req);
        return $res->withHeader('X-Outer', '1');
    });
    $res1 = $p->handle(Pure\Http\Request::create('GET', '/ok'), fn () => Pure\Http\Response::text('done'));
    expect($res1->header('X-Outer') === '1', 'middleware chain order failed');
    $res2 = $p->handle(Pure\Http\Request::create('GET', '/blocked'), fn () => Pure\Http\Response::text('never'));
    expect($res2->status() === 403, 'short-circuit failed');
});

// ---------- ۵) Container + Validator + Config ----------
section('Container autowiring + Validator + Config', function (): void {
    class DepForSmoke { public function hi(): string { return 'hi'; } }
    class SvcForSmoke {
        public function __construct(public readonly DepForSmoke $dep) {}
        public function run(): string { return $this->dep->hi() . '!'; }
    }
    $c = new Pure\Core\Container();
    expect($c->get(SvcForSmoke::class)->run() === 'hi!', 'autowire failed');

    $v = new Pure\Validation\Validator();
    $v->rules(['email' => 'required|email', 'age' => 'required|int|min:1']);
    expect($v->validate(['email' => 'a@b.ir', 'age' => 30]), 'validator should pass');
    expect($v->fails() === false, 'fails should be false');
    expect(!$v->validate(['email' => 'bad', 'age' => -5]) && $v->errors() !== [], 'validator should fail');

    $cfg = new Pure\Core\Config();
    $cfg->set('db.host', '127.0.0.1');
    expect($cfg->get('db.host') === '127.0.0.1', 'dot-notation failed');
});

// ---------- ۶) QueryBuilder (بدون اجرا) ----------
section('QueryBuilder build امن', function () use ($root): void {
    require_once $root . '/scaffolds/query-builder.php';
    // PDO فقط برای سازنده لازم است؛ بدون اتصال با null-safe تمرین نمی‌شود، پس یک PDO sqlite/حافظه اگر موجود بود:
    if (extension_loaded('pdo_sqlite')) {
        $pdo = new PDO('sqlite::memory:');
    } elseif (class_exists('SQLite3')) {
        // بدون PDO: فقط ساخت SQL را با PDOFake چک می‌کنیم
        $pdo = new class () extends PDO {
            public function __construct() {}
            public function prepare(string $q, array $o = []): PDOStatement|false { return false; }
        };
    } else {
        echo "      (skip: no pdo/sqlite3)\n";
        return;
    }
    $qb = (new Pure\Db\QueryBuilder($pdo))->table('users')->select('id', 'name')->where('age', '>', 18)->orderBy('id', 'DESC')->limit(10);
    [$sql, $b] = $qb->build();
    expect(str_contains($sql, 'LIMIT 10'), 'limit failed');
    expect($b === [18], 'bindings failed');
    $threw = false;
    try { (new Pure\Db\QueryBuilder($pdo))->table('users; DROP TABLE x'); } catch (\InvalidArgumentException) { $threw = true; }
    expect($threw, 'table injection not rejected');
});

// ---------- ۷) Crypto (sodium) ----------
if (extension_loaded('sodium')) {
    section('Crypto: secretbox + HMAC roundtrip', function () use ($root): void {
        require_once $root . '/scaffolds/crypto.php';
        $key = random_bytes(32);
        $c = new Pure\Security\Crypto($key);
        $enc = $c->encrypt('سلام محرمانه');
        expect($c->decrypt($enc) === 'سلام محرمانه', 'secretbox roundtrip failed');
        $signed = $c->hmacSign('payload-data');
        expect($c->hmacVerify($signed) === 'payload-data', 'hmac roundtrip failed');
        expect($c->hmacVerify($signed . 'x') === null, 'tampered sig accepted!');
    });
} else {
    echo "  SKIP  Crypto (sodium not loaded)\n";
}

// ---------- ۸) Cache + Logger ----------
section('FileCache remember/TTL + Logger خطاگزینی', function () use ($root): void {
    require_once $root . '/scaffolds/cache.php';
    require_once $root . '/scaffolds/logger.php';
    $dir = sys_get_temp_dir() . '/pure-cache-' . bin2hex(random_bytes(4));
    $cache = new Pure\Infra\FileCache($dir, 60);
    $n = 0;
    $val = $cache->remember('k', 60, function () use (&$n) { $n++; return ['x' => 1]; });
    $cache->remember('k', 60, function () use (&$n) { $n++; return 2; });
    expect($n === 1 && $val === ['x' => 1], 'remember cache failed');
    $cache->delete('k');
    expect($cache->get('k') === null, 'cache delete failed');

    $log = $dir . '/app.log';
    $logger = new Pure\Logging\Logger($log, 0);
    $logger->info("safe\nmessage", ['user' => "ali\x01bad"]);
    $content = (string) file_get_contents($log);
    expect(!str_contains($content, "\x01"), 'log injection control char leaked');
    expect(str_contains($content, '"level":"info"'), 'log json format failed');
});

// ---------- ۹) RateLimiter ----------
section('RateLimiter tooManyAttempts', function () use ($root): void {
    require_once $root . '/scaffolds/rate-limiter.php';
    $rl = new Pure\Security\RateLimiter(2, 60);
    expect(!$rl->tooManyAttempts('k1'), 'first attempt blocked');
    expect(!$rl->tooManyAttempts('k1'), 'second attempt blocked');
    expect($rl->tooManyAttempts('k1'), 'third attempt should be blocked');
    expect($rl->remaining('k1') === 0, 'remaining wrong');
});

// ---------- ۱۰) TestRunner خودش ----------
section('TestRunner: detect tests', function () use ($root): void {
    expect(is_file($root . '/scripts/test-runner.php'), 'scripts/test-runner.php missing');
    expect(is_file($root . '/scaffolds/test-runner.php'), 'scaffolds/test-runner.php missing');
});

// ---------- ۱۱) Regression F7: FileCache flushPrefix واقعاً حذف می‌کند ----------
section('FileCache flushPrefix انتخابی (رفع F7)', function () use ($root): void {
    require_once $root . '/scaffolds/cache.php';
    $dir = sys_get_temp_dir() . '/pure-cache-f7-' . bin2hex(random_bytes(4));
    $cache = new Pure\Infra\FileCache($dir, 60);
    $cache->set('user:1', 'a');
    $cache->set('user:2', 'b');
    $cache->set('other:3', 'c');
    $n = $cache->flushPrefix('user:');
    expect($n === 2, "flushPrefix expected 2, got {$n}");
    expect($cache->get('user:1') === null, 'user:1 should be flushed');
    expect($cache->get('other:3') === 'c', 'other:3 must survive');
});

// ---------- ۱۲) Regression F8: autowire پارامتر بدون‌تایپِ دارای مقدار پیش‌فرض ----------
section('Container autowire با default بدون‌تایپ (رفع F8)', function (): void {
    class SvcDefaultForSmoke {
        public function __construct(public readonly string $name = 'default-name') {}
    }
    $c = new Pure\Core\Container();
    expect($c->get(SvcDefaultForSmoke::class)->name === 'default-name', 'untyped default param must resolve');
});

// ---------- ۱۳) Regression F15: QueryBuilder whitelist سخت ----------
section('QueryBuilder whitelist column/expression (رفع F15)', function () use ($root): void {
    require_once $root . '/scaffolds/query-builder.php';
    $pdo = new class () extends PDO {
        public function __construct() {}
        public function prepare(string $q, array $o = []): PDOStatement|false { return false; }
    };
    // نام ستون با OR تزریق‌شده باید رد شود (قبلاً از blacklist می‌گذشت)
    $threw = false;
    try { (new Pure\Db\QueryBuilder($pdo))->table('t')->where('1=1 OR 1=1', '=', 1); } catch (\InvalidArgumentException) { $threw = true; }
    expect($threw, 'OR injection in column passed whitelist!');
    // whereRaw با SELECT/کامنت باید رد شود
    $threw2 = false;
    try { (new Pure\Db\QueryBuilder($pdo))->table('t')->whereRaw('1=1 -- comment'); } catch (\InvalidArgumentException) { $threw2 = true; }
    expect($threw2, 'whereRaw comment injection passed!');
    // عبارت aggregate ثابت مسیر expression را دارد
    [$sql] = (new Pure\Db\QueryBuilder($pdo))->table('t')->select('COUNT(*) AS c')->where('status', '=', 'a')->build();
    expect(str_contains($sql, 'COUNT(*) AS c'), 'aggregate expression failed');
});

// ---------- ۱۴) Regression F16: FileRateLimiter قفل-اول + remaining/retryAfter ----------
section('FileRateLimiter lock-first + remaining/retryAfter (رفع F16)', function () use ($root): void {
    require_once $root . '/scaffolds/rate-limiter.php';
    $dir = sys_get_temp_dir() . '/pure-rl-f16-' . bin2hex(random_bytes(4));
    $rl = new Pure\Security\FileRateLimiter($dir, 2, 60);
    expect($rl->remaining('k') === 2, 'initial remaining wrong');
    expect(!$rl->tooManyAttempts('k'), '1st should pass');
    expect(!$rl->tooManyAttempts('k'), '2nd should pass');
    expect($rl->tooManyAttempts('k'), '3rd should be blocked');
    expect($rl->remaining('k') === 0, 'remaining after block wrong');
    expect($rl->retryAfter('k') > 0 && $rl->retryAfter('k') <= 60, 'retryAfter out of range');
    $rl->clear('k');
    expect($rl->remaining('k') === 2, 'clear failed');
});

// ---------- ۱۵) F12/F17: CsrfMiddleware + SecurityHeadersMiddleware کامل ----------
section('CsrfMiddleware 419/pass + SecurityHeaders ۶ هدر (رفع F12/F17)', function () use ($root): void {
    require_once $root . '/scaffolds/pipeline.php';
    $p = new Pure\Http\MiddlewarePipeline();
    $p->pipe(new Pure\Http\CsrfMiddleware(static fn (): ?string => 'tok-123'));
    $p->pipe(static fn ($req, $next) => $next($req));
    $res = $p->handle(Pure\Http\Request::create('POST', '/api', ['post' => ['_csrf' => 'wrong']]), fn () => Pure\Http\Response::text('no'));
    expect($res->status() === 419, 'invalid csrf must be 419');
    $resOk = $p->handle(Pure\Http\Request::create('POST', '/api', ['post' => ['_csrf' => 'tok-123']]), fn () => Pure\Http\Response::text('ok'));
    expect($resOk->status() === 200, 'valid csrf must pass');
    $resGet = $p->handle(Pure\Http\Request::create('GET', '/api'), fn () => Pure\Http\Response::text('ok'));
    expect($resGet->status() === 200, 'GET must pass csrf');
    // بدون credential محیطی (provider null) — POST عبور می‌کند (OWASP)
    $p2 = new Pure\Http\MiddlewarePipeline();
    $p2->pipe(new Pure\Http\CsrfMiddleware(static fn (): ?string => null));
    $res3 = $p2->handle(Pure\Http\Request::create('POST', '/api'), fn () => Pure\Http\Response::text('ok'));
    expect($res3->status() === 200, 'no-session POST must pass (no ambient credential)');
    // هدرها: CSP اضافه شد (F17)
    $sh = (new Pure\Http\SecurityHeadersMiddleware())->handle(
        Pure\Http\Request::create('GET', '/'),
        fn () => Pure\Http\Response::text('x')
    );
    expect($sh->header('Content-Security-Policy') !== null, 'CSP header missing (F17)');
    expect($sh->header('Strict-Transport-Security') === null, 'HSTS must NOT be on plain http');
});

// ---------- ۱۶) F14: Totp recovery ARGON2ID + verify period ----------
section('Totp recovery ARGON2ID + verify($period) (رفع F14)', function () use ($root): void {
    require_once $root . '/scaffolds/totp.php';
    $code = 'ab12cd34';
    $hash = Pure\Auth\Totp::hashRecoveryCode($code);
    expect(str_starts_with($hash, '$argon2id$'), 'recovery hash must be ARGON2ID');
    expect(Pure\Auth\Totp::verifyRecoveryCode($code, $hash), 'recovery verify failed');
    expect(!Pure\Auth\Totp::verifyRecoveryCode('zzzz9999', $hash), 'wrong recovery code accepted');
    // roundtrip کد TOTP با period غیرپیش‌فرض
    $secret = Pure\Auth\Totp::generateSecret();
    $c60 = Pure\Auth\Totp::code($secret, 1_700_000_000, 60);
    expect(Pure\Auth\Totp::verify($secret, $c60, 1_700_000_010, 1, 60), 'verify with period=60 failed');
});

// ---------- ۱۷) F13: HttpClient مسدودسازی scheme ناامن ----------
section('HttpClient scheme block file:// (رفع F13)', function () use ($root): void {
    require_once $root . '/scaffolds/http-client.php';
    $hc = new Pure\Http\HttpClient();
    $threw = false;
    try { $hc->get('file:///etc/passwd'); } catch (\RuntimeException) { $threw = true; }
    expect($threw, 'file:// scheme must be blocked');
});

// ---------- ۱۸) F22: تست معماری — namespace فقط Pure/App/Tests ----------
section('تست معماری: namespace فقط Pure/App/Tests (رفع F22)', function () use ($root): void {
    $allowedTop = ['Pure', 'App', 'Tests', 'PurePHP', 'Skill', 'Scaffold'];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $checked = 0;
    foreach ($it as $f) {
        if (!$f->isFile() || !str_ends_with($f->getFilename(), '.php')) { continue; }
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        if (str_contains($rel, '/bin/') || str_contains($rel, '/opt/') || str_contains($rel, '/data/') || str_contains($rel, '/var/')) { continue; }
        $code = (string) file_get_contents($f->getPathname());
        if (preg_match('/^namespace\s+([\w\\\\]+);/m', $code, $m)) {
            $top = explode('\\', $m[1])[0];
            expect(in_array($top, $allowedTop, true), "namespace خارجی در {$rel}: {$m[1]}");
            $checked++;
        }
    }
    expect($checked > 20, "تست معماری namespace: فقط {$checked} فایل namespaceدار دیده شد — sweep خراب است");
});

// ---------- ۱۹) Regression N1: socket با file_exists نه is_file ----------
section('db-connection.php: file_exists برای Unix socket (رفع N1؛ رفع M1 منطق را به این فایل برد)', function () use ($root): void {
    // رفع M1 (نقد v1.2.0): منطق اتصال از routes.php به db-connection.php منتقل شد؛
    // این گارد باید فایل واقعیِ میزبان منطق را بپرسد نه مسیر قدیمی (درس F19: گارد باید سؤال درست بپرسد)
    $dbc = (string) file_get_contents($root . '/examples/skeleton-project/src/db-connection.php');
    expect(str_contains($dbc, 'file_exists($candidate)'), 'db-connection.php must use file_exists($candidate) — is_file on socket is always false (N1/M1)');
    expect(!preg_match('/is_file\(\$sock\)/', $dbc), 'is_file($sock) must be gone from db-connection.php (N1)');
    $routes = (string) file_get_contents($root . '/examples/skeleton-project/src/routes.php');
    expect(!preg_match('/is_file\(\$sock\)/', $routes), 'is_file($sock) must be gone from routes.php too (N1/M1)');
});
section('probe رفتاری: is_file روی Unix socket واقعی false برمی‌گرداند (رفع N1)', function (): void {
    if (!extension_loaded('sockets')) { echo "      (skip: ext/sockets)\n"; return; }
    $path = sys_get_temp_dir() . '/itest-sock-' . bin2hex(random_bytes(4)) . '.sock';
    $srv = socket_create(AF_UNIX, SOCK_STREAM, 0);
    expect($srv !== false, 'socket_create failed');
    expect(@socket_bind($srv, $path), 'socket_bind failed: ' . socket_strerror(socket_last_error($srv)));
    socket_listen($srv, 1);
    expect(!is_file($path), 'is_file روی socket باید false باشد — دقیقاً همان باگ N1');
    expect(file_exists($path), 'file_exists روی socket باید true باشد');
    socket_close($srv);
    @unlink($path);
});

// ---------- ۲۰) Regression N2: PDOFactory وندرشده‌ی اسکلت ----------
section('PDOFactory وندرشده‌ی اسکلت هم‌منبع با scaffold (رفع N2)', function () use ($root): void {
    $w = $root . '/examples/skeleton-project/src/Pure/Db/PDOFactory.php';
    expect(is_file($w), 'skeleton PDOFactory.php missing (N2: قبلاً routes.php کلاس غایب را صدا می‌زد و catch آن را می‌بلعید)');
    expect(md5_file($w) === md5_file($root . '/scaffolds/pdo-factory.php'), 'skeleton PDOFactory drift from scaffold (N2)');
});

// ---------- ۲۱) Regression N3: dehydrate mapping snake_case ----------
section('UserRepository::dehydrate — mapping snake_case (رفع N3)', function () use ($root): void {
    // کپی‌های اسکلت بارگذاری می‌شوند (scaffoldهای Db در smoke بارگذاری نشده‌اند — بدون تداخل)
    require_once $root . '/examples/skeleton-project/src/Pure/Db/EntityHydrator.php';
    require_once $root . '/examples/skeleton-project/src/Pure/Db/EntityRepository.php';
    require_once $root . '/examples/skeleton-project/src/App/Models/UserStatus.php';
    require_once $root . '/examples/skeleton-project/src/App/Models/User.php';
    require_once $root . '/examples/skeleton-project/src/App/Repositories/UserRepository.php';
    $pdo = new class () extends PDO {
        public function __construct() {}
        public function prepare(string $q, array $o = []): PDOStatement|false { return false; }
    };
    $repo = new App\Repositories\UserRepository($pdo);
    $m = new ReflectionMethod($repo, 'dehydrate');
    $m->setAccessible(true);
    $data = $m->invoke($repo, new App\Models\User(name: 'علی', email: 'a@b.test', status: App\Models\UserStatus::Active));
    expect(array_keys($data) === ['name', 'email', 'status', 'created_at'], 'mapping keys wrong: ' . implode(',', array_keys($data)));
    expect(!array_key_exists('createdAt', $data), 'camelCase leaked — همان باگ N3: Unknown column createdAt');
    expect($data['created_at'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $data['created_at']) === 1, 'created_at format wrong');
    expect($data['status'] === 'active', 'enum value not used in mapping');
    // مسیر update هم از همان mapping می‌گذرد (قبلاً $data ساخته و دور ریخته می‌شد)
    $src = (string) file_get_contents($root . '/examples/skeleton-project/src/App/Repositories/UserRepository.php');
    expect(str_contains($src, '$this->dehydrate($user)'), 'save() must route update/insert through single mapping (N3)');
});

// ---------- ۲۲) Regression N4: HEAD fallback + Allow + 404/405 در pipeline ----------
section('Router HEAD→GET fallback + allowedMethodsFor (رفع N4)', function (): void {
    $r = new Pure\Http\Router();
    $r->get('/x', 'h1');
    $r->post('/x', 'h2');
    expect(is_array($r->match('HEAD', '/x')), 'HEAD باید به GET fallback کند (N4)');
    expect($r->match('HEAD', '/nope') === null, 'HEAD مسیر ناشناس → 404');
    $am = $r->allowedMethodsFor('/x');
    expect(in_array('GET', $am, true) && in_array('POST', $am, true) && in_array('HEAD', $am, true), 'allowedMethodsFor wrong: ' . implode(',', $am));
});
section('404/405 از pipeline + HEAD strip + X-Powered-By + APP_DEBUG + N9 (رفع N4/N5/N8/N9)', function () use ($root): void {
    $pipe = (string) file_get_contents($root . '/scaffolds/pipeline.php');
    expect(str_contains($pipe, "header_remove('X-Powered-By')"), 'X-Powered-By removal missing (N5)');
    $resp = (string) file_get_contents($root . '/scaffolds/response.php');
    expect(str_contains($resp, "REQUEST_METHOD'] ?? '') === 'HEAD'"), 'HEAD body strip missing (N4)');
    $idx = (string) file_get_contents($root . '/examples/skeleton-project/public/index.php');
    expect(str_contains($idx, '$pipeline->handle($request, $httpError)'), '404/405 must go through pipeline (N4)');
    expect(str_contains($idx, "allowedMethodsFor"), '405 must send Allow header (N4)');
    expect(str_contains($idx, "getenv('APP_DEBUG')"), 'ErrorHandler debug must come from env (N8)');
    expect(str_contains($idx, 'bin2hex(random_bytes(32))'), 'CSRF provider generate-on-first-request missing (N9)');
});

// ---------- ۲۳) Regression N6: mariadb-start.sh readiness واقعی + provisioning ----------
section('mariadb-start.sh: readiness SELECT 1 + idempotent provisioning (رفع N6)', function () use ($root): void {
    $s = (string) file_get_contents($root . '/scripts/mariadb-start.sh');
    expect(str_contains($s, "-e 'SELECT 1'"), 'readiness must be real SQL (SELECT 1), not ping (N6)');
    expect(str_contains($s, 'CREATE USER IF NOT EXISTS'), 'user provisioning missing (N6)');
    expect(str_contains($s, 'CREATE DATABASE IF NOT EXISTS'), 'db provisioning missing (N6)');
    expect(str_contains($s, 'unix_socket'), 'provisioning must use unix_socket auth (N6)');
    // فقط کد اجرایی، بدون کامنت‌ها (کامنت آموزشی «ping توخالی» باید بماند)
    $code = (string) preg_replace('/^\s*#.*$/m', '', $s);
    expect(str_contains($code, 'mariadb-admin') === false, 'ping-based readiness must be gone (N6)');
});

// ---------- ۲۴) Regression N7 + درگاه ۷ ----------
section('docs-api-check لایه‌ی whitelist بازتابی + درگاه انتگراسیون (رفع N7، فاز ۲)', function () use ($root): void {
    $s = (string) file_get_contents($root . '/tests/docs-api-check.php');
    expect(str_contains($s, 'ReflectionClass'), 'reflective whitelist missing (N7)');
    expect(str_contains($s, 'whitelist_unknown_class') && str_contains($s, 'whitelist_instance_called_statically'), 'whitelist violation kinds missing (N7)');
    expect(is_file($root . '/tests/integration-test.php') && is_file($root . '/tests/integration-test.sh'), 'integration gate (درگاه ۷) missing');
});

// ---------- ۲۵) Regression M1: مسیر socket اسکلت به ریشه‌ی مخزن می‌رسد ----------
section('رفع M1: کاندیدهای socket اسکلت + MARIADB_SOCK + انتقال به db-connection.php', function () use ($root): void {
    require_once $root . '/examples/skeleton-project/src/db-connection.php';
    $cands = mariadbSocketCandidates();
    expect(($cands[0] ?? '') === $root . '/opt/mariadb/mysql.sock', 'کاندید اول باید socket ریشه‌ی مخزن باشد (M1) — got: ' . ($cands[0] ?? '—'));
    expect(count($cands) >= 3, 'کاندیدهای fallback کافی نیست (M1)');
    $routes = (string) file_get_contents($root . '/examples/skeleton-project/src/routes.php');
    expect(!str_contains($routes, "'/../opt/mariadb/mysql.sock'"), 'مسیر غلط قدیمی در routes.php باقی است (M1)');
    expect(str_contains($routes, 'db-connection.php'), 'routes.php باید از db-connection.php استفاده کند (M1)');
    $dbc = (string) file_get_contents($root . '/examples/skeleton-project/src/db-connection.php');
    expect(str_contains($dbc, "getenv('MARIADB_SOCK')"), 'env override MARIADB_SOCK missing (M1)');
    expect(str_contains($dbc, 'file_exists($candidate)'), 'رفع N1 (file_exists نه is_file) باید حفظ شده باشد (M1)');
    expect(is_file($root . '/examples/skeleton-project/.env.example'), '.env.example اسکلت missing (فاز ۳ نقد v1.2.0)');
});

// ---------- ۲۶) Regression M5: ErrorHandler دایرکتوری لاگ را می‌سازد ----------
section('رفع M5: ErrorHandler mkdir دایرکتوری لاگ پیش از نوشتن + هم‌منبعی scaffold↔اسکلت', function () use ($root): void {
    $eh = (string) file_get_contents($root . '/scaffolds/error-handler.php');
    expect(str_contains($eh, '@mkdir($dir, 0775, true)'), 'ErrorHandler باید پیش از نوشتن دایرکتوری لاگ را بسازد (M5)');
    $posMkdir = (int) strpos($eh, '@mkdir($dir, 0775, true)');
    $posWrite = (int) strpos($eh, '@file_put_contents(self::$logFile');
    expect($posMkdir > 0 && $posWrite > $posMkdir, 'mkdir باید قبل از file_put_contents بیاید (M5) — وگرنه id خطای 500 روی دیسک نوشته نمی‌شود');
    expect(md5_file($root . '/scaffolds/error-handler.php') === md5_file($root . '/examples/skeleton-project/src/Pure/Core/ErrorHandler.php'), 'کپی اسکلت ErrorHandler با scaffold واگراست (M5/guardrail درگاه ۶)');
});

// ---------- ۲۷) Regression M2/M3/M4: درگاه ۵ — short-name + سایه‌ی FQCN + self-test ----------
section('رفع M2/M3/M4: resolve کردن use-imports + چک سایه‌ی FQCN + self-test درگاه ۵', function () use ($root): void {
    $g = (string) file_get_contents($root . '/tests/docs-api-check.php');
    expect(str_contains($g, 'fqcn_shadow_divergent'), 'چک سایه‌ی FQCN missing (M3)');
    expect(str_contains($g, '--self-test'), 'self-test درگاه ۵ missing (regression درگاه)');
    expect(str_contains($g, 'useMap'), 'resolve کردن use-imports missing (M2/M4)');
    $oauth = (string) file_get_contents($root . '/docs/05-security/authentication/10-oauth2.md');
    expect(!str_contains($oauth, 'Jwt::issue('), 'توهم Jwt::issue هنوز در S-10 است (M2)');
    expect(str_contains($oauth, '->encode('), 'S-10 باید API واقعی encode (نمونه‌ای) را صدا بزند (M2)');
    $jwtdoc = (string) file_get_contents($root . '/docs/05-security/authentication/03-jwt.md');
    expect(str_contains($jwtdoc, 'JwtLesson'), 'کلاس آموزشی S-03 تغییر نام نداده — سایه‌ی FQCN (M3)');
    // ادعا فقط در خطوط «کد امن» ممنوع است؛ نقل‌قول تاریخی همان عنوان داخل یادداشت شفافیت مجاز است
    // (گارد باید «ادعا» را بپرسد نه «هر ذکر» — همان درس F20)
    foreach (preg_grep('/✅ \*\*کد امن/', explode("\n", $jwtdoc)) ?: [] as $claimLine) {
        expect(!str_contains((string) $claimLine, 'خلاصه‌ی scaffolds/jwt.php'), 'ادعای غلط «خلاصه‌ی scaffold» در عنوان کد امن S-03 باقی است (M3)');
    }
});

// ---------- ۲۸) Regression M6: هم‌خوانی تاریخ‌ها با خط زمانی کامیت‌ها (۳–۸ اکتبر ۲۰۲۶) ----------
section('رفع M6: هیچ 2026-12-17 در ADR/CHANGELOG/reviews نیست (هم‌ترازی متادیتای زمانی)', function () use ($root): void {
    $paths = array_merge(glob($root . '/ADR/*.md') ?: [], [$root . '/CHANGELOG.md'], glob($root . '/reviews/*.md') ?: []);
    expect(count($paths) >= 15, 'فایل‌های زمانی کم است: ' . count($paths));
    foreach ($paths as $p) {
        $c = (string) file_get_contents($p);
        expect(!str_contains($c, '2026-12-17') && !str_contains($c, '۲۰۲۶-۱۲-۱۷'), 'تاریخ ناهم‌خوان 2026-12-17 در ' . basename($p) . ' (M6)');
    }
});

// ---------- ۲۹) Regression فاز ۲ نقد v1.2.0: سناریوی wiring در درگاه ۷ ----------
section('درگاه ۷: سناریوی wiring — buildUserRepository واقعی اسکلت روی MariaDB', function () use ($root): void {
    $it = (string) file_get_contents($root . '/tests/integration-test.php');
    expect(str_contains($it, 'buildUserRepository'), 'سناریوی wiring missing (فاز ۲ نقد v1.2.0)');
    expect(str_contains($it, 'db-connection.php'), 'wiring باید فایل واقعی اسکلت را بارگذاری کند (M1)');
    $bp = (string) file_get_contents($root . '/scripts/bootstrap-project.php');
    expect(str_contains($bp, 'db-connection.php'), 'bootstrap باید db-connection.php را کپی کند (M1)');
    $ct = (string) file_get_contents($root . '/tests/consistency-test.php');
    expect(str_contains($ct, '/src/db-connection.php'), 'درگاه ۶ باید db-connection.php را در اسکن رفرنس‌های اسکلت داشته باشد (M1)');
});

echo "\n[smoke] نتیجه: PASS={$pass} FAIL={$fail}\n";
exit($fail === 0 ? 0 : 1);
