<?php

namespace MUCRM\engine\support\validation;

/**
 * Regras de cadastro do Brasil, com ou sem máscara:
 *
 *   'cpf'     => 'required|cpf',
 *   'cnpj'    => 'required_if:type,pj|cnpj',       // numérico ou alfanumérico (2026)
 *   'zip'     => 'required|cep',
 *   'phone'   => 'nullable|phone_br',
 *   'doc'     => 'required|cpf_cnpj',               // um ou outro
 *
 * O cálculo fica em validation\brazil, livre para usar fora da validação.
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

    /** CPF ou CNPJ (campo único de documento). */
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
