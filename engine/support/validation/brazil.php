<?php

namespace MUCRM\engine\support\validation;

/**
 * Brazilian documents and contacts: CPF, CNPJ (numeric and alphanumeric), postal code, and phone.
 * Values are accepted with or without a mask. Used by the cpf, cnpj, cep, and phone_br rules,
 * and available to the app (import, formatting).
 *
 *   brazil::is_cnpj('12.ABC.345/01DE-35');   // true (alphanumeric CNPJ)
 *   brazil::is_cpf('529.982.247-25');        // true
 *   brazil::digits('(11) 98765-4321');       // '11987654321'
 */
final class brazil
{
    /** Digits only, stripped from the text. */
    public static function digits(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }

    /**
     * CPF: 11 digits with both check digits correct.
     * Repeated sequences (111.111.111-11) pass the math but do not exist, so they are refused.
     */
    public static function is_cpf(string $value): bool
    {
        // Only the mask is tolerated: letters or other symbols make it invalid.
        if (!preg_match('/^[\d.\-\s]+$/', $value)) {
            return false;
        }

        $cpf = self::digits($value);

        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        // Each check digit: weighted sum (weights counting down to 2), remainder of 11.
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
     * CNPJ: 12 characters (digits or, from July 2026, uppercase letters)
     * and 2 check digits. Under the Receita rule, each character is its ASCII
     * code minus 48: '0'..'9' are 0..9 and 'A'..'Z' are 17..42. Lowercase letters
     * are accepted and treated as uppercase.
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

        // First digit: 12 characters with weights 5..2, 9..2. Second: 13 with 6..2, 9..2.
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

    /** Postal code: 8 digits, with or without a hyphen (01310-100). 00000-000 does not exist. */
    public static function is_cep(string $value): bool
    {
        if (!preg_match('/^\d{5}-?\d{3}$/', trim($value))) {
            return false;
        }

        return self::digits($value) !== '00000000';
    }

    /**
     * Phone with area code: landline (10 digits, number starting from 2 to 8) or mobile
     * (11 digits, number starting with 9). Accepts a leading +55 and the usual
     * mask: (11) 98765-4321, 11 3456-7890, +55 11 98765-4321.
     */
    public static function is_phone(string $value): bool
    {
        if (!preg_match('/^[\d\s()+\-.]+$/', $value)) {
            return false;
        }

        $phone = self::digits($value);

        // A leading 55 is the country code only when a full number remains after it.
        if ((strlen($phone) === 12 || strlen($phone) === 13) && str_starts_with($phone, '55')) {
            $phone = substr($phone, 2);
        }

        // Area code: two digits from 1 to 9 (an area code with zero does not exist).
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
