<?php

namespace MUCRM\engine\support\validation;

/**
 * Obrigatoriedade que depende de outro campo. Rodam antes das demais regras;
 * quando a condição não pede o campo e ele veio vazio, as outras regras não se aplicam:
 *
 *   'document' => 'required_if:type,pj|cnpj'   // PF com documento vazio passa
 */
trait conditional_rules
{
    /** Obrigatório quando o outro campo tem um dos valores (required_if:type,pj). */
    private function rule_required_if(mixed $value, array $params, string $path): bool
    {
        return !$this->other_field_in($params) || !self::is_empty($value);
    }

    /** Obrigatório, a não ser que o outro campo tenha um dos valores (required_unless:type,pf). */
    private function rule_required_unless(mixed $value, array $params, string $path): bool
    {
        return $this->other_field_in($params) || !self::is_empty($value);
    }

    /** Obrigatório quando algum dos outros campos foi preenchido (required_with:phone,email). */
    private function rule_required_with(mixed $value, array $params, string $path): bool
    {
        foreach ($params as $other) {
            if (!self::is_empty($this->lookup(trim($other))[1])) {
                return !self::is_empty($value);
            }
        }

        return true;
    }

    /** Obrigatório quando algum dos outros campos ficou vazio (required_without:email). */
    private function rule_required_without(mixed $value, array $params, string $path): bool
    {
        foreach ($params as $other) {
            if (self::is_empty($this->lookup(trim($other))[1])) {
                return !self::is_empty($value);
            }
        }

        return true;
    }

    /** Deve vir vazio quando o outro campo tem um dos valores (prohibited_if:type,pf). */
    private function rule_prohibited_if(mixed $value, array $params, string $path): bool
    {
        return !$this->other_field_in($params) || self::is_empty($value);
    }

    /** Deve vir vazio sempre (campo que o formulário não pode mandar). */
    private function rule_prohibited(mixed $value, array $params, string $path): bool
    {
        return self::is_empty($value);
    }

    /**
     * O campo params[0] tem um dos valores params[1..]? Compara como texto;
     * true/false valem '1'/'0' e 'true'/'false', e 'null' casa com o campo vazio.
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
