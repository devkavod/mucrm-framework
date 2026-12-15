<?php

namespace MUCRM\engine\support;

use RuntimeException;

/**
 * Symmetric AES-256-CBC encryption with HMAC-SHA256 (encrypt-then-MAC).
 *
 * The key is system.app_key (see app_key): always encrypt with the current one and
 * decrypt by trying the current one, then the previous ones (APP_PREVIOUS_KEYS). After
 * php mucrm key:rotate, what was encrypted before stays readable; what is rewritten uses the new key.
 *
 * Usage:
 *   crypt::encrypt(['cpf' => '123.456.789-09']);
 *   crypt::decrypt($payload);
 *   crypt::encrypt_string('text');
 *   crypt::decrypt_string($payload);
 *   crypt::is_current($payload);    // already on the current key?
 *   crypt::reencrypt($payload);     // decrypt with the old key and encrypt with the current one
 *
 * A project with no app_key keeps the old fixed key (the same in every project, which
 * does not really protect anything): generate one with php mucrm key:generate.
 */
class crypt
{
    private const CIPHER = 'AES-256-CBC';

    /**
     * Encrypts a value (arrays and objects are serialized automatically).
     *
     * @param mixed $value
     * @throws RuntimeException
     */
    public static function encrypt(mixed $value): string
    {
        return self::encrypt_string(serialize($value));
    }

    /**
     * Decrypts a payload produced by encrypt().
     *
     * @throws RuntimeException
     */
    public static function decrypt(string $payload): mixed
    {
        return unserialize(self::decrypt_string($payload));
    }

    /**
     * Encrypts a plain string (no serialize), with the current key.
     *
     * @throws RuntimeException
     */
    public static function encrypt_string(string $value): string
    {
        $key   = self::encryption_key();
        $ivLen = openssl_cipher_iv_length(self::CIPHER);

        if ($ivLen === false || $ivLen < 1) {
            throw new RuntimeException('MUCRM Crypt: cipher inválido.');
        }

        $iv = random_bytes($ivLen);

        $encrypted = openssl_encrypt($value, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);

        if ($encrypted === false) {
            throw new RuntimeException('MUCRM Crypt: falha ao criptografar.');
        }

        $mac = self::hash($iv . $encrypted, $key);

        $json = json_encode([
            'iv'    => base64_encode($iv),
            'value' => base64_encode($encrypted),
            'mac'   => $mac,
        ], JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            throw new RuntimeException('MUCRM Crypt: falha ao montar o payload.');
        }

        return base64_encode($json);
    }

    /**
     * Decrypts a payload produced by encrypt_string(), with the current key or a
     * previous one.
     *
     * @throws RuntimeException
     */
    public static function decrypt_string(string $payload): string
    {
        [$iv, $raw, $mac] = self::parse($payload);

        $key = self::key_for($iv . $raw, $mac);

        if ($key === null) {
            throw new RuntimeException('MUCRM Crypt: MAC inválido (payload adulterado ou de outra chave).');
        }

        $decrypted = openssl_decrypt($raw, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);

        if ($decrypted === false) {
            throw new RuntimeException('MUCRM Crypt: falha ao descriptografar.');
        }

        return $decrypted;
    }

    /**
     * Was the payload encrypted with the current key? false for a previous key or an
     * invalid payload. Use it to find what still needs rewriting after a rotation.
     */
    public static function is_current(string $payload): bool
    {
        try {
            [$iv, $raw, $mac] = self::parse($payload);
        } catch (RuntimeException) {
            return false;
        }

        return hash_equals(self::hash($iv . $raw, self::encryption_key()), $mac);
    }

    /**
     * Decrypts (with any accepted key) and encrypts again with the current one. A payload
     * already on the current key comes back unchanged, with no write cost.
     *
     * @throws RuntimeException
     */
    public static function reencrypt(string $payload): string
    {
        if (self::is_current($payload)) {
            return $payload;
        }

        return self::encrypt_string(self::decrypt_string($payload));
    }

    /**
     * One-way HMAC with the current key.
     * Example: crypt::make('value')
     */
    public static function make(string $value): string
    {
        return self::hash($value, self::encryption_key());
    }

    /**
     * Compares a plaintext value with an HMAC produced by make(), using the current key
     * or a previous one.
     */
    public static function check(string $value, string $hashedValue): bool
    {
        foreach (self::decryption_keys() as $key) {
            if (hash_equals(self::hash($value, $key), $hashedValue)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Binary key (32 bytes) used to encrypt: the current app_key or, without one, the old fixed key.
     */
    protected static function encryption_key(): string
    {
        return app_key::material(app_key::current() ?? app_key::legacy());
    }

    /**
     * Binary keys accepted for decrypting, in order: current, then previous. With no app_key,
     * the old fixed key and the previous ones.
     *
     * @return list<string>
     */
    protected static function decryption_keys(): array
    {
        $keys = app_key::current() === null
            ? array_merge([app_key::legacy()], app_key::previous())
            : app_key::all();

        return array_values(array_unique(array_map([app_key::class, 'material'], $keys)));
    }

    /**
     * Kept for anyone who extended the class: the current binary key.
     */
    protected static function key(): string
    {
        return self::encryption_key();
    }

    protected static function hash(string $value, string $key): string
    {
        return hash_hmac('sha256', $value, $key);
    }

    /**
     * The key whose HMAC matches, or null.
     */
    private static function key_for(string $data, string $mac): ?string
    {
        foreach (self::decryption_keys() as $key) {
            if (hash_equals(self::hash($data, $key), $mac)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * IV, ciphertext, and MAC of the payload.
     *
     * @return array{0: string, 1: string, 2: string}
     * @throws RuntimeException
     */
    private static function parse(string $payload): array
    {
        $decoded = base64_decode($payload, true);

        if ($decoded === false) {
            throw new RuntimeException('MUCRM Crypt: payload inválido.');
        }

        $data = json_decode($decoded, true);

        if (!is_array($data) || !isset($data['iv'], $data['value'], $data['mac']) || !is_string($data['mac'])) {
            throw new RuntimeException('MUCRM Crypt: payload corrompido.');
        }

        $iv  = base64_decode((string) $data['iv'], true);
        $raw = base64_decode((string) $data['value'], true);

        if ($iv === false || $raw === false) {
            throw new RuntimeException('MUCRM Crypt: payload corrompido.');
        }

        return [$iv, $raw, $data['mac']];
    }
}
