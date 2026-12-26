<?php

namespace MUCRM\engine\support;

/**
 * Turns passwords into a hash (a code that cannot be turned back into the password) and
 * checks them.
 *
 *   $user->password = hash::make($password);
 *
 *   if (hash::check($password, $user->password)) { ... }
 */
class hash
{
    /**
     * How the hash is calculated: PHP's default (bcrypt).
     *
     * @var int|string
     */
    public const PASSWORD_ALGORITHM = PASSWORD_DEFAULT;

    /**
     * Turns a password into a hash to store in the database.
     * Example: hash::make('password123')
     *
     * @param string $value
     * @param array $options Extra options such as 'cost' (higher = slower to calculate and harder to guess)
     * @return string
     */
    public static function make(string $value, array $options = []): string
    {
        return password_hash($value, self::PASSWORD_ALGORITHM, $options);
    }

    /**
     * Checks whether the typed password is the one behind the hash.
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
     * Tells whether the password should be stored again, because the way of calculating the hash
     * or its cost changed since then.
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
