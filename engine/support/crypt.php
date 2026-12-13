<?php

namespace MUCRM\engine\support;

use RuntimeException;

/**
 * Criptografia simétrica AES-256-CBC com HMAC-SHA256 (encrypt-then-MAC).
 *
 * A chave é a system.app_key (ver app_key): cifra sempre com a atual e decifra tentando
 * a atual e depois as anteriores (APP_PREVIOUS_KEYS). Depois de php mucrm key:rotate, o
 * que foi cifrado antes continua legível; o que for regravado sai com a chave nova.
 *
 * Uso:
 *   crypt::encrypt(['cpf' => '123.456.789-09']);
 *   crypt::decrypt($payload);
 *   crypt::encrypt_string('texto');
 *   crypt::decrypt_string($payload);
 *   crypt::is_current($payload);    // já está na chave atual?
 *   crypt::reencrypt($payload);     // decifra com a antiga e cifra com a atual
 *
 * Projeto sem app_key continua com a chave fixa de antes (igual em todo projeto, não
 * protege nada de verdade): gere uma com php mucrm key:generate.
 */
class crypt
{
    private const CIPHER = 'AES-256-CBC';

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
     * Criptografa uma string pura (sem serialize), com a chave atual.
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
     * Descriptografa um payload gerado por encrypt_string(), com a chave atual ou uma
     * anterior.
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
     * O payload foi cifrado com a chave atual? false para chave anterior ou payload
     * inválido. Serve para achar o que falta regravar depois de uma rotação.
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
     * Decifra (com qualquer chave aceita) e cifra de novo com a atual. Um payload que já
     * está na chave atual volta igual, sem custo de gravação.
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
     * Hash HMAC one-way com a chave atual.
     * Ex.: crypt::make('valor')
     */
    public static function make(string $value): string
    {
        return self::hash($value, self::encryption_key());
    }

    /**
     * Compara um valor em texto com um HMAC gerado por make(), com a chave atual ou uma
     * anterior.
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
     * Chave binária (32 bytes) para cifrar: a app_key atual ou, sem ela, a fixa antiga.
     */
    protected static function encryption_key(): string
    {
        return app_key::material(app_key::current() ?? app_key::legacy());
    }

    /**
     * Chaves binárias aceitas para decifrar, na ordem: atual e anteriores. Sem app_key,
     * a fixa antiga e as anteriores.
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
     * Mantido para quem estendia a classe: a chave binária atual.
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
     * A chave cujo HMAC confere, ou null.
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
     * IV, texto cifrado e MAC do payload.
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
