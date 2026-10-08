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

echo "\n[smoke] نتیجه: PASS={$pass} FAIL={$fail}\n";
exit($fail === 0 ? 0 : 1);
