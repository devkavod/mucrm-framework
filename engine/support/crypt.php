<?php

namespace MUCRM\engine\support;

use RuntimeException;

/**
 * Encrypts and decrypts data with the application key (AES-256-CBC). The result also carries
 * an HMAC-SHA256: a signature that shows if someone changed the text. A changed text is refused.
 *
 * The key is system.app_key (see app_key). The current key always encrypts. To decrypt, the
 * current one is tried first, then the previous ones (APP_PREVIOUS_KEYS). After
 * php mucrm key:rotate, what was encrypted before can still be read, and what is written again
 * uses the new key.
 *
 * Usage:
 *   crypt::encrypt(['cpf' => '123.456.789-09']);
 *   crypt::decrypt($payload);
 *   crypt::encrypt_string('text');
 *   crypt::decrypt_string($payload);
 *   crypt::is_current($payload);    // already on the current key?
 *   crypt::reencrypt($payload);     // decrypt with the old key and encrypt with the current one
 *
 * Without an app_key, encrypting throws an error: generate one with php mucrm key:generate.
 * Old data written without a key is read by putting 'legacy' in APP_PREVIOUS_KEYS.
 */
class crypt
{
    private const CIPHER = 'AES-256-CBC';

    /**
     * Encrypts any value. Arrays and objects are turned into text first (serialize).
     *
     * @param mixed $value
     * @throws RuntimeException When there is no app_key.
     */
    public static function encrypt(mixed $value): string
    {
        return self::encrypt_string(serialize($value));
    }

    /**
     * Decrypts what encrypt() returned.
     *
     * @throws RuntimeException When the text was changed or no key opens it.
     */
    public static function decrypt(string $payload): mixed
    {
        [$value, $key] = self::open($payload);

        // Everybody knows the old fixed key, so anyone could have written this data: never create
        // objects from it.
        $trusted = $key !== app_key::material(app_key::legacy());

        return unserialize($value, ['allowed_classes' => $trusted]);
    }

    /**
     * Encrypts text as it is, with the current key.
     *
     * @throws RuntimeException When there is no app_key.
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
     * Decrypts what encrypt_string() returned, with the current key or a previous one.
     *
     * @throws RuntimeException When the text was changed or no key opens it.
     */
    public static function decrypt_string(string $payload): string
    {
        return self::open($payload)[0];
    }

    /**
     * Decrypts and also tells which key worked.
     *
     * @return array{0: string, 1: string} Decrypted text and the key (32 bytes).
     * @throws RuntimeException
     */
    private static function open(string $payload): array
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

        return [$decrypted, $key];
    }

    /**
     * Tells whether the text was encrypted with the current key. false for a previous key or an
     * invalid text. Use it to find what still has to be encrypted again after key:rotate.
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
     * Decrypts with any accepted key and encrypts again with the current one. A text already on
     * the current key comes back unchanged, so there is nothing to save.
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
     * Makes a one-way code (HMAC) of the value with the current key: the same value always gives
     * the same code, and the code cannot be turned back into the value.
     * Example: crypt::make('value')
     */
    public static function make(string $value): string
    {
        return self::hash($value, self::encryption_key());
    }

    /**
     * Tells whether a value matches a code from make(), with the current key or a previous one.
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
     * Returns the key used to encrypt, as 32 bytes.
     *
     * @throws RuntimeException Without system.app_key.
     */
    protected static function encryption_key(): string
    {
        return app_key::material(app_key::require_current('A criptografia (crypt)'));
    }

    /**
     * Returns the keys accepted for decrypting, as 32 bytes each: the current one, then the previous ones.
     *
     * @return list<string>
     */
    protected static function decryption_keys(): array
    {
        return array_values(array_unique(array_map([app_key::class, 'material'], app_key::all())));
    }

    /**
     * Returns the current key. For classes that extend this one and call key().
     */
    protected static function key(): string
    {
        return self::encryption_key();
    }

    /** Calculates the HMAC-SHA256 signature of the text with the key. */
    protected static function hash(string $value, string $key): string
    {
        return hash_hmac('sha256', $value, $key);
    }

    /**
     * Finds the key that made this signature ($mac), or null when none did.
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
     * Splits the encrypted text into its parts.
     *
     * @return array{0: string, 1: string, 2: string} IV (random start value), encrypted data, and signature.
     * @throws RuntimeException When the text is not in the expected format.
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
