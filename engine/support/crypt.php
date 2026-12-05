<?php

namespace MUCRM\engine\support;

use RuntimeException;

/**
 * Criptografia simétrica AES (MUCRM v3).
 *
 * Cipher e chave ficam internos à Engine — não expostos em bootstrap/config.
 *
 * Uso:
 *   Crypt::encrypt('texto');
 *   Crypt::decrypt($payload);
 *   Crypt::encrypt_string('texto');
 *   Crypt::decrypt_string($payload);
 */
class crypt
{
    private const CIPHER = 'AES-256-CBC';

    /**
     * Chave interna da Engine (32 bytes em base64).
     * Não alterar sem recriptografar todos os dados existentes.
     */
    private const KEY = 'base64:ldEX/MiUand9MLOcISMn2PI/z5XXBCHRGBQCRVZl5fA=';

    /**
     * Criptografa um valor (serializa arrays/objetos automaticamente).
     *
     * @param mixed $value
     * @throws RuntimeException
     */
    public static function encrypt(mixed $value): string
    {
        return self::encrypt_string(serialize($value));
    }

    /**
     * Descriptografa um payload gerado por encrypt().
     *
     * @throws RuntimeException
     */
    public static function decrypt(string $payload): mixed
    {
        return unserialize(self::decrypt_string($payload));
    }

    /**
     * Criptografa uma string pura (sem serialize).
     *
     * @throws RuntimeException
     */
    public static function encrypt_string(string $value): string
    {
        $key   = self::key();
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
     * Descriptografa um payload gerado por encrypt_string().
     *
     * @throws RuntimeException
     */
    public static function decrypt_string(string $payload): string
    {
        $key = self::key();

        $decoded = base64_decode($payload, true);

        if ($decoded === false) {
            throw new RuntimeException('MUCRM Crypt: payload inválido.');
        }

        $data = json_decode($decoded, true);

        if (!is_array($data) || !isset($data['iv'], $data['value'], $data['mac'])) {
            throw new RuntimeException('MUCRM Crypt: payload corrompido.');
        }

        $iv  = base64_decode($data['iv'], true);
        $raw = base64_decode($data['value'], true);

        if ($iv === false || $raw === false) {
            throw new RuntimeException('MUCRM Crypt: payload corrompido.');
        }

        if (!hash_equals(self::hash($iv . $raw, $key), (string) $data['mac'])) {
            throw new RuntimeException('MUCRM Crypt: MAC inválido (payload adulterado).');
        }

        $decrypted = openssl_decrypt($raw, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);

        if ($decrypted === false) {
            throw new RuntimeException('MUCRM Crypt: falha ao descriptografar.');
        }

        return $decrypted;
    }

    /**
     * Hash HMAC one-way com a chave da Engine.
     * Ex.: Crypt::make('valor')
     */
    public static function make(string $value): string
    {
        return self::hash($value, self::key());
    }

    /**
     * Compara um valor em texto com um HMAC gerado por make().
     */
    public static function check(string $value, string $hashedValue): bool
    {
        return hash_equals(self::make($value), $hashedValue);
    }

    /**
     * Chave binária de 32 bytes (AES-256).
     *
     * @throws RuntimeException
     */
    protected static function key(): string
    {
        $key = self::KEY;

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            if ($decoded === false || $decoded === '') {
                throw new RuntimeException('MUCRM Crypt: chave interna inválida.');
            }

            $key = $decoded;
        }

        if (strlen($key) !== 32) {
            $key = hash('sha256', $key, true);
        }

        return $key;
    }

    protected static function hash(string $value, string $key): string
    {
        return hash_hmac('sha256', $value, $key);
    }
}
