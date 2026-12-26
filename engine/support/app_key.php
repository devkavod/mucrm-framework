<?php

namespace MUCRM\engine\support;

/**
 * The application keys: the current one (system.app_key) and the previous ones
 * (system.previous_keys). Keeping the previous ones lets you change the key without losing
 * what was already encrypted or signed.
 *
 *   APP_KEY=9c1f...                      encrypts and signs everything new
 *   APP_PREVIOUS_KEYS=4be2...,77aa...    read only: decrypt and check signatures
 *
 * Used by crypt (and the encrypted cast), queue job signatures, and signed URLs.
 * Always write with the current key; when reading, try the current key, then each previous one, in order.
 *
 * php mucrm key:rotate generates the new key and moves the current one into the previous list.
 *
 * 'legacy' in the previous list accepts the fixed key older projects used (the same one in
 * every project): only to read old data until it is written again.
 */
final class app_key
{
    /** Word that, in the previous-keys list, stands for the old fixed key. */
    public const LEGACY = 'legacy';

    /**
     * The old fixed key, the same in every project and visible in this file, so it protects nothing.
     * Accepted only for reading, and only when 'legacy' is in APP_PREVIOUS_KEYS.
     */
    private const LEGACY_KEY = 'base64:ldEX/MiUand9MLOcISMn2PI/z5XXBCHRGBQCRVZl5fA=';

    /**
     * Returns the current key, or null when there is none.
     */
    public static function current(): ?string
    {
        $key = trim((string) (config('system.app_key') ?: ''));

        return $key === '' ? null : $key;
    }

    /**
     * Returns the current key. Without one, throws an error that says what needed it.
     *
     * @param string $purpose What needed the key ('The queue', 'Signed URL').
     * @throws \RuntimeException When there is no app_key.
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
     * Returns the previous keys, in the configured order (array or comma-separated text). Empty
     * and repeated ones, and the current key, are left out. 'legacy' becomes the old fixed key.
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
     * Returns the current key first, then the previous ones: the order used to check a signature.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        $current = self::current();

        return $current === null ? self::previous() : array_merge([$current], self::previous());
    }

    /**
     * Returns the old fixed key (see LEGACY_KEY).
     */
    public static function legacy(): string
    {
        return self::LEGACY_KEY;
    }

    /**
     * Turns the key text into the 32 bytes AES-256 needs: 'base64:...' is decoded;
     * any other text (the 64 characters from key:generate) goes through SHA-256.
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
     * Creates a new random key: 64 characters (0-9, a-f), made from 32 random bytes.
     */
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }
}
