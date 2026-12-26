<?php

namespace MUCRM\engine\support\facades;

/**
 * Short way to use support\crypt, which encrypts and decrypts with the application key.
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
     * Sends the call to \MUCRM\engine\support\crypt.
     */
    public static function __callStatic(string $method, array $arguments)
    {
        return \MUCRM\engine\support\crypt::$method(...$arguments);
    }
}
