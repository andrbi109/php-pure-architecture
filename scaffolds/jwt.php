<?php
declare(strict_types=1);

/**
 * توکن JWT با امضای HS256 (HMAC-SHA256) — بدون وابستگی خارجی
 * استفاده:
 *   $jwt = new Jwt('super-secret-key');
 *   $token = $jwt->encode(['sub' => '42'], ttlSeconds: 900, issuer: 'myapp', audience: 'web');
 *   $claims = $jwt->decode($token, 'myapp', 'web'); // بررسی امضا و ادعاها
 * خطاها (RuntimeException): توکن بدشکل، alg غیر HS256 (alg none رد می‌شود)،
 * امضای نامعتبر (hash_equals)، انقضا (exp)، قبل از شروع (nbf) و ناهم‌خوانی iss/aud.
 */

namespace Pure\Auth;

use RuntimeException;

final class Jwt
{
    private const ALG = 'HS256';

    public function __construct(
        private readonly string $secret,
    ) {
        if ($secret === '') {
            throw new RuntimeException('jwt secret must not be empty');
        }
    }

    /** ساخت توکن با ادعاهای iat/nbf/exp و اختیاراً iss/aud */
    public function encode(array $claims, int $ttlSeconds = 3600, ?string $issuer = null, ?string $audience = null): string
    {
        $now = time();
        $payload = array_merge($claims, ['iat' => $now, 'nbf' => $now, 'exp' => $now + max(1, $ttlSeconds)]);
        if ($issuer !== null) {
            $payload['iss'] = $issuer;
        }
        if ($audience !== null) {
            $payload['aud'] = $audience;
        }
        $header64 = self::base64urlEncode(self::json(['alg' => self::ALG, 'typ' => 'JWT']));
        $payload64 = self::base64urlEncode(self::json($payload));
        return $header64 . '.' . $payload64 . '.' . $this->sign($header64 . '.' . $payload64);
    }

    /** اعتبارسنجی توکن و بازگرداندن ادعاها */
    public function decode(string $token, ?string $expectedIssuer = null, ?string $expectedAudience = null): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new RuntimeException('malformed jwt');
        }
        [$header64, $payload64, $signature64] = $parts;
        $header = json_decode(self::base64urlDecode($header64), true);
        if (!is_array($header) || ($header['alg'] ?? null) !== self::ALG) {
            throw new RuntimeException('alg none/unsupported rejected'); // فقط HS256 مجاز است
        }
        if (!hash_equals($this->sign($header64 . '.' . $payload64), $signature64)) {
            throw new RuntimeException('jwt signature mismatch');
        }
        $claims = json_decode(self::base64urlDecode($payload64), true);
        if (!is_array($claims)) {
            throw new RuntimeException('jwt payload is not valid json');
        }
        $now = time();
        if (isset($claims['exp']) && $now >= (int) $claims['exp']) {
            throw new RuntimeException('jwt expired');
        }
        if (isset($claims['nbf']) && $now < (int) $claims['nbf']) {
            throw new RuntimeException('jwt not yet valid');
        }
        if ($expectedIssuer !== null && (($claims['iss'] ?? null) !== $expectedIssuer)) {
            throw new RuntimeException('jwt issuer mismatch');
        }
        if ($expectedAudience !== null && (($claims['aud'] ?? null) !== $expectedAudience)) {
            throw new RuntimeException('jwt audience mismatch');
        }
        return $claims;
    }

    /** امضای HMAC-SHA256 به base64url */
    private function sign(string $data): string
    {
        return self::base64urlEncode(hash_hmac('sha256', $data, $this->secret, true));
    }

    /** encode به base64url بدون padding */
    public static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** decode از base64url با بازسازی padding */
    public static function base64urlDecode(string $data): string
    {
        $padded = $data . str_repeat('=', (4 - strlen($data) % 4) % 4);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }

    /** encode JSON امن برای توکن */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
