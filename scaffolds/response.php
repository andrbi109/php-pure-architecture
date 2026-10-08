<?php

declare(strict_types=1);

/**
 * Pure\Http\Response — شیء Response Immutable (سند C-03)
 * همه‌ی متدهای با «with»، یک نمونه‌ی جدید می‌سازند (immutability).
 */
namespace Pure\Http;

final class Response
{
    /** @var array<string,string> */
    private array $headers;
    /** @var array<array{name,value,options}> */
    private array $cookies;

    public function __construct(
        private int $status = 200,
        array $headers = [],
        private string $body = '',
    ) {
        $this->headers = [];
        $this->cookies = [];
        foreach ($headers as $k => $v) { $this->headers[$this->normalize($k)] = (string) $v; }
    }

    private function normalize(string $name): string
    { return str_replace(' ', '-', ucwords(strtolower(str_replace('-', ' ', $name)))); }

    // ---------- سازنده‌های آماده ----------
    public static function html(string $html, int $status = 200): self
    { return (new self($status))->withHeader('Content-Type', 'text/html; charset=UTF-8')->withBody($html); }

    public static function text(string $text, int $status = 200): self
    { return (new self($status))->withHeader('Content-Type', 'text/plain; charset=UTF-8')->withBody($text); }

    /** JSON با فلگ‌های امن (سند S-23 — XSS در context JSON) */
    public static function json(mixed $data, int $status = 200): self
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
        return (new self($status))->withHeader('Content-Type', 'application/json; charset=UTF-8')->withBody($json);
    }

    public static function redirect(string $url, int $status = 302): self
    {
        // جلوگیری از Header Injection: ردِ URL با CR/LF (سند S-28)
        if (preg_match('/[\r\n]/', $url)) { throw new \InvalidArgumentException('invalid redirect url'); }
        return (new self($status))->withHeader('Location', $url);
    }

    public static function noContent(): self
    { return new self(204); }

    public static function empty(int $status): self
    { return new self($status); }

    public static function download(string $content, string $filename, string $mime = 'application/octet-stream'): self
    {
        $safe = str_replace(['"', "\r", "\n"], '', $filename);
        return (new self(200))
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $safe . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withBody($content);
    }

    public static function fileStream(string $path, string $filename, string $mime = 'application/octet-stream'): self
    {
        // Response استریم‌شده: هدرها در send() با fpassthru ارسال می‌شوند (سند C-03)
        return self::download('', $filename, $mime)->withMeta('stream_path', $path);
    }

    // ---------- تغییرات Immutable ----------
    public function withStatus(int $status): self { $c = clone $this; $c->status = $status; return $c; }
    public function withHeader(string $name, string $value): self
    {
        if (preg_match('/[\r\n]/', $value)) { throw new \InvalidArgumentException('header injection detected'); }
        $c = clone $this; $c->headers[$this->normalize($name)] = $value; return $c;
    }
    public function withBody(string $body): self { $c = clone $this; $c->body = $body; return $c; }
    public function withCookie(string $name, string $value, array $options = []): self
    {
        $c = clone $this;
        $c->cookies[] = ['name' => $name, 'value' => $value, 'options' => $options + [
            'expires' => 0, 'path' => '/', 'domain' => '', 'secure' => true,
            'httponly' => true, 'samesite' => 'Strict', // پیش‌فرض امن (سند S-40)
        ]];
        return $c;
    }
    private function withMeta(string $k, string $v): self
    { $c = clone $this; $c->headers['X-Meta-' . $k] = $v; return $c; }

    // ---------- خوانش ----------
    public function status(): int { return $this->status; }
    public function body(): string { return $this->body; }
    /** خوانش یک هدر با نام هرقالی (Canonical/kebab/Pascal) */
    public function header(string $name): ?string
    { return $this->headers[$this->normalize($name)] ?? null; }
    /** @return array<string,string> */ public function headers(): array { return $this->headers; }

    public function isStream(): bool { return isset($this->headers['X-Meta-Stream-Path']); }
    public function streamPath(): ?string { return $this->headers['X-Meta-Stream-Path'] ?? null; }

    /** ارسال به خروجی (در Front Controller صدا زده می‌شود) */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            if (str_starts_with($name, 'X-Meta-')) { continue; }
            header($name . ': ' . $value);
        }
        foreach ($this->cookies as $c) {
            setcookie($c['name'], $c['value'], $c['options']);
        }
        // رفع N4: در درخواست HEAD بدنه ارسال نمی‌شود (RFC 9110 §9.3.2)؛
        // php -S خودش بدنه را نمی‌تراشد، پس اینجا انجام می‌شود.
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') { return; }
        if ($this->isStream() && is_file((string) $this->streamPath())) {
            header('Content-Length: ' . (string) filesize((string) $this->streamPath()));
            $fp = fopen((string) $this->streamPath(), 'rb');
            if ($fp !== false) { fpassthru($fp); fclose($fp); }
            return;
        }
        echo $this->body;
    }
}
