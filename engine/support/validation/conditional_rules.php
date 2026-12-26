<?php

namespace MUCRM\engine\support\validation;

/**
 * Rules that make a field required (or forbidden) depending on another one. They run before the others;
 * when the condition does not require the field and it came in empty, the other rules do not apply:
 *
 *   'document' => 'required_if:type,pj|cnpj'   // an individual with an empty document passes
 */
trait conditional_rules
{
    /** Required when the other field has one of the values (required_if:type,pj). */
    private function rule_required_if(mixed $value, array $params, string $path): bool
    {
        return !$this->other_field_in($params) || !self::is_empty($value);
    }

    /** Required unless the other field has one of the values (required_unless:type,pf). */
    private function rule_required_unless(mixed $value, array $params, string $path): bool
    {
        return $this->other_field_in($params) || !self::is_empty($value);
    }

    /** Required when any of the other fields was filled (required_with:phone,email). */
    private function rule_required_with(mixed $value, array $params, string $path): bool
    {
        foreach ($params as $other) {
            if (!self::is_empty($this->lookup(trim($other))[1])) {
                return !self::is_empty($value);
            }
        }

        return true;
    }

    /** Required when any of the other fields was left empty (required_without:email). */
    private function rule_required_without(mixed $value, array $params, string $path): bool
    {
        foreach ($params as $other) {
            if (self::is_empty($this->lookup(trim($other))[1])) {
                return !self::is_empty($value);
            }
        }

        return true;
    }

    /** Must come in empty when the other field has one of the values (prohibited_if:type,pf). */
    private function rule_prohibited_if(mixed $value, array $params, string $path): bool
    {
        return !$this->other_field_in($params) || self::is_empty($value);
    }

    /** Must always come in empty (a field the form is not allowed to send). */
    private function rule_prohibited(mixed $value, array $params, string $path): bool
    {
        return self::is_empty($value);
    }

    /**
     * Tells whether the field in params[0] has one of the values in params[1..]. Compared as text;
     * true/false count as '1'/'0' and 'true'/'false', and 'null' matches an empty field.
     *
     * @param list<string> $params
     */
    private function other_field_in(array $params): bool
    {
        if (count($params) < 2) {
            throw new \InvalidArgumentException('A regra precisa do campo e de pelo menos um valor (ex.: required_if:type,pj).');
        }

        $other = $this->lookup(trim($params[0]))[1];

        if (is_array($other) || is_object($other)) {
            return false;
        }

        foreach (array_slice($params, 1) as $expected) {
            $expected = trim($expected);

            if ($expected === 'null' && self::is_empty($other)) {
                return true;
            }

            if (is_bool($other)) {
                if (in_array($expected, $other ? ['1', 'true'] : ['0', 'false'], true)) {
                    return true;
                }

                continue;
            }

            if ($other !== null && (string) $other === $expected) {
                return true;
            }
        }

        return false;
    }
}
