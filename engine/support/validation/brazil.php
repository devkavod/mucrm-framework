<?php

namespace MUCRM\engine\support\validation;

/**
 * Documentos e contatos do Brasil: CPF, CNPJ (numérico e alfanumérico), CEP e telefone.
 * Aceitam o valor com ou sem máscara. Usados pelas regras cpf, cnpj, cep e phone_br,
 * e livres para o app (importação, formatação).
 *
 *   brazil::is_cnpj('12.ABC.345/01DE-35');   // true (CNPJ alfanumérico)
 *   brazil::is_cpf('529.982.247-25');        // true
 *   brazil::digits('(11) 98765-4321');       // '11987654321'
 */
final class brazil
{
    /** Só os dígitos do texto. */
    public static function digits(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }

    /**
     * CPF: 11 dígitos com os dois dígitos verificadores certos.
     * Sequências repetidas (111.111.111-11) passam no cálculo, mas não existem: são recusadas.
     */
    public static function is_cpf(string $value): bool
    {
        // Só a máscara é tolerada: letras ou outros símbolos invalidam.
        if (!preg_match('/^[\d.\-\s]+$/', $value)) {
            return false;
        }

        $cpf = self::digits($value);

        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        // Cada dígito verificador: soma ponderada (pesos decrescentes até 2), resto de 11.
        for ($length = 9; $length <= 10; $length++) {
            $sum = 0;

            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $cpf[$i] * ($length + 1 - $i);
            }

            $check = ($sum * 10) % 11 % 10;

            if ($check !== (int) $cpf[$length]) {
                return false;
            }
        }

        return true;
    }

    /**
     * CNPJ: 12 caracteres (dígitos ou, a partir de julho de 2026, letras maiúsculas)
     * e 2 dígitos verificadores. Pela regra da Receita, cada caractere vale o código
     * ASCII menos 48: '0'..'9' valem 0..9 e 'A'..'Z' valem 17..42. Letras minúsculas
     * são aceitas e tratadas como maiúsculas.
     */
    public static function is_cnpj(string $value): bool
    {
        if (!preg_match('/^[0-9A-Za-z.\/\-\s]+$/', $value)) {
            return false;
        }

        $cnpj = strtoupper((string) preg_replace('/[.\/\-\s]/', '', $value));

        if (!preg_match('/^[0-9A-Z]{12}[0-9]{2}$/', $cnpj) || preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }

        $weights = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];

        // Primeiro dígito: 12 caracteres com os pesos 5..2, 9..2. Segundo: 13 com 6..2, 9..2.
        for ($length = 12; $length <= 13; $length++) {
            $sum         = 0;
            $usedWeights = array_slice($weights, 13 - $length);

            for ($i = 0; $i < $length; $i++) {
                $sum += (ord($cnpj[$i]) - 48) * $usedWeights[$i];
            }

            $rest  = $sum % 11;
            $check = $rest < 2 ? 0 : 11 - $rest;

            if ($check !== (int) $cnpj[$length]) {
                return false;
            }
        }

        return true;
    }

    /** CEP: 8 dígitos, com ou sem hífen (01310-100). 00000-000 não existe. */
    public static function is_cep(string $value): bool
    {
        if (!preg_match('/^\d{5}-?\d{3}$/', trim($value))) {
            return false;
        }

        return self::digits($value) !== '00000000';
    }

    /**
     * Telefone com DDD: fixo (10 dígitos, número começando de 2 a 8) ou celular
     * (11 dígitos, número começando com 9). Aceita +55 na frente e a máscara
     * comum: (11) 98765-4321, 11 3456-7890, +55 11 98765-4321.
     */
    public static function is_phone(string $value): bool
    {
        if (!preg_match('/^[\d\s()+\-.]+$/', $value)) {
            return false;
        }

        $phone = self::digits($value);

        // 55 na frente só é código do país quando sobra um número completo depois dele.
        if ((strlen($phone) === 12 || strlen($phone) === 13) && str_starts_with($phone, '55')) {
            $phone = substr($phone, 2);
        }

        // DDD: dois dígitos de 1 a 9 (não existe DDD com zero).
        if (!preg_match('/^[1-9]{2}/', $phone)) {
            return false;
        }

        $number = substr($phone, 2);

        return match (strlen($phone)) {
            11      => $number[0] === '9',
            10      => $number[0] >= '2' && $number[0] <= '8',
            default => false,
        };
    }
}
