<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\support\env;

/**
 * Remembers, for all the test classes, that migrate:fresh already ran. It is a separate class
 * because a static property in a trait has one copy per test class.
 *
 * @internal
 */
final class refresh_database_state
{
    public static bool $migrated = false;

    /** @return array<string, string> */
    public static function env_file(string $file): array
    {
        return is_file($file) ? env::parse((string) file_get_contents($file)) : [];
    }
}
