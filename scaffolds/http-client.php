<?php

declare(strict_types=1);

/**
 * Pure\Http\HttpClient — HTTP Client سبک روی curl با fallback stream (سند C-06)
 *
 * ویژگی: timeout، redirect کنترل‌شده، header، auth، retry با backoff، JSON.
 * توجه SSRF (سند S-25): قبل از استفاده روی ورودی کاربر، URL را whitelist کنید.
 */
namespace Pure\Http;

final class HttpClient
{
    public function __construct(
        private readonly int $timeoutSeconds = 10,
        private readonly int $maxRedirects = 3,
        private readonly int $retries = 2,           // retry فقط برای خطاهای گذرا
        private readonly array $ssrfAllowlist = [],  // دامنه‌های مجاز (خالی = همه — فقط برای callهای داخلی)
    ) {}

    /**
     * درخواست کامل. opts: headers[], json, body, auth[user,pass], query, timeout.
     * رفع F13: redirect به‌صورت دستی طی می‌شود (FOLLOWLOCATION=false) و host هر hop
     * دوباره با allowlist چک می‌شود (پیش‌گیری از SSRF پس از redirect — سند S-25).
     */
    public function request(string $method, string $url, array $opts = []): HttpResponse
    {
        $current = $url;
        $method = strtoupper($method);
        $hops = 0;
        while (true) {
            $this->assertUrlAllowed($current);            // چک اولیه و هر hop
            self::assertHttpScheme($current);             // فقط http/https (بدون file/phar/ftp)
            [$status, $respHeaders, $body] = $this->doCurl($method, $current, $opts);
            $isRedirect = $status >= 301 && $status <= 308;
            if (!$isRedirect) { return new HttpResponse($status, $respHeaders, $body); }
            $loc = $respHeaders['Location'] ?? $respHeaders['location'] ?? null;
            if ($loc === null || trim($loc) === '') { return new HttpResponse($status, $respHeaders, $body); }
            if (++$hops > $this->maxRedirects) { throw new \RuntimeException('too many redirects'); }
            // 301/302/303 → GET بدون body؛ 307/308 متد و body را حفظ می‌کنند
            if (in_array($status, [301, 302, 303], true)) { $method = 'GET'; unset($opts['body'], $opts['json']); }
            $current = self::resolveRedirect($current, trim($loc));
        }
    }

    /** فقط http/https — مسدودسازی file:// ، phar:// ، ftp:// و ... */
    private static function assertHttpScheme(string $url): void
    {
        $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \RuntimeException("SSRF protection: scheme not allowed '{$scheme}'");
        }
    }

    /** host هر hop با allowlist چک می‌شود (اگر allowlist خالی باشد = همه مجاز، فقط scheme محدود) */
    private function assertUrlAllowed(string $url): void
    {
        if ($this->ssrfAllowlist !== [] && !self::hostAllowed($url, $this->ssrfAllowlist)) {
            throw new \RuntimeException('SSRF protection: host not allowed');
        }
    }

    /** تبدیل Location نسبی به مطلق بر اساس URL قبلی */
    private static function resolveRedirect(string $baseUrl, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) { return $location; }
        $p = parse_url($baseUrl);
        $base = ($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? '');
        if (str_starts_with($location, '/')) { return $base . $location; }
        $dir = isset($p['path']) ? preg_replace('#/[^/]*$#', '/', $p['path']) : '/';
        return $base . $dir . $location;
    }

    private function doCurl(string $method, string $url, array $opts): array
    {
        if (!function_exists('curl_init')) { return $this->doStream($method, $url, $opts); }
        // retry با backoff برای خطاهای گذرا
        $attempt = 0;
        $lastError = null;
        while (true) {
            try { return $this->curlOnce($method, $url, $opts); }
            catch (\Throwable $e) {
                $lastError = $e;
                if (++$attempt > $this->retries) { throw $e; }
                usleep((int) (250_000 * (2 ** ($attempt - 1))));
            }
        }
    }

    /** یک hop واحد — بدون دنبال‌کردن redirect (رفع F13)؛ @return array{int,array,string} */
    private function curlOnce(string $method, string $url, array $opts): array
    {
        if (!function_exists('curl_init')) {
            return $this->doStream($method, $url, $opts); // fallback بدون ext/curl
        }
        $ch = curl_init($url);
        $headers = $opts['headers'] ?? [];
        if (isset($opts['json'])) {
            $headers[] = 'Content-Type: application/json';
            $opts['body'] = json_encode($opts['json'], JSON_UNESCAPED_UNICODE);
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $opts['timeout'] ?? $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false, // redirect دستی: هر hop دوباره allowlist چک می‌شود (S-25)
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true, // امنیت TLS همیشه روشن
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[trim($k)] = trim($v);
                }
                return strlen($line);
            },
        ]);
        if (isset($opts['body'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']); }
        if (isset($opts['auth'])) { curl_setopt($ch, CURLOPT_USERPWD, $opts['auth'][0] . ':' . $opts['auth'][1]); }
        if (isset($opts['query'])) { $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($opts['query']); curl_setopt($ch, CURLOPT_URL, $url); }

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false || $status === 0) {
            throw new \RuntimeException("curl error: {$err}");
        }
        return [$status, $respHeaders ?? [], (string) $body];
    }

    /** fallback با stream_context — بدون curl (سند P-27: معایب vs curl_multi)؛ redirect دستی */
    private function doStream(string $method, string $url, array $opts): array
    {
        $headers = $opts['headers'] ?? [];
        if (isset($opts['json'])) {
            $headers[] = 'Content-Type: application/json';
            $opts['body'] = json_encode($opts['json'], JSON_UNESCAPED_UNICODE);
        }
        $ctx = stream_context_create(['http' => [
            'method' => strtoupper($method),
            'header' => implode("\r\n", $headers),
            'content' => $opts['body'] ?? '',
            'timeout' => $opts['timeout'] ?? $this->timeoutSeconds,
            'follow_location' => 0, // redirect دستی — هر hop دوباره چک می‌شود (رفع F13)
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) { throw new \RuntimeException('stream request failed'); }
        $status = 0; $respHeaders = [];
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/[\d.]+\s+(\d+)#', $h, $m)) { $status = (int) $m[1]; }
            elseif (str_contains($h, ':')) { [$k, $v] = explode(':', $h, 2); $respHeaders[trim($k)] = trim($v); }
        }
        return [$status, $respHeaders, $body];
    }

    public function get(string $url, array $opts = []): HttpResponse { return $this->request('GET', $url, $opts); }
    public function post(string $url, array $opts = []): HttpResponse { return $this->request('POST', $url, $opts); }
    public function postJson(string $url, array $data): HttpResponse { return $this->request('POST', $url, ['json' => $data]); }

    private static function hostAllowed(string $url, array $allowlist): bool
    {
        $host = parse_url($url, PHP_URL_HOST) ?: '';
        foreach ($allowlist as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) { return true; }
        }
        return false;
    }
}

/** پاسخ سبک */
final class HttpResponse
{
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {}

    public function json(): array
    {
        $d = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        return is_array($d) ? $d : [];
    }
    public function ok(): bool { return $this->status >= 200 && $this->status < 300; }
}
