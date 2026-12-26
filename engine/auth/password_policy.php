<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\http\http;
use MUCRM\engine\support\log;

/**
 * Password policy: length and character mix, and (optional) a check against
 * known breaches. This is what the validator's 'password' rule uses.
 *
 *   // config/auth.php (php mucrm publish:auth)
 *   'password' => [
 *       'min'           => 10,
 *       'letters'       => true,    // at least one letter
 *       'mixed_case'    => true,    // upper and lower case
 *       'numbers'       => true,
 *       'symbols'       => false,
 *       'uncompromised' => true,    // refuse a password that showed up in a breach
 *   ],
 *
 * The breach check (Have I Been Pwned) does not reveal the password: only the first 5
 * characters of its SHA-1 leave the server, and the comparison is done here. If the service does
 * not answer, the password is accepted and a warning goes to the log, so an outside service
 * never stops a signup.
 */
final class password_policy
{
    /** Defaults when config/auth.php says nothing. */
    public const DEFAULTS = [
        'min'           => 8,
        'max'           => 255,
        'letters'       => true,
        'mixed_case'    => false,
        'numbers'       => true,
        'symbols'       => false,
        'uncompromised' => false,
    ];

    /** Address of the breached-password service (swap it in tests or for an internal mirror). */
    public const PWNED_ENDPOINT = 'https://api.pwnedpasswords.com/range/';

    /**
     * Policy in use: config auth.password on top of the defaults.
     *
     * @return array{min: int, max: int, letters: bool, mixed_case: bool, numbers: bool, symbols: bool, uncompromised: bool}
     */
    public static function current(): array
    {
        $configured = config('auth.password');

        return self::normalize(is_array($configured) ? $configured : []);
    }

    /**
     * Policy with the rule parameters on top: 'password:12' changes the minimum;
     * 'password:12,symbols,uncompromised' also turns on the requirements it names.
     *
     * @param list<string> $params
     * @return array{min: int, max: int, letters: bool, mixed_case: bool, numbers: bool, symbols: bool, uncompromised: bool}
     */
    public static function with_params(array $params): array
    {
        $policy = self::current();

        foreach ($params as $param) {
            $param = strtolower(trim($param));

            if ($param === '') {
                continue;
            }

            if (ctype_digit($param)) {
                $policy['min'] = (int) $param;

                continue;
            }

            $param = $param === 'mixed' ? 'mixed_case' : $param;

            if (!in_array($param, ['letters', 'mixed_case', 'numbers', 'symbols', 'uncompromised'], true)) {
                throw new \InvalidArgumentException("Regra password: parâmetro desconhecido [{$param}]. Use um número (mínimo), letters, mixed, numbers, symbols ou uncompromised.");
            }

            $policy[$param] = true;
        }

        return $policy;
    }

    /**
     * What the password is missing, in message order: 'min', 'max', 'letters', 'mixed_case',
     * 'numbers', 'symbols'. An empty list means it passes (the breach check is separate).
     *
     * @param array<string, mixed> $policy
     * @return list<string>
     */
    public static function failures(string $password, array $policy): array
    {
        $policy  = self::normalize($policy);
        $missing = [];

        if (mb_strlen($password) < $policy['min']) {
            $missing[] = 'min';
        }

        if (mb_strlen($password) > $policy['max']) {
            $missing[] = 'max';
        }

        if ($policy['letters'] && !preg_match('/\pL/u', $password)) {
            $missing[] = 'letters';
        }

        if ($policy['mixed_case'] && !(preg_match('/\p{Lu}/u', $password) && preg_match('/\p{Ll}/u', $password))) {
            $missing[] = 'mixed_case';
        }

        if ($policy['numbers'] && !preg_match('/\pN/u', $password)) {
            $missing[] = 'numbers';
        }

        if ($policy['symbols'] && !preg_match('/[^\pL\pN\s]/u', $password)) {
            $missing[] = 'symbols';
        }

        return $missing;
    }

    /**
     * How many times the password appears in known breaches (0 = none), or null when the
     * service did not answer.
     */
    public static function times_pwned(string $password): ?int
    {
        $hash   = strtoupper(sha1($password));
        $prefix = substr($hash, 0, 5);
        $suffix = substr($hash, 5);

        try {
            // Add-Padding: the response comes with fake lines, so its size does not show what was asked.
            $response = http::with_headers(['Add-Padding' => 'true', 'User-Agent' => 'MUCRM-Framework'])
                ->timeout(5)
                ->get(self::endpoint() . $prefix);
        } catch (\Throwable $e) {
            log::warning('Checagem de senha vazada indisponível: ' . $e->getMessage());

            return null;
        }

        if (!$response->successful()) {
            log::warning('Checagem de senha vazada indisponível: HTTP ' . $response->status());

            return null;
        }

        foreach (preg_split('/\r?\n/', $response->body()) ?: [] as $line) {
            [$candidate, $count] = array_pad(explode(':', trim($line), 2), 2, '0');

            if (hash_equals($suffix, strtoupper($candidate))) {
                return (int) $count;
            }
        }

        return 0;
    }

    /**
     * Turns every option into the expected type, with sensible minimums.
     *
     * @param array<string, mixed> $policy
     * @return array{min: int, max: int, letters: bool, mixed_case: bool, numbers: bool, symbols: bool, uncompromised: bool}
     */
    private static function normalize(array $policy): array
    {
        $policy = array_merge(self::DEFAULTS, $policy);

        return [
            'min'           => max(1, (int) $policy['min']),
            'max'           => max(1, (int) $policy['max']),
            'letters'       => (bool) $policy['letters'],
            'mixed_case'    => (bool) $policy['mixed_case'],
            'numbers'       => (bool) $policy['numbers'],
            'symbols'       => (bool) $policy['symbols'],
            'uncompromised' => (bool) $policy['uncompromised'],
        ];
    }

    private static function endpoint(): string
    {
        $configured = config('auth.password_pwned_endpoint');

        return is_string($configured) && $configured !== '' ? rtrim($configured, '/') . '/' : self::PWNED_ENDPOINT;
    }
}
