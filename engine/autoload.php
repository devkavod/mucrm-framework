<?php

/**
 * Constants with the project folders and the env() function. Composer loads this file by itself
 * ("files" in the package composer.json), so they exist before the framework starts.
 *
 * - MUCRM_ROOT:      application root (the project that installed the package).
 * - MUCRM_BASE_PATH: the same root, using "/" as the separator.
 * - MUCRM_APP_PATH:  the application's app/ directory.
 *
 * Also env(), which the config/ files use to read .env.
 *
 * The root comes from Composer (InstalledVersions::getRootPackage()), so this works
 * with the engine in vendor/ or in any folder. A constant already defined (for example
 * by tests) is left as-is.
 */

if (!defined('MUCRM_ROOT')) {
    $mucrmRoot = class_exists(\Composer\InstalledVersions::class)
        ? (string) (\Composer\InstalledVersions::getRootPackage()['install_path'] ?? '')
        : '';

    if ($mucrmRoot === '') {
        // No Composer 2: the engine lives in app/engine, so the root is two levels up.
        $mucrmRoot = dirname(__DIR__, 2);
    }

    define('MUCRM_ROOT', rtrim(realpath($mucrmRoot) ?: $mucrmRoot, '/\\'));

    unset($mucrmRoot);
}

if (!defined('MUCRM_BASE_PATH')) {
    define('MUCRM_BASE_PATH', str_replace('\\', '/', (string) MUCRM_ROOT));
}

if (!defined('MUCRM_APP_PATH')) {
    define('MUCRM_APP_PATH', MUCRM_ROOT . DIRECTORY_SEPARATOR . 'app');
}

if (!function_exists('env')) {
    /**
     * A .env value from the project root (or the server environment), for config/ files:
     * 'host' => env('DB_HOST', '127.0.0.1').
     *
     * Lives here, not in core/helpers.php, because config/system.php is also read
     * before boot (generators, key:generate, installers).
     */
    function env(string $key, mixed $default = null): mixed
    {
        return \MUCRM\engine\support\env::get($key, $default);
    }
}
