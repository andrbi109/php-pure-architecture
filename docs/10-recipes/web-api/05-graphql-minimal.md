# R-05 — GraphQL Endpoint حداقلی

## 1. هدف (Purpose)
ساخت یک Endpoint حداقلی GraphQL در PHP خالص: Schema دستی، Parser ساده Query، Resolverهای تودرتو و Executor — صرفاً برای یادگیری معماری داخلی GraphQL، **نه برای استفاده عملیاتی**.

## 2. پیش‌نیازها (Prerequisites)
- PHP 8.1+؛ scaffoldها: `autoloader.php`، `request.php`، `response.php`، `pdo-factory.php`، `rate-limiter.php`.
- جداول `users` و `posts` در MariaDB (پورت 13306) یا کلاس SQLite3؛ آشنایی با Queryهایی مثل `{ user(id:"1") { name } }`.

## 3. مفهوم (Concept)
GraphQL یک Query رشته‌ای می‌گیرد؛ **Lexer** توکن‌ها را جدا می‌کند، **Parser** آن را به درخت AST تبدیل می‌کند و **Executor** برای هر گره Resolver مربوطه را صدا می‌زند. Schema دستی در PHP فقط فهرست فیلدهای مجاز هر تایپ را نگه می‌دارد (whitelist). Introspection، Fragment، Variable، Directive و Mutation عمداً پشتیبانی **نمی‌شوند** و Executor با سقف عمق ۵ و سقف طول Query اجرا می‌شود.

## 4. تحلیل گزینه‌ها (Trade-offs) — جدول

| گزینه | مزیت | عیب | انتخاب |
| --- | --- | --- | --- |
| Parser دستی حداقلی | آموزشی؛ صفر وابستگی | ناقص؛ نیازمند سخت‌گیری امنیتی | ✅ فقط آموزش |
| webonyx/graphql-php | استاندارد و کامل | نقض سیاست صفر-وابستگی | ❌ |
| REST جایگزین | ساده و قابل تحلیل امنیتی | over-fetching را دستی حل می‌کنید | — |

## 5. طراحی (Design)
جریان: `POST /graphql {"query"} → Lexer → Parser(AST) → Schema whitelist → Executor(سقف عمق ۵) → {"data":…} یا {"errors":[…]}`. ساختار: `app/graphql/Schema.php`، `Lexer.php`، `Parser.php`، `Executor.php`، `Resolvers.php` و `app/routes.php`.

## 6. پیاده‌سازی (Implementation)

### گام ۱ — Schema دستی و Lexer
```php
<?php declare(strict_types=1); // app/graphql/Schema.php
final class Schema
{
    public const MAP = [
        'Query' => ['user', 'posts'], 'user' => ['id', 'name', 'email', 'posts'], 'post' => ['id', 'title', 'body'],
    ];
    public static function allows(string $type, string $field): bool { return in_array($field, self::MAP[$type] ?? [], true); }
}
```
```php
<?php declare(strict_types=1); // app/graphql/Lexer.php
final class Lexer
{
    public function tokens(string $q): array
    {   preg_match_all('/[{}\(\):,]|\w+|"[^"]*"/', $q, $m);
        return $m[0];   }
}
```

### گام ۲ — Parser به AST
```php
<?php declare(strict_types=1); // app/graphql/Parser.php
final class Parser
{
    private int $i = -1;
    public function __construct(private array $t) {}
    public static function parse(string $q): ?array { return (new self((new Lexer())->tokens($q)))->fields(); }
    private function fields(): ?array
    {
        $this->i++;
        if (($this->t[$this->i] ?? '') !== '{') return null;
        $out = [];
        while (($t = $this->t[++$this->i] ?? null) !== '}') {
            if ($t === null) return null;
            $out[] = ['name' => $t, 'args' => $this->args(), 'children' => ($this->t[$this->i + 1] ?? null) === '{' ? $this->fields() : []];
        }
        return $out;
    }
    private function args(): array
    {
        $a = [];
        if (($this->t[$this->i + 1] ?? null) !== '(') return $a;
        $this->i += 2;
        while (($this->t[$this->i] ?? null) !== ')') {
            $a[$this->t[$this->i]] = trim($this->t[$this->i + 1] ?? '', '"');
            $this->i += 2;
        }
        return $a;
    }
}
```

