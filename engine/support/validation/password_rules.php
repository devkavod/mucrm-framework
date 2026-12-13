<?php

namespace MUCRM\engine\support\validation;

use MUCRM\engine\auth\password_policy;
use MUCRM\engine\support\translator;

/**
 * Regra password: senha forte pela política de config/auth.php (ver password_policy).
 *
 *   'password' => 'required|password|confirmed',            // a política do projeto
 *   'password' => 'required|password:12,symbols|confirmed', // mínimo 12 e símbolo, só aqui
 *
 * A mensagem diz tudo o que falta de uma vez: "A senha precisa ter pelo menos 10
 * caracteres, letras maiúsculas e minúsculas e números."
 */
trait password_rules
{
    private function rule_password(mixed $value, array $params, string $path): bool|string
    {
        if (!is_string($value)) {
            return false;
        }

        $policy  = password_policy::with_params($params);
        $missing = password_policy::failures($value, $policy);

        if ($missing !== []) {
            return self::password_message($policy, $missing);
        }

        if ($policy['uncompromised'] && (password_policy::times_pwned($value) ?? 0) > 0) {
            return translator::get('validation.password_uncompromised');
        }

        return true;
    }

    /**
     * Texto com o que falta. Fica com :attribute para o validador trocar pelo nome do campo.
     *
     * @param array<string, mixed> $policy
     * @param list<string>         $missing
     */
    private static function password_message(array $policy, array $missing): string
    {
        if ($missing === ['max']) {
            return translator::get('validation.password_max', ['max' => (string) $policy['max']]);
        }

        // Lista completa do que a política pede, para a pessoa acertar na próxima.
        $parts = [];

        foreach (['min', 'letters', 'mixed_case', 'numbers', 'symbols'] as $requirement) {
            // Maiúscula e minúscula já são letras: não repete.
            if ($requirement === 'letters' && $policy['mixed_case']) {
                continue;
            }

            if ($requirement === 'min' || $policy[$requirement]) {
                $parts[] = translator::get('validation.password_parts.' . $requirement, ['min' => (string) $policy['min']]);
            }
        }

        $last = array_pop($parts);
        $list = $parts === [] ? $last : implode(', ', $parts) . ' ' . translator::get('validation.password_parts.and') . ' ' . $last;

        return translator::get('validation.password', ['requirements' => $list]);
    }
}
