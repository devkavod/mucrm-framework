<?php

namespace MUCRM\engine\support;

/**
 * Password hashing (password_hash / password_verify).
 *
 *   $user->password = hash::make($password);
 *
 *   if (hash::check($password, $user->password)) { ... }
 */
class hash
{
    /**
     * Default hash algorithm.
     * PASSWORD_DEFAULT currently uses bcrypt in PHP.
     *
     * @var int|string
     */
    public const PASSWORD_ALGORITHM = PASSWORD_DEFAULT;

    /**
     * Builds a secure hash from a string.
     * Example: hash::make('password123')
     *
     * @param string $value
     * @param array $options Extra options such as 'cost' (processing cost)
     * @return string
     */
    public static function make(string $value, array $options = []): string
    {
        return password_hash($value, self::PASSWORD_ALGORITHM, $options);
    }

    /**
     * Checks whether the plaintext password matches the hash.
     * Example: hash::check('password123', $hashStoredInTheDatabase)
     *
     * @param string $value Password typed by the user
     * @param string $hashedValue Hash stored in the database
     * @return bool
     */
    public static function check(string $value, string $hashedValue): bool
    {
        return password_verify($value, $hashedValue);
    }

    /**
     * Checks whether the hash should be rebuilt.
     * Useful if you later change the server's default algorithm or raise the cost.
     * Example: hash::needs_rehash($hashStoredInTheDatabase)
     *
     * @param string $hashedValue
     * @param array $options
     * @return bool
     */
    public static function needs_rehash(string $hashedValue, array $options = []): bool
    {
        return password_needs_rehash($hashedValue, self::PASSWORD_ALGORITHM, $options);
    }
}