### گام ۳ — Resolverها با Prepared Statement
```php
<?php declare(strict_types=1); // app/graphql/Resolvers.php
final class Resolvers
{
    public function __construct(private \PDO $pdo) {}
    public function user(int $id): ?array
    {   $st = $this->pdo->prepare('SELECT id, name, email FROM users WHERE id = :id LIMIT 1');
        $st->execute(['id' => $id]);
        return $st->fetch(\PDO::FETCH_ASSOC) ?: null;   }
    public function posts(int $userId): array
    {   $st = $this->pdo->prepare('SELECT id, title, body FROM posts WHERE user_id = :u LIMIT 20');
        $st->execute(['u' => $userId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);   }
}
```

### گام ۴ — Executor با سقف عمق
```php
<?php declare(strict_types=1); // app/graphql/Executor.php
final class Executor
{
    public function __construct(private Resolvers $r, private array $ast, private int $depth = 1) {}
    public function run(string $type = 'Query'): array
    {
        $out = [];
        foreach ($this->ast as $node) {
            if ($this->depth > 5) return ['__error' => 'depth_exceeded'];
            $f = $node['name'];
            if (!Schema::allows($type, $f)) { $out[$f] = null; continue; }
            $val = match ($f) { 'user' => $this->r->user((int) ($node['args']['id'] ?? 0)), 'posts' => $this->r->posts(0), default => null };
            if ($node['children'] !== [] && is_array($val)) {
                $child = new Executor($this->r, $node['children'], $this->depth + 1);
                $val = is_numeric(array_key_first($val)) ? array_map(fn($row) => $child->run('post'), $val) : $child->run($f);
            }
            $out[$f] = $val;
        }
        return $out;
    }
}
```

### گام ۵ — Endpoint فقط با POST
```php
<?php declare(strict_types=1); // app/routes.php
$req = Pure\Http\Request::fromGlobals(); // ساخت از سوپرگلوبال‌ها
$router->post('/graphql', function () use ($req, $pdo): Pure\Http\Response {
    $q   = (string) ($req->json()['query'] ?? '');
    $ast = $q !== '' && mb_strlen($q) <= 2000 ? Parser::parse($q) : null;
    if ($ast === null) return Pure\Http\Response::json(['errors' => [['message' => 'invalid_query']]], 400);
    $data = (new Executor(new Resolvers($pdo), $ast))->run();
    return isset($data['__error']) ? Pure\Http\Response::json(['errors' => [['message' => 'depth_exceeded']]], 400) : Pure\Http\Response::json(['data' => $data], JSON_UNESCAPED_UNICODE);
});
```

## 7. مثال استفاده (Usage)
```bash
bin/php -S 127.0.0.1:8080 -t app/public
curl -s localhost:8080/graphql -X POST -d '{"query":"{ user(id:\"1\") { name posts { title } } }"}'
```
خروجی انتظاری: `{"data":{"user":{"name":"علی","posts":[{"title":"اولین پست"}]}}}`
فیلد ناشناخته → `null` در data؛ عمق بیشتر از ۵ یا Query بیش از ۲۰۰۰ کاراکتر → 400 با `depth_exceeded`/`invalid_query`.

## 8. محدودیت‌ها و هشدارها (Limitations)
- ⚠️ **جدی**: این پیاده‌سازی GraphQL کامل نیست — بدون Introspection/Fragments/Variables/Directives/Mutation و بدون Validation کامل Spec؛ در production هرگز استفاده نشود.
- ⚠️ خطر DoS واقعی: بدون Cost Analysis؛ Resolverهای تودرتو N+1 تولید می‌کنند و DataLoader/Batching وجود ندارد — سقف عمق، سقف طول Query و RateLimiter فعال بمانند.
- `pdo_sqlite` غایب است؛ از کلاس SQLite3 یا MariaDB کاربر-فضا روی پورت 13306 استفاده کنید.
- `php -S` تک‌نخی است و Query سنگین کل سرویس را قفل می‌کند؛ پردازش‌ها ephemeral، تست بیرونی با تونل موقت، اجرا فقط با bin/php.

## 9. چک‌لیست پایان (Checklist)
- [ ] بدون وابستگی خارجی
- [ ] سازگار با PHP 8.x
- [ ] اجراشدنی با bin/php
- [ ] امن (Schema whitelist، سقف عمق ۵، سقف طول Query، Prepared Statement در Resolverها)
- [ ] Query فقط با POST پذیرفته و خطاها در آرایه errors ساختارمند برمی‌گردند

## 10. منابع و ارجاعات (References)
- https://www.php.net/manual/en/function.preg-match-all.php
- https://www.php.net/manual/en/function.array-map.php
