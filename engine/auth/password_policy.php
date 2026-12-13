<?php

namespace MUCRM\engine\auth;

use MUCRM\engine\http\http;
use MUCRM\engine\support\log;

/**
 * Política de senha: tamanho e mistura de caracteres, e (opcional) a checagem em
 * vazamentos conhecidos. É o que a regra 'password' do validador usa.
 *
 *   // config/auth.php (php mucrm publish:auth)
 *   'password' => [
 *       'min'           => 10,
 *       'letters'       => true,    // pelo menos uma letra
 *       'mixed_case'    => true,    // maiúscula e minúscula
 *       'numbers'       => true,
 *       'symbols'       => false,
 *       'uncompromised' => true,    // recusa senha que apareceu em vazamento
 *   ],
 *
 * A checagem de vazamento usa k-anonimato (Have I Been Pwned): só os 5 primeiros
 * caracteres do SHA-1 da senha saem do servidor; a senha e o hash inteiro, nunca. Se o
 * serviço não responder, a senha é aceita (e fica um aviso no log): o cadastro não para
 * por causa de um serviço de fora.
 */
final class password_policy
{
    /** Padrões quando config/auth.php não diz nada. */
    public const DEFAULTS = [
        'min'           => 8,
        'max'           => 255,
        'letters'       => true,
        'mixed_case'    => false,
        'numbers'       => true,
        'symbols'       => false,
        'uncompromised' => false,
    ];

    /** Endereço do serviço de senhas vazadas (troca nos testes ou por um espelho interno). */
    public const PWNED_ENDPOINT = 'https://api.pwnedpasswords.com/range/';

    /**
     * Política em uso: config auth.password por cima dos padrões.
     *
     * @return array{min: int, max: int, letters: bool, mixed_case: bool, numbers: bool, symbols: bool, uncompromised: bool}
     */
    public static function current(): array
    {
        $configured = config('auth.password');

        return self::normalize(is_array($configured) ? $configured : []);
    }

    /**
     * Política com os parâmetros da regra por cima: 'password:12' troca o mínimo;
     * 'password:12,symbols,uncompromised' também liga as exigências citadas.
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
     * O que falta na senha, na ordem da mensagem: 'min', 'max', 'letters', 'mixed_case',
     * 'numbers', 'symbols'. Lista vazia: passa (sem contar o vazamento).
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
     * Quantas vezes a senha aparece em vazamentos conhecidos (0 = nenhuma), ou null se o
     * serviço não respondeu.
     */
    public static function times_pwned(string $password): ?int
    {
        $hash   = strtoupper(sha1($password));
        $prefix = substr($hash, 0, 5);
        $suffix = substr($hash, 5);

        try {
            // Add-Padding: a resposta vem com linhas falsas, e o tamanho não revela o prefixo.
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
