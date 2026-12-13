<?php

namespace MUCRM\engine\support;

/**
 * As chaves da aplicação: a atual (system.app_key) e as anteriores
 * (system.previous_keys), para trocar a chave sem perder o que já foi cifrado ou assinado.
 *
 *   APP_KEY=9c1f...                      cifra e assina tudo o que é novo
 *   APP_PREVIOUS_KEYS=4be2...,77aa...    só para ler: decifrar e conferir assinatura
 *
 * Quem usa: crypt (e o cast encrypted), a assinatura dos jobs da fila e a URL assinada.
 * Gravar sempre com a atual; ler tentando a atual e depois cada anterior, na ordem.
 *
 * php mucrm key:rotate gera a chave nova e passa a atual para as anteriores.
 *
 * 'legacy' na lista de anteriores aceita a chave fixa que o crypt usava até a 3.34
 * (a mesma em todo projeto): só para ler dados antigos até regravá-los.
 */
final class app_key
{
    /** Nome, na lista de anteriores, da chave fixa do crypt até a 3.34. */
    public const LEGACY = 'legacy';

    /**
     * Chave que o crypt usava até a 3.34, igual em todo projeto (estava no código).
     * Só é aceita para ler, e só quando 'legacy' está em APP_PREVIOUS_KEYS, ou quando o
     * projeto não tem app_key (o comportamento antigo).
     */
    private const LEGACY_KEY = 'base64:ldEX/MiUand9MLOcISMn2PI/z5XXBCHRGBQCRVZl5fA=';

    /**
     * A chave atual, ou null quando não há.
     */
    public static function current(): ?string
    {
        $key = trim((string) (config('system.app_key') ?: ''));

        return $key === '' ? null : $key;
    }

    /**
     * A chave atual; sem ela, lança erro dizendo para que ela faltou.
     *
     * @param string $purpose O que precisava da chave ('A fila', 'URL assinada').
     */
    public static function require_current(string $purpose): string
    {
        $key = self::current();

        if ($key === null) {
            throw new \RuntimeException("{$purpose} precisa da system.app_key: rode php mucrm key:generate.");
        }

        return $key;
    }

    /**
     * As chaves anteriores, na ordem configurada (array ou texto separado por vírgula),
     * sem vazias, sem repetidas e sem a atual. 'legacy' vira a chave fixa antiga.
     *
     * @return list<string>
     */
    public static function previous(): array
    {
        $configured = config('system.previous_keys');

        $list = match (true) {
            is_array($configured)  => $configured,
            is_string($configured) => explode(',', $configured),
            default                => [],
        };

        $current = self::current();
        $keys    = [];

        foreach ($list as $key) {
            $key = trim((string) $key);

            if ($key === '') {
                continue;
            }

            if (strtolower($key) === self::LEGACY) {
                $key = self::LEGACY_KEY;
            }

            if ($key !== $current && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Atual primeiro, depois as anteriores: a ordem para conferir uma assinatura.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        $current = self::current();

        return $current === null ? self::previous() : array_merge([$current], self::previous());
    }

    /**
     * A chave fixa antiga do crypt (ver LEGACY_KEY).
     */
    public static function legacy(): string
    {
        return self::LEGACY_KEY;
    }

    /**
     * 32 bytes para o AES-256 a partir do texto da chave: 'base64:...' é decodificado;
     * qualquer outro texto (o hex de 64 caracteres do key:generate) passa por SHA-256.
     */
    public static function material(string $key): string
    {
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            if ($decoded === false || $decoded === '') {
                throw new \RuntimeException('Chave da aplicação em base64 inválida.');
            }

            $key = $decoded;
        }

        return strlen($key) === 32 ? $key : hash('sha256', $key, true);
    }

    /**
     * Uma chave nova: 64 caracteres hexadecimais (32 bytes aleatórios).
     */
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }
}
