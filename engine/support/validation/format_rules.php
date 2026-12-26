<?php

namespace MUCRM\engine\support\validation;

/**
 * Rules for the format of a text: regex (a pattern), uuid, ip, json, date_format, and digits.
 *
 *   'code'       => ['required', 'regex:/^[A-Z]{3}-\d{4}$/'],   // regex with | or ,: use a list
 *   'birth_date' => 'required|date_format:d/m/Y',
 *   'zip_digits' => 'digits:8',
 */
trait format_rules
{
    /** Matches the pattern (regex:/^[A-Z]+$/). An invalid pattern throws an error. */
    private function rule_regex(mixed $value, array $params, string $path): bool
    {
        return $this->match_regex($value, $params[0] ?? '') === 1;
    }

    /** Does not match the pattern. */
    private function rule_not_regex(mixed $value, array $params, string $path): bool
    {
        return $this->match_regex($value, $params[0] ?? '') === 0;
    }

    /** UUID (any version): 32 digits (0-9, a-f) in groups of 8-4-4-4-12. */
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

    /** Text that is valid JSON. */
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
     * A date in exactly that format (date_format:d/m/Y). 31/02/2026 does not pass: PHP
     * would turn it into 03/03, so the rule writes the date again and compares it with the original text.
     */
    private function rule_date_format(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && self::parse_date_format($value, $params[0] ?? '') !== null;
    }

    /** Exactly N digits, with no sign, dot, or space (digits:8). */
    private function rule_digits(mixed $value, array $params, string $path): bool
    {
        if (is_int($value) && $value >= 0) {
            $value = (string) $value;
        }

        return is_string($value) && ctype_digit($value) && strlen($value) === (int) ($params[0] ?? 0);
    }

    /**
     * Returns 1 when the value matches the pattern and 0 when it does not. A value that is not text
     * does not match.
     */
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

    /** Reads the date in this exact format; null when it does not follow it. */
    private static function parse_date_format(string $value, string $format): ?\DateTimeImmutable
    {
        if ($format === '') {
            return null;
        }

        // '!' sets what the format does not have to zero. Without it, the time would be the current one.
        $date   = \DateTimeImmutable::createFromFormat('!' . $format, $value);
        $errors = \DateTimeImmutable::getLastErrors();

        if ($date === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $date->format($format) === $value ? $date : null;
    }
}
