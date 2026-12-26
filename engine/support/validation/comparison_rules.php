<?php

namespace MUCRM\engine\support\validation;

/**
 * Rules that compare the field with another field or with a fixed value.
 *
 *   'password'   => 'required|min:8|confirmed',            // equal to password_confirmation
 *   'ends_at'    => 'required|date|after:starts_at',        // another field
 *   'due_date'   => 'required|date_format:d/m/Y|after_or_equal:today',
 *   'discount'   => 'numeric|gte:0|lt:total',
 *
 * Dates: the parameter is a field, when that field exists in the data, or a date ('today',
 * '2026-12-31'). With date_format on the same field, both dates are read in that format.
 * Numbers: compared digit by digit, so money has no rounding error ('10.10' > '10.09').
 */
trait comparison_rules
{
    /** Equal to the <field>_confirmation field. */
    private function rule_confirmed(mixed $value, array $params, string $path): bool
    {
        return $value === $this->lookup($path . '_confirmation')[1];
    }

    /** Same value as the other field (compared as text). */
    private function rule_same(mixed $value, array $params, string $path): bool
    {
        return self::same_value($value, $this->lookup($params[0] ?? '')[1]);
    }

    /** A different value from the other field. */
    private function rule_different(mixed $value, array $params, string $path): bool
    {
        return !self::same_value($value, $this->lookup($params[0] ?? '')[1]);
    }

    private function rule_before(mixed $value, array $params, string $path): bool
    {
        return $this->compare_dates($value, $params, fn (int $a, int $b) => $a < $b);
    }

    private function rule_after(mixed $value, array $params, string $path): bool
    {
        return $this->compare_dates($value, $params, fn (int $a, int $b) => $a > $b);
    }

    private function rule_before_or_equal(mixed $value, array $params, string $path): bool
    {
        return $this->compare_dates($value, $params, fn (int $a, int $b) => $a <= $b);
    }

    private function rule_after_or_equal(mixed $value, array $params, string $path): bool
    {
        return $this->compare_dates($value, $params, fn (int $a, int $b) => $a >= $b);
    }

    private function rule_gt(mixed $value, array $params, string $path): bool
    {
        return $this->compare_with($value, $params, fn (int $order) => $order > 0);
    }

    private function rule_gte(mixed $value, array $params, string $path): bool
    {
        return $this->compare_with($value, $params, fn (int $order) => $order >= 0);
    }

    private function rule_lt(mixed $value, array $params, string $path): bool
    {
        return $this->compare_with($value, $params, fn (int $order) => $order < 0);
    }

    private function rule_lte(mixed $value, array $params, string $path): bool
    {
        return $this->compare_with($value, $params, fn (int $order) => $order <= 0);
    }

    private static function same_value(mixed $a, mixed $b): bool
    {
        if (is_scalar($a) && is_scalar($b)) {
            return (string) $a === (string) $b;
        }

        return $a === $b;
    }

    /**
     * Compares the value with the parameter's date (a field or a fixed date).
     *
     * @param list<string>             $params
     * @param callable(int, int): bool $test
     */
    private function compare_dates(mixed $value, array $params, callable $test): bool
    {
        $reference = trim($params[0] ?? '');
        $mine      = $this->timestamp_of($value);

        [$isField, $otherValue] = $this->lookup($reference);
        $other = $isField ? $this->timestamp_of($otherValue) : $this->timestamp_of($reference);

        if ($mine === null || $other === null) {
            return false;
        }

        return $test($mine, $other);
    }

    /**
     * Turns a date into a unix timestamp: a date object, text in the field's date_format, or text
     * that strtotime() understands.
     */
    private function timestamp_of(mixed $value): ?int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $format = $this->current_date_format();

        if ($format !== null) {
            $date = self::parse_date_format($value, $format);

            if ($date !== null) {
                return $date->getTimestamp();
            }
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : $timestamp;
    }

    /** Returns the date_format of the field being validated, when it has one. */
    private function current_date_format(): ?string
    {
        foreach ($this->currentRules as $rule) {
            if ($rule['name'] === 'date_format' && isset($rule['params'][0])) {
                return $rule['params'][0];
            }
        }

        return null;
    }

    /**
     * Compares numbers: the parameter is a field, when it exists in the data, or a number.
     *
     * @param list<string>        $params
     * @param callable(int): bool $test Receives -1 (value is smaller), 0 (equal), or 1 (value is larger).
     */
    private function compare_with(mixed $value, array $params, callable $test): bool
    {
        $reference = trim($params[0] ?? '');

        [$isField, $otherValue] = $this->lookup($reference);
        $other = $isField ? $otherValue : $reference;

        if (!self::is_number($value) || !self::is_number($other)) {
            return false;
        }

        return $test(self::compare_numbers((string) $value, (string) $other));
    }

    private static function is_number(mixed $value): bool
    {
        return (is_int($value) || is_float($value) || is_string($value)) && is_numeric($value);
    }

    /**
     * Compares two numbers written as text, digit by digit: '0.30' == '0.3', '-1' < '0',
     * '100.01' > '100.009'. Only numbers such as 1e3 are compared as float.
     */
    private static function compare_numbers(string $a, string $b): int
    {
        if (stripos($a . $b, 'e') !== false) {
            return (float) $a <=> (float) $b;
        }

        [$signA, $intA, $fracA] = self::split_number($a);
        [$signB, $intB, $fracB] = self::split_number($b);

        if ($signA !== $signB) {
            return $signA <=> $signB;
        }

        if ($signA === 0) {
            return 0;
        }

        // Same sign: the longer integer part is larger; with the same length, compare digit by digit.
        $magnitude = strlen($intA) <=> strlen($intB);

        if ($magnitude === 0) {
            $magnitude = strcmp($intA, $intB) <=> 0;
        }

        if ($magnitude === 0) {
            $length    = max(strlen($fracA), strlen($fracB));
            $magnitude = strcmp(str_pad($fracA, $length, '0'), str_pad($fracB, $length, '0')) <=> 0;
        }

        return $signA * $magnitude;
    }

    /**
     * Splits a number into sign, integer part, and decimals, without useless zeros:
     * '-0012.500' => [-1, '12', '5']; zero => [0, '', ''].
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private static function split_number(string $number): array
    {
        $number = trim($number);
        $sign   = str_starts_with($number, '-') ? -1 : 1;
        $number = ltrim($number, '+-');

        $parts = explode('.', $number, 2);
        $int   = ltrim($parts[0], '0');
        $frac  = rtrim($parts[1] ?? '', '0');

        if ($int === '' && $frac === '') {
            $sign = 0;
        }

        return [$sign, $int, $frac];
    }
}
