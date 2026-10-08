<?php

declare(strict_types=1);

/**
 * Pure\Validation\Validator — سیستم اعتبارسنجی با Rule Objects (سند C-29)
 *
 * استفاده:
 *   $v = (new Validator())->rules(['email' => 'required|email', 'age' => 'required|int|min:1']);
 *   $ok = $v->validate($data);   // $v->errors() => Error Bag
 */
namespace Pure\Validation;

final class Validator
{
    /** @var array<string,string> field => rules */
    private array $ruleMap = [];
    /** @var array<string,array<string,string>> field => rule => message */
    private array $errors = [];

    public function rules(array $map): self
    {
        $this->ruleMap = $map + $this->ruleMap;
        return $this;
    }

    public function validate(array $data): bool
    {
        $this->errors = [];
        foreach ($this->ruleMap as $field => $ruleStr) {
            $value = $data[$field] ?? null;
            foreach (explode('|', $ruleStr) as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $error = self::apply($name, $arg, $field, $value);
                if ($error !== null) { $this->errors[$field][$rule] = $error; }
            }
        }
        return $this->errors === [];
    }

    public function fails(): bool { return $this->errors !== []; }
    /** @return array<string,array<string,string>> */
    public function errors(): array { return $this->errors; }

    /** فقط خطای اول هر فیلد (برای نمایش) */
    public function firstErrors(): array
    {
        return array_map(fn (array $e) => (string) reset($e), $this->errors);
    }

    private static function apply(string $name, ?string $arg, string $field, mixed $v): ?string
    {
        $present = $v !== null && $v !== '' && $v !== [];
        $msg = fn (string $m) => str_replace(':field', $field, $m);
        return match ($name) {
            'required' => $present ? null : $msg(':field الزامی است (required)'),
            'email' => (!$present || filter_var($v, FILTER_VALIDATE_EMAIL)) ? null : $msg(':field ایمیل معتبر نیست'),
            'int' => (!$present || filter_var($v, FILTER_VALIDATE_INT) !== false) ? null : $msg(':field عدد صحیح نیست'),
            'numeric' => (!$present || is_numeric($v)) ? null : $msg(':field عدد نیست'),
            'min' => (!$present || (is_numeric($v) && (float) $v >= (float) $arg) || (is_string($v) && mb_strlen($v) >= (int) $arg))
                ? null : $msg(':field کمتر از حداقل است'),
            'max' => (!$present || (is_numeric($v) && (float) $v <= (float) $arg) || (is_string($v) && mb_strlen($v) <= (int) $arg))
                ? null : $msg(':field بیشتر از حداکثر است'),
            'regex' => (!$present || is_string($v) && preg_match((string) $arg, $v) === 1) ? null : $msg(':field قالب نامعتبر'),
            'in' => (!$present || in_array($v, explode(',', (string) $arg), true)) ? null : $msg(':field مقدار مجاز نیست'),
            'confirmed' => ($v !== null && $v === ($_POST[$field . '_confirmation'] ?? null))
                ? null : $msg('تأیید :field مطابقت ندارد'),
            'url' => (!$present || filter_var($v, FILTER_VALIDATE_URL)) ? null : $msg(':field URL معتبر نیست'),
            'date' => (!$present || strtotime((string) $v) !== false) ? null : $msg(':field تاریخ نامعتبر'),
            'unique' => null, // نیازمند DB — با Rule Object اختصاصی (سند C-29) اعمال می‌شود
            default => $msg("قاعده‌ی ناشناخته: {$name}"),
        };
    }
}

/**
 * Rule Object: rule های پیچیده/وابسته به DB به‌صورت کلاس
 */
interface RuleObject
{
    /** @return string|null خطا یا null */
    public function passes(string $field, mixed $value, array $data): ?string;
}

/** Rule نمونه: یکتایی در DB (Prepared Statement) */
final class UniqueRule implements RuleObject
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $table,
        private readonly string $column,
        private readonly int|string|null $ignoreId = null,
    ) {}

    public function passes(string $field, mixed $value, array $data): ?string
    {
        $sql = "SELECT COUNT(*) AS c FROM {$this->table} WHERE {$this->column} = ?";
        $params = [$value];
        if ($this->ignoreId !== null) { $sql .= ' AND id <> ?'; $params[] = $this->ignoreId; }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return ((int) $stmt->fetch()['c']) === 0 ? null : "{$field} قبلاً ثبت شده است";
    }
}
