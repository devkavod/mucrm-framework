<?php

namespace MUCRM\engine\support\validation;

/**
 * Brazilian signup rules, with or without a mask:
 *
 *   'cpf'     => 'required|cpf',
 *   'cnpj'    => 'required_if:type,pj|cnpj',       // numeric or alphanumeric (2026)
 *   'zip'     => 'required|cep',
 *   'phone'   => 'nullable|phone_br',
 *   'doc'     => 'required|cpf_cnpj',               // either one
 *
 * The check lives in validation\brazil, free to use outside validation.
 */
trait brazil_rules
{
    private function rule_cpf(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && brazil::is_cpf($value);
    }

    private function rule_cnpj(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && brazil::is_cnpj($value);
    }

    /** CPF or CNPJ (a single document field). */
    private function rule_cpf_cnpj(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && (brazil::is_cpf($value) || brazil::is_cnpj($value));
    }

    private function rule_cep(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && brazil::is_cep($value);
    }

    private function rule_phone_br(mixed $value, array $params, string $path): bool
    {
        return is_string($value) && brazil::is_phone($value);
    }
}
