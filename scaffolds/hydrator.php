<?php
declare(strict_types=1);

/**
 * هیدراتور موجودیت — تبدیل ردیف دیتابیس به شیء با استفاده از Reflection
 * استفاده:
 *   final class User {
 *       public function __construct(
 *           public readonly int $id,
 *           public readonly string $name,
 *           public readonly UserStatus $status,   // BackedEnum
 *           public readonly bool $active = false, // مقدار پیش‌فرض
 *       ) {}
 *   }
 *   $user = EntityHydrator::hydrate($row, User::class);
 * انواع int/float/bool/string با match cast می‌شوند؛ برای BackedEnum از ::from
 * استفاده می‌شود و اگر ستون غایب باشد مقدار پیش‌فرض پارامتر (یا null) گذاشته می‌شود.
 */

namespace Pure\Db;

use BackedEnum;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;

final class EntityHydrator
{
    /** ساخت شیء از کلاس با پر کردن constructor از روی ردیف */
    public static function hydrate(array $row, string $class): object
    {
        if (!class_exists($class)) {
            throw new RuntimeException('class not found: ' . $class);
        }
        $ref = new ReflectionClass($class);
        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            return $ref->newInstance();
        }
        $args = [];
        foreach ($ctor->getParameters() as $param) {
            $name = $param->getName();
            if (array_key_exists($name, $row)) {
                $args[] = self::cast($row[$name], $param);
                continue;
            }
            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } elseif ($param->allowsNull()) {
                $args[] = null;
            } else {
                throw new RuntimeException('missing column for constructor parameter: ' . $name);
            }
        }
        return $ref->newInstanceArgs($args);
    }

    /** تبدیل مقدار خام به نوع مورد انتظار پارامتر constructor */
    private static function cast(mixed $value, ReflectionParameter $param): mixed
    {
        if ($value === null) {
            return null;
        }
        $type = $param->getType();
        if (!$type instanceof ReflectionNamedType) {
            return $value;
        }
        if ($type->isBuiltin()) {
            return self::castBuiltin($value, $type->getName());
        }
        $class = $type->getName();
        if (is_subclass_of($class, BackedEnum::class)) {
            return $class::from($value); // مقدار سازگار با backing type
        }
        return $value;
    }

    /** cast برای انواع درون‌ساخت با match */
    private static function castBuiltin(mixed $value, string $type): mixed
    {
        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => (bool) $value,
            'string' => (string) $value,
            default => $value,
        };
    }
}
