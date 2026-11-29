<?php
declare(strict_types=1);

/**
 * Small validation helper. Collects field errors and returns 422 on failure.
 */
final class Validator
{
    private array $errors = [];
    private array $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function required(string $field, ?string $label = null): self
    {
        $v = $this->data[$field] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '') || (is_array($v) && $v === [])) {
            $this->errors[$field] = ($label ?? $field) . ' is required.';
        }
        return $this;
    }

    public function string(string $field, ?int $max = null, bool $allowNull = true): self
    {
        $v = $this->data[$field] ?? null;
        if ($v === null) {
            if (!$allowNull) {
                $this->errors[$field] = "$field is required.";
            }
            return $this;
        }
        if (!is_scalar($v)) {
            $this->errors[$field] = "$field must be a string.";
            return $this;
        }
        if ($max !== null && mb_strlen(trim((string) $v)) > $max) {
            $this->errors[$field] = "$field may not exceed $max characters.";
        }
        return $this;
    }

    public function in(string $field, array $allowed, bool $allowNull = true): self
    {
        $v = $this->data[$field] ?? null;
        if ($v === null && $allowNull) {
            return $this;
        }
        if (!in_array($v, $allowed, true)) {
            $this->errors[$field] = "$field must be one of: " . implode(', ', $allowed) . '.';
        }
        return $this;
    }

    public function int(string $field, ?int $min = null, ?int $max = null, bool $allowNull = true): self
    {
        $v = $this->data[$field] ?? null;
        if (($v === null || $v === '') && $allowNull) {
            return $this;
        }
        if (!is_numeric($v) || (int) $v != $v) {
            $this->errors[$field] = "$field must be an integer.";
            return $this;
        }
        $n = (int) $v;
        if (($min !== null && $n < $min) || ($max !== null && $n > $max)) {
            $this->errors[$field] = "$field is out of range.";
        }
        return $this;
    }

    public function number(string $field, ?float $min = null, ?float $max = null, bool $allowNull = true): self
    {
        $v = $this->data[$field] ?? null;
        if (($v === null || $v === '') && $allowNull) {
            return $this;
        }
        if (!is_numeric($v)) {
            $this->errors[$field] = "$field must be a number.";
            return $this;
        }
        $n = (float) $v;
        if (($min !== null && $n < $min) || ($max !== null && $n > $max)) {
            $this->errors[$field] = "$field is out of range.";
        }
        return $this;
    }

    public function date(string $field, bool $allowNull = true): self
    {
        $v = $this->data[$field] ?? null;
        if (($v === null || $v === '') && $allowNull) {
            return $this;
        }
        $d = DateTime::createFromFormat('Y-m-d', (string) $v);
        if (!$d || $d->format('Y-m-d') !== (string) $v) {
            $this->errors[$field] = "$field must be a valid date (YYYY-MM-DD).";
        }
        return $this;
    }

    public function email(string $field, bool $allowNull = true): self
    {
        $v = $this->data[$field] ?? null;
        if (($v === null || $v === '') && $allowNull) {
            return $this;
        }
        if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
            $this->errors[$field] = "$field must be a valid email address.";
        }
        return $this;
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    public function validate(): void
    {
        if ($this->fails()) {
            Response::validation($this->errors);
        }
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function data(): array
    {
        return $this->data;
    }

    public static function input(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        return $_POST;
    }
}
