<?php

declare(strict_types=1);

/**
 * Pure\Http\Request — شیء Request Immutable (سند C-02)
 * ساخت از سوپرگلوبال‌ها با دسترسی تایپ‌دار. هیچ فیلد public mutable ندارد.
 */
namespace Pure\Http;

final class Request
{
    /**
     * @param array<string,string> $headers  نام‌ها normalized به Canonical-Case
     */
    private function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $queryString,
        /** @var array<string,mixed> */ public readonly array $query,
        /** @var array<string,mixed> */ public readonly array $post,
        /** @var array<string,array<string,mixed>> */ public readonly array $files,
        /** @var array<string,string> */ public readonly array $cookies,
        /** @var array<string,string> */ public readonly array $headers,
        public readonly string $body,
        public readonly string $ip,
        public readonly bool $https,
    ) {}

    /** ساخت از سوپرگلوبال‌های فعلی (برای web) */
    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($k, 5)))));
                $headers[$name] = (string) $v;
            }
        }
        foreach (['CONTENT_TYPE' => 'Content-Type', 'CONTENT_LENGTH' => 'Content-Length'] as $k => $n) {
            if (isset($_SERVER[$k])) { $headers[$n] = (string) $_SERVER[$k]; }
        }
        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            self::pathFromServer(),
            $_SERVER['QUERY_STRING'] ?? '',
            $_GET,
            $_POST,
            $_FILES,
            $_COOKIE,
            $headers,
            (string) file_get_contents('php://input'),
            self::clientIp($headers),
            (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'),
        );
    }

    /** ساخت آزمایشی (برای تست بدون وب‌سرور — سند T-08) */
    public static function create(string $method, string $path, array $options = []): self
    {
        return new self(
            strtoupper($method),
            $path,
            $options['query_string'] ?? '',
            $options['query'] ?? [],
            $options['post'] ?? [],
            $options['files'] ?? [],
            $options['cookies'] ?? [],
            $options['headers'] ?? [],
            $options['body'] ?? '',
            $options['ip'] ?? '127.0.0.1',
            $options['https'] ?? false,
        );
    }

    private static function pathFromServer(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        return rawurldecode($path); // decode امن: فقط مسیر، نه query
    }

    private static function clientIp(array $headers): string
    {
        // یادداشت امنیتی: X-Forwarded-For فقط پشت proxy معتمد قابل استفاده است
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }

    // ---------- دسترسی‌های تایپ‌دار ----------
    public function header(string $name, ?string $default = null): ?string
    {
        $name = str_replace(' ', '-', ucwords(strtolower(str_replace('-', ' ', $name))));
        return $this->headers[$name] ?? $default;
    }

    public function queryStr(string $key, string $default = ''): string
    { return isset($this->query[$key]) && is_string($this->query[$key]) ? $this->query[$key] : $default; }

    public function queryInt(string $key, int $default = 0): int
    { return isset($this->query[$key]) && is_numeric($this->query[$key]) ? (int) $this->query[$key] : $default; }

    public function postStr(string $key, string $default = ''): string
    { return isset($this->post[$key]) && is_string($this->post[$key]) ? $this->post[$key] : $default; }

    public function cookie(string $name, ?string $default = null): ?string
    { return $this->cookies[$name] ?? $default; }

    /** پارس JSON body (با فلگ‌های امن برای استفاده در HTML در صورت نیاز) */
    public function json(): array
    {
        $data = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        return is_array($data) ? $data : throw new \RuntimeException('json body is not an object/array');
    }

    public function contentType(): string
    { return $this->header('Content-Type') ?? ''; }

    public function isJson(): bool
    { return str_contains($this->contentType(), 'application/json'); }

    public function wantsJson(): bool
    {
        $accept = $this->header('Accept') ?? '';
        return str_contains($accept, 'application/json') || $this->isJson();
    }

    public function url(): string
    { return $this->queryString === '' ? $this->path : $this->path . '?' . $this->queryString; }

    public function fullUrl(): string
    { return ($this->https ? 'https' : 'http') . '://' . ($this->header('Host') ?? 'localhost') . $this->url(); }
}
