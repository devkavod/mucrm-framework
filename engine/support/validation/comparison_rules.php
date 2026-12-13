<?php

namespace MUCRM\engine\support\validation;

/**
 * Comparação com outro campo ou com um valor fixo.
 *
 *   'password'   => 'required|min:8|confirmed',            // igual a password_confirmation
 *   'ends_at'    => 'required|date|after:starts_at',        // outro campo
 *   'due_date'   => 'required|date_format:d/m/Y|after_or_equal:today',
 *   'discount'   => 'numeric|gte:0|lt:total',
 *
 * Datas: o parâmetro é um campo, se ele existir nos dados, ou uma data ('today',
 * '2026-12-31'). Com date_format no mesmo campo, as duas datas são lidas nesse formato.
 * Números: comparados como texto decimal exato ('10.10' > '10.09', sem float).
 */
trait comparison_rules
{
    /** Igual ao campo <campo>_confirmation. */
    private function rule_confirmed(mixed $value, array $params, string $path): bool
    {
        return $value === $this->lookup($path . '_confirmation')[1];
    }

    /** Mesmo valor do outro campo (comparado como texto). */
    private function rule_same(mixed $value, array $params, string $path): bool
    {
        return self::same_value($value, $this->lookup($params[0] ?? '')[1]);
    }

    /** Valor diferente do outro campo. */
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

    // ------------------------------------------------------------------

    private static function same_value(mixed $a, mixed $b): bool
    {
        if (is_scalar($a) && is_scalar($b)) {
            return (string) $a === (string) $b;
        }

        return $a === $b;
    }

    /**
     * Compara o valor com a data do parâmetro (campo ou data fixa).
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
     * Timestamp de uma data: DateTimeInterface, o formato do date_format do campo
     * ou o que o strtotime entende.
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

    /** Formato do date_format das regras do campo em validação, se houver. */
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
     * Compara números: o parâmetro é um campo, se existir nos dados, ou um número.
     *
     * @param list<string>        $params
     * @param callable(int): bool $test Recebe -1, 0 ou 1 (valor em relação ao parâmetro).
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
     * Compara dois números em texto sem passar por float: '0.30' == '0.3', '-1' < '0',
     * '100.01' > '100.009'. Notação científica (1e3) cai no float.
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

        // Mesmo sinal: compara a magnitude (parte inteira pelo tamanho, depois dígito a dígito).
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
