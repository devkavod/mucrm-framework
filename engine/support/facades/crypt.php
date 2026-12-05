<?php

namespace MUCRM\engine\support\facades;

/**
 * facade Crypt — criptografia simétrica AES (MUCRM v3).
 *
 * @method static string encrypt(mixed $value)
 * @method static mixed decrypt(string $payload)
 * @method static string encrypt_string(string $value)
 * @method static string decrypt_string(string $payload)
 * @method static string make(string $value)
 * @method static bool check(string $value, string $hashedValue)
 *
 * @see \MUCRM\engine\support\crypt
 */
class crypt
{
    /**
     * Encaminha chamadas estáticas para App\mucrm\engine\support\crypt.
     */
    public static function __callStatic(string $method, array $arguments)
    {
        return \MUCRM\engine\support\crypt::$method(...$arguments);
    }
}
