<?php

namespace MUCRM\engine\support\validation;

/**
 * Checks Brazilian documents and contacts: CPF, CNPJ (numeric and alphanumeric), postal code, and phone.
 * Values are accepted with or without the punctuation (mask). Used by the cpf, cnpj, cep, and phone_br rules,
 * and available to the app (import, formatting).
 *
 *   brazil::is_cnpj('12.ABC.345/01DE-35');   // true (alphanumeric CNPJ)
 *   brazil::is_cpf('529.982.247-25');        // true
 *   brazil::digits('(11) 98765-4321');       // '11987654321'
 */
final class brazil
{
    /** Keeps only the digits of the text. */
    public static function digits(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }

    /**
     * Tells whether the CPF is valid: 11 digits, and the last two match the calculation.
     * The same digit repeated (111.111.111-11) passes the calculation but does not exist, so it is refused.
     */
    public static function is_cpf(string $value): bool
    {
        // Only digits and the usual punctuation are accepted.
        if (!preg_match('/^[\d.\-\s]+$/', $value)) {
            return false;
        }

        $cpf = self::digits($value);

        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        // Calculate each of the last two digits: multiply the previous ones by decreasing numbers
        // that end in 2, add everything, and take the remainder of the division by 11.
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
     * Tells whether the CNPJ is valid: 12 characters (digits or, from July 2026, letters) and 2
     * check digits that match the calculation. In the calculation, each character is worth its
     * ASCII code minus 48: '0'..'9' are 0..9 and 'A'..'Z' are 17..42. Lower case letters count
     * as upper case.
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

        // Same idea as the CPF, with other multipliers: 5 to 2 and then 9 to 2 for the first digit;
        // 6 to 2 and then 9 to 2 for the second.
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

    /**
     * Tells whether the postal code (CEP) has 8 digits, with or without a hyphen (01310-100).
     * 00000-000 does not exist.
     */
    public static function is_cep(string $value): bool
    {
        if (!preg_match('/^\d{5}-?\d{3}$/', trim($value))) {
            return false;
        }

        return self::digits($value) !== '00000000';
    }

    /**
     * Tells whether the phone is valid, with area code: landline (10 digits, number starting
     * from 2 to 8) or mobile (11 digits, number starting with 9). Accepts +55 in front and the
     * usual punctuation: (11) 98765-4321, 11 3456-7890, +55 11 98765-4321.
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
