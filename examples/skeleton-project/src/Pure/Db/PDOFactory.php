<?php

declare(strict_types=1);

/**
 * Pure\Db\PDOFactory — کارخانه‌ی اتصال PDO (سند C-12)
 *
 * گزینه‌های امن به‌صورت پیش‌فرض: ERRMODE_EXCEPTION، EMULATE_PREPARES=false.
 * نکته‌ی sandbox: بیلد استاتیک معمولاً pdo_sqlite ندارد؛ برای SQLite از new SQLite3() استفاده کن
 * (سند C-12 بخش Limitations). این Factory فقط MySQL/MariaDB/PostgreSQL را پوشش می‌دهد.
 */
namespace Pure\Db;

final class PDOFactory
{
    /**
     * ساخت اتصال از Config:
     *   ['driver'=>'mysql','host'=>'127.0.0.1','port'=>3306,'database'=>'app','username'=>'u','password'=>'p','charset'=>'utf8mb4']
     * برای socket: 'unix_socket' => '/path/to/mysql.sock'
     */
    public static function fromConfig(array $c): \PDO
    {
        $driver = $c['driver'] ?? 'mysql';
        $dsn = match ($driver) {
            'mysql', 'mariadb' => self::mysqlDsn($c),
            'pgsql', 'postgres' => self::pgsqlDsn($c),
            'sqlite' => throw new \RuntimeException(
                'pdo_sqlite در بیلد استاتیک موجود نیست؛ از SQLite3 استفاده کنید یا MariaDB راه‌اندازی کنید (سند C-12)'
            ),
            default => throw new \RuntimeException("unsupported driver: {$driver}"),
        };
        $pdo = new \PDO(
            $dsn,
            $c['username'] ?? null,
            $c['password'] ?? null,
            self::safeOptions($driver),
        );
        if ($driver === 'mysql' && isset($c['charset'])) {
            $pdo->prepare('SET NAMES ?')->execute([$c['charset']]); // prepared تا Charset Injection رخ ندهد
        }
        return $pdo;
    }

    /** اتصال MariaDB با Unix socket در sandbox (سند محیط، گام ۲): host=localhost یعنی socket */
    public static function mariadbViaSocket(array $c): \PDO
    {
        return self::fromConfig([
            'driver' => 'mysql',
            'host' => 'localhost', // PDO mysql: localhost => socket
            'unix_socket' => $c['socket'] ?? '',
            'port' => $c['port'] ?? 3306,
            'database' => $c['database'] ?? '',
            'username' => $c['username'] ?? get_current_user(),
            'password' => $c['password'] ?? '',
        ]);
    }

    private static function mysqlDsn(array $c): string
    {
        if (!empty($c['unix_socket'])) {
            return 'mysql:unix_socket=' . $c['unix_socket'] . ';dbname=' . $c['database'];
        }
        return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $c['host'] ?? '127.0.0.1', (int) ($c['port'] ?? 3306),
            $c['database'] ?? '', $c['charset'] ?? 'utf8mb4');
    }

    private static function pgsqlDsn(array $c): string
    {
        return sprintf('pgsql:host=%s;port=%d;dbname=%s',
            $c['host'] ?? '127.0.0.1', (int) ($c['port'] ?? 5432), $c['database'] ?? '');
    }

    /** گزینه‌های امن */
    private static function safeOptions(string $driver): array
    {
        $opts = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,           // خطا = Exception
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,                    // prepared واقعی سمت سرور (S-22)
            \PDO::ATTR_STRINGIFY_FETCHES => false,
            \PDO::ATTR_TIMEOUT => 5,                                 // timeout اتصال
        ];
        // در MySQL، prepared سمت سرور نیازمند این تنظیم است
        if ($driver === 'mysql') {
            $opts[\PDO::MYSQL_ATTR_INIT_COMMAND] = "SET sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'";
        }
        return $opts;
    }

    /** اتصال Lazy (سند P-13): اتصال واقعی فقط در اولین کوئری ساخته می‌شود */
    public static function lazy(array $c): LazyPDO
    {
        return new LazyPDO(static fn (): \PDO => self::fromConfig($c));
    }
}

/**
 * Wrapper سبک Lazy: تا اولین فراخوانی، اتصال PDO ساخته نمی‌شود
 */
final class LazyPDO
{
    private ?\PDO $inner = null;

    /** @param callable(): \PDO $factory */
    public function __construct(private readonly \Closure $factory) {}

    public function inner(): \PDO
    {
        return $this->inner ??= ($this->factory)();
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    { return $this->inner()->prepare($query, $options); }

    public function exec(string $statement): int|false
    { return $this->inner()->exec($statement); }

    public function beginTransaction(): bool { return $this->inner()->beginTransaction(); }
    public function commit(): bool { return $this->inner()->commit(); }
    public function rollBack(): bool { return $this->inner()->rollBack(); }
    public function inTransaction(): bool { return $this->inner()->inTransaction(); }
    public function lastInsertId(?string $name = null): string|false
    { return $this->inner()->lastInsertId($name); }

    public function __call(string $method, array $args): mixed
    { return $this->inner()->{$method}(...$args); }
}
