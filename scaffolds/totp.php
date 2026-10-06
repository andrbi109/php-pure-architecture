<?php
declare(strict_types=1);

/**
 * رمز یک‌بارمصرف زمان‌محور (TOTP — RFC 6238) با Base32 دستی (RFC 4648)
 * استفاده:
 *   $secret = Totp::generateSecret();                    // Base32 تصادفی
 *   echo Totp::otpauthUrl($secret, 'ali@app', 'MyApp');  // برای QR Code
 *   $code = Totp::code($secret);                         // کد ۶ رقمی فعلی
 *   if (Totp::verify($secret, $input, window: 1)) { ... } // پنجره ±۳۰ ثانیه
 * کدهای بازیابی: Totp::recoveryCodes() و ذخیره با Totp::hashRecoveryCode().
 */

namespace Pure\Auth;

use InvalidArgumentException;
use RuntimeException;

final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** ساخت secret تصادفی به‌صورت Base32 */
    public static function generateSecret(int $bytes = 20): string
    {
        if ($bytes < 10 || $bytes > 64) {
            throw new InvalidArgumentException('bytes must be between 10 and 64');
        }
        return self::base32Encode(random_bytes($bytes));
    }

    /** محاسبه‌ی کد TOTP در زمان مشخص (RFC 6238) */
    public static function code(string $base32Secret, ?int $at = null, int $period = 30, int $digits = 6): string
    {
        $at ??= time();
        $counter = intdiv($at, $period);
        $hash = hash_hmac('sha1', pack('J', $counter), self::base32Decode($base32Secret), true);
        $offset = ord($hash[19]) & 0x0F; // dynamic truncation
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);
        return str_pad((string) ($value % 10 ** $digits), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * بررسی کد کاربر با پنجره‌ی ±window و مقایسه‌ی امن hash_equals.
     * رفع F14: پارامتر $period هم‌امضا با code() است (قبلاً 30 ثانیه hardcode بود).
     */
    public static function verify(string $base32Secret, string $input, ?int $at = null, int $window = 1, int $period = 30): bool
    {
        $at ??= time();
        if (preg_match('/^\\d{6,8}$/', $input) !== 1) {
            return false;
        }
        for ($shift = -$window; $shift <= $window; $shift++) {
            $candidate = self::code($base32Secret, $at + $shift * $period, $period, strlen($input));
            if (hash_equals($candidate, $input)) {
                return true;
            }
        }
        return false;
    }

    /** ساخت آدرس otpauth برای اپ‌های احرازکننده */
    public static function otpauthUrl(string $secret, string $label, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($label)
            . '?secret=' . $secret
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=6&period=30';
    }

    /** کدهای بازیابی ۸ رقم hex تصادفی */
    public static function recoveryCodes(int $n = 8): array
    {
        $codes = [];
        for ($i = 0; $i < max(1, $n); $i++) {
            $codes[] = bin2hex(random_bytes(4)); // ۸ کاراکتر hex
        }
        return $codes;
    }

    /**
     * هش امن کد بازیابی (رفع F14): کد بازیابی هم credential است؛ هش سریع و بدون نمک
     * (sha256 خام) با دامپ DB در ثانیه‌ها می‌شکند — ARGON2ID با نمک (سند S-16).
     */
    public static function hashRecoveryCode(string $code): string
    {
        return password_hash($code, PASSWORD_ARGON2ID);
    }

    /** بررسی کد بازیابی در برابر هش ARGON2ID (password_verify مقایسه‌ی زمان-ثابت دارد) */
    public static function verifyRecoveryCode(string $code, string $hash): bool
    {
        return password_verify($code, $hash);
    }

    /** encode به Base32 (RFC 4648) */
    public static function base32Encode(string $data): string
    {
        $out = '';
        $bits = 0;
        $value = 0;
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $value = ($value << 8) | ord($data[$i]);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out .= self::ALPHABET[($value >> $bits) & 0x1F];
            }
        }
        if ($bits > 0) {
            $out .= self::ALPHABET[($value << (5 - $bits)) & 0x1F];
        }
        return $out;
    }

    /** decode از Base32 (RFC 4648) — کاراکتر نامعتبر خطا می‌دهد */
    public static function base32Decode(string $encoded): string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z2-7]/', '', $encoded));
        $out = '';
        $bits = 0;
        $value = 0;
        for ($i = 0, $n = strlen($clean); $i < $n; $i++) {
            $pos = strpos(self::ALPHABET, $clean[$i]);
            if ($pos === false) {
                throw new RuntimeException('invalid base32 character');
            }
            $value = ($value << 5) | $pos;
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($value >> $bits) & 0xFF);
            }
        }
        return $out;
    }
}
