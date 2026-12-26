<?php

namespace MUCRM\engine\support\validation;

use MUCRM\engine\auth\password_policy;
use MUCRM\engine\support\translator;

/**
 * The password rule: requires a strong password, as set in config/auth.php (see password_policy).
 *
 *   'password' => 'required|password|confirmed',            // the project's policy
 *   'password' => 'required|password:12,symbols|confirmed', // minimum 12 and a symbol, only here
 *
 * The message lists everything that is missing at once: "The password must be at least 10
 * characters and include uppercase and lowercase letters and numbers."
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
     * Builds the error message with what is missing. It keeps :attribute, which the validator
     * replaces with the field name.
     *
     * @param array<string, mixed> $policy
     * @param list<string>         $missing
     */
    private static function password_message(array $policy, array $missing): string
    {
        if ($missing === ['max']) {
            return translator::get('validation.password_max', ['max' => (string) $policy['max']]);
        }

        // List everything the password needs, so the person gets it right the next time.
        $parts = [];

        foreach (['min', 'letters', 'mixed_case', 'numbers', 'symbols'] as $requirement) {
            // Upper and lower case are already letters: do not ask for letters again.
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
