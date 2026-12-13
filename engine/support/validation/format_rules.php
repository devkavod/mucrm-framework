<?php

namespace MUCRM\engine\support\validation;

/**
 * Formato do texto: regex, uuid, ip, json, date_format e digits.
 *
 *   'code'       => ['required', 'regex:/^[A-Z]{3}-\d{4}$/'],   // regex com | ou ,: use lista
 *   'birth_date' => 'required|date_format:d/m/Y',
 *   'zip_digits' => 'digits:8',
 */
trait format_rules
{
    /** Casa com a expressão (regex:/^[A-Z]+$/). Expressão inválida é erro de quem escreveu. */
    private function rule_regex(mixed $value, array $params, string $path): bool
    {
        return $this->match_regex($value, $params[0] ?? '') === 1;
    }

    /** Não casa com a expressão. */
    private function rule_not_regex(mixed $value, array $params, string $path): bool
    {
        return $this->match_regex($value, $params[0] ?? '') === 0;
    }

    /** UUID em texto (qualquer versão): 8-4-4-4-12 hexadecimais. */
    private function rule_uuid(mixed $value, array $params, string $path): bool
    {
        return is_string($value)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    private function rule_ip(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    private function rule_ipv4(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    private function rule_ipv6(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    /** Texto com JSON válido. */
    private function rule_json(mixed $value, array $params, string $path): bool
    {
        if (!is_string($value) || trim($value) === '') {
            return false;
        }

        if (function_exists('json_validate')) {
            return json_validate($value);
        }

        json_decode($value);

        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Data exatamente no formato (date_format:d/m/Y). 31/02/2026 não passa: o PHP
     * viraria 03/03, e a regra confere que a data lida volta igual ao texto.
     */
    private function rule_date_format(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && self::parse_date_format($value, $params[0] ?? '') !== null;
    }

    /** Exatamente N dígitos, sem sinal, ponto ou espaço (digits:8). */
    private function rule_digits(mixed $value, array $params, string $path): bool
    {
        if (is_int($value) && $value >= 0) {
            $value = (string) $value;
        }

        return is_string($value) && ctype_digit($value) && strlen($value) === (int) ($params[0] ?? 0);
    }

    // ------------------------------------------------------------------

    /** 1 casou, 0 não casou (valor que não é texto não casa). */
    private function match_regex(mixed $value, string $pattern): int
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return -1;
        }

        $result = @preg_match($pattern, (string) $value);

        if ($result === false) {
            throw new \InvalidArgumentException("Expressão regular inválida na validação: [{$pattern}].");
        }

        return $result;
    }

    /** Lê a data no formato exato, ou null. */
    private static function parse_date_format(string $value, string $format): ?\DateTimeImmutable
    {
        if ($format === '') {
            return null;
        }

        // '!' zera as partes que o formato não tem (hora 00:00, não a hora atual).
        $date   = \DateTimeImmutable::createFromFormat('!' . $format, $value);
        $errors = \DateTimeImmutable::getLastErrors();

        if ($date === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $date->format($format) === $value ? $date : null;
    }
}
