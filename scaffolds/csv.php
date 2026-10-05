<?php
declare(strict_types=1);

/**
 * ابزار CSV — خواندن جریانی با Generator، نوشتن با BOM و تبدیل‌های آرایه‌ای
 * استفاده:
 *   foreach (Csv::read('in.csv') as $row) { ... }       // skipHeader=true پیش‌فرض
 *   $n = Csv::write('out.csv', ['id', 'name'], $rows);  // با BOM UTF-8
 *   $rows = Csv::fromArrays([[1, 'a'], [2, 'b']]);       // همه‌ی خانه‌ها رشته
 *   $assoc = Csv::toAssociative(['id', 'name'], $rows);  // ردیف‌های انجمنی
 * BOM در ابتدای فایل خوانده می‌شود تا خروجی در اکسل درست نمایش داده شود.
 */

namespace Pure\Data;

use Generator;
use RuntimeException;

final class Csv
{
    /** خواندن جریانی فایل CSV (مصرف حافظه کم) با حذف BOM */
    public static function read(string $path, bool $skipHeader = true): Generator
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('cannot open csv file: ' . $path);
        }
        try {
            if (fread($handle, 3) !== "\xEF\xBB\xBF") {
                rewind($handle); // BOM نبود؛ بازگشت به ابتدای فایل
            }
            $headerSeen = false;
            while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
                if ($row === [null] || $row === []) {
                    continue; // رد خط خالی
                }
                if ($skipHeader && !$headerSeen) {
                    $headerSeen = true;
                    continue; // رد سرستون‌ها
                }
                yield $row;
            }
        } finally {
            fclose($handle);
        }
    }

    /** نوشتن CSV با BOM UTF-8؛ مقدار بازگشتی: تعداد ردیف‌های داده */
    public static function write(string $path, array $header, iterable $rows): int
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('cannot open csv file for write: ' . $path);
        }
        try {
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $header, ',', '"', '\\');
            $count = 0;
            foreach ($rows as $row) {
                fputcsv($handle, array_map('strval', array_values((array) $row)), ',', '"', '\\');
                $count++;
            }
        } finally {
            fclose($handle);
        }
        return $count;
    }

    /** تبدیل آرایه‌ی آرایه‌ها به ردیف‌های رشته‌ای آماده‌ی CSV */
    public static function fromArrays(array $rows): array
    {
        return array_map(
            static fn(array $row): array => array_map('strval', array_values($row)),
            $rows
        );
    }

    /** ترکیب سرستون و ردیف‌ها به آرایه‌ی انجمنی */
    public static function toAssociative(array $header, array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $values = array_map('strval', array_values((array) $row));
            $values = array_pad(array_slice($values, 0, count($header)), count($header), '');
            $out[] = array_combine($header, $values);
        }
        return $out;
    }
}
