<?php
declare(strict_types=1);

/**
 * شناسه‌های یکتا — ULID (زمان‌محور، مرتب‌پذیر) و UUID نسخه ۴
 * استفاده:
 *   $id = Ulid::ulid();   // ۲۶ کاراکتر Crockford Base32 مانند 01ARZ3NDEKTSV4RRFFQ69G5FAV
 *   $u  = Ulid::uuid4();  // ۳۶ کاراکتر با فرمت 8-4-4-4-12
 *   Ulid::isUlid($id);    // اعتبارسنجی طول و الفبا
 * ULID = 48 بیت timestamp میلی‌ثانیه + 80 بیت تصادفی؛ مرتب‌سازی لغوی ≈ ترتیب زمانی.
 * الفبای Crockford فاقد I, L, O, U است تا خواندن اشتباه کم شود.
 */

namespace Pure\Utils;

final class Ulid
{
    private const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** تولید ULID با ۴۸ بیت زمان و ۸۰ بیت تصادفی (طول ۲۶) */
    public static function ulid(): string
    {
        $ts = (int) (microtime(true) * 1000);
        $timePart = '';
        for ($i = 9; $i >= 0; $i--) { // ۱۰ کاراکتر × ۵ بیت = ۵۰ بیت (۲ بیت ابتدایی صفر)
            $timePart = self::CROCKFORD[($ts >> ($i * 5)) & 0x1F] . $timePart;
        }
        $bin = '';
        foreach (str_split(random_bytes(10)) as $byte) { // ۸۰ بیت تصادفی
            $bin .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $randomPart = '';
        for ($i = 0; $i < 16; $i++) { // ۱۶ کاراکتر × ۵ بیت = ۸۰ بیت
            $randomPart .= self::CROCKFORD[(int) bindec(substr($bin, $i * 5, 5))];
        }
        return $timePart . $randomPart;
    }

    /** تولید UUID نسخه ۴ بر اساس random_bytes */
    public static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40); // نسخه ۴
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80); // variant استاندارد RFC 4122
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    /** بررسی شکل ULID: طول ۲۶ و الفبای Crockford (حروف کوچک مجاز) */
    public static function isUlid(string $s): bool
    {
        return strlen($s) === 26
            && preg_match('/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]+$/', $s) === 1;
    }
}
