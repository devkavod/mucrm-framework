<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\support\env;

/**
 * Estado do refresh_database no processo (propriedade estática em trait fica uma por
 * classe de teste; o migrate:fresh é um por processo).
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
