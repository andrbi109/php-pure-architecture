<?php

declare(strict_types=1);

/**
 * Pure\Security\Crypto — رمزنگاری با sodium و HMAC (سند C-61، S-17..S-21)
 *
 * - encrypt/decrypt: متقارن با sodium_crypto_secretbox (Nonce تصادفی + Ciphertext)
 * - hmacSign/hmacVerify: امضای داده (CSRF، temp URL، webhook)
 * - deriveKey: مشتق کلید از رمز با sodium_crypto_pwhash
 */
namespace Pure\Security;

final class Crypto
{
    private const NONCE_LEN = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES; // 24

    public function __construct(private readonly string $key) // ۳۲ بایت باینری
    {
        if (strlen($this->key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException('key must be 32 bytes (use Crypto::deriveKey or random_bytes)');
        }
    }

    /** مشتق کلید ۳۲بایتی از رمز + نمک (سند S-20) */
    public static function deriveKey(string $password, string $salt): string
    {
        if (strlen($salt) < 16) { throw new \InvalidArgumentException('salt must be >=16 bytes'); }
        return sodium_crypto_pwhash(
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $password, $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE
        );
    }

    /** رمزنگاری متقارن: خروجی base64(nonce+ciphertext) */
    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(self::NONCE_LEN);          // Nonce هرگز تکرار نشود
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $this->key);
        sodium_memzero($plaintext);
        return base64_encode($nonce . $cipher);
    }

    public function decrypt(string $blob): string
    {
        $raw = base64_decode($blob, true)
            ?? throw new \RuntimeException('invalid ciphertext encoding');
        if (strlen($raw) <= self::NONCE_LEN) { throw new \RuntimeException('invalid ciphertext'); }
        $nonce = substr($raw, 0, self::NONCE_LEN);
        $cipher = substr($raw, self::NONCE_LEN);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $this->key);
        return $plain === false ? throw new \RuntimeException('decryption failed (bad key or data)') : $plain;
    }

    /** امضای HMAC (خروجی: payload.sig — payload خودش base64url) */
    public function hmacSign(string $data): string
    {
        $b64 = self::base64urlEncode($data);
        return $b64 . '.' . hash_hmac('sha256', $b64, $this->key);
    }

    /** اعتبارسنجی امضا + بازگشت payload (ضد Timing Attack با hash_equals) */
    public function hmacVerify(string $signed): ?string
    {
        if (!str_contains($signed, '.')) { return null; }
        [$b64, $sig] = explode('.', $signed, 2);
        if (!hash_equals(hash_hmac('sha256', $b64, $this->key), $sig)) { return null; }
        return self::base64urlDecode($b64);
    }

    /** hash عمومی (ثابت، غیرامضایی) — برای کلید API فقط با هش */
    public static function hash(string $data, string $algo = 'sha256'): string
    { return hash($algo, $data); }

    /** توکن تصادفی امن (۲۵۶ بیت پیش‌فرض) */
    public static function randomToken(int $bytes = 32): string
    { return bin2hex(random_bytes($bytes)); }

    private static function base64urlEncode(string $d): string
    { return rtrim(strtr(base64_encode($d), '+/', '-_'), '='); }

    private static function base64urlDecode(string $d): string|false
    { return base64_decode(strtr($d, '-_', '+/') . str_repeat('=', (4 - strlen($d) % 4) % 4), true); }
}
