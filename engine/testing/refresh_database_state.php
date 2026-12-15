<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\support\env;

/**
 * refresh_database state for the process (a static property on a trait is one per
 * test class; migrate:fresh runs once per process).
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
