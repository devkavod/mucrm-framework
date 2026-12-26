<?php

namespace MUCRM\engine\support\config;

/**
 * Holds the settings read from the config/ files. A dot reaches values inside arrays and
 * files inside subfolders.
 *
 * Example: config/newfolder/file.php → config::get('newfolder.file.key')
 */
class config
{
    /**
     * All settings, by file name.
     *
     * @var array
     */
    private static $settings = [];

    /**
     * Loads every PHP file of the config folder, subfolders included.
     *
     * A file at the root is reached by its name (app.php → app). A file in a subfolder takes the
     * folder name too (newfolder/file.php → newfolder.file).
     *
     * @param string            $root Absolute path of the config folder, or of the project root.
     * @param list<string>|null $only Reads only these files or folders ('inertia'); null reads them all.
     *
     * @return self
     */
    public static function load($root, ?array $only = null)
    {
        $configPath = rtrim(str_replace(['\\'], '/', (string) $root), '/');

        // Accepts the config folder or the project root.
        if (!str_ends_with($configPath, '/config') && is_dir($configPath . '/config')) {
            $configPath .= '/config';
        }

        if (!is_dir($configPath)) {
            return new self();
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($configPath, \FilesystemIterator::SKIP_DOTS)
        );

        $rootFiles   = [];
        $nestedFiles = [];

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }

            $absolute = str_replace('\\', '/', $file->getPathname());
            $relative = ltrim(substr($absolute, strlen($configPath)), '/');
            $key      = str_replace('/', '.', substr($relative, 0, -4)); // drop the ".php" ending

            if ($key === '' || ($only !== null && !in_array(explode('.', $key)[0], $only, true))) {
                continue;
            }

            if (str_contains($key, '.')) {
                $nestedFiles[$key] = $absolute;
            } else {
                $rootFiles[$key] = $absolute;
            }
        }

        foreach ($rootFiles as $key => $absolute) {
            self::set($key, require $absolute);
        }

        foreach ($nestedFiles as $key => $absolute) {
            self::set($key, require $absolute);
        }

        return new self();
    }

    /**
     * Returns all settings (cache:compile writes them to the production cache).
     *
     * @return array
     */
    public static function all(): array
    {
        return self::$settings;
    }

    /**
     * Changes a setting in memory. The file is not changed.
     *
     * @param string $key Name of the setting, with dots ('app.base_url').
     * @param mixed $value Value to store.
     */
    public static function set($key, $value)
    {
        $keys   = explode('.', $key);
        $config = &self::$settings; // & = the array itself, not a copy

        foreach ($keys as $i => $innerKey) {
            // Not the last part of the name yet.
            if ($i < count($keys) - 1) {
                if (!isset($config[$innerKey]) || !is_array($config[$innerKey])) {
                    $config[$innerKey] = [];
                }
                $config = &$config[$innerKey]; // Go one level down.
            } else {
                // Last part (for example 'base_url'): write the value.
                $config[$innerKey] = $value;
            }
        }
    }

    /**
     * Reads a setting.
     *
     * A dot reaches a value inside another array.
     * Example: config::get('database.sqlserver.host')
     *
     * @param string $key Name of the setting.
     * @param mixed $default Value returned when the setting does not exist.
     *
     * @return mixed
     */
    public static function get($key, $default = null)
    {
        if ($key === 'app.base_url') {
            return \MUCRM\engine\support\url_manager::get_base_url();
        }

        if ($key === 'app.domain') {
            return \MUCRM\engine\support\url_manager::get_domain();
        }

        if ($key === null || $key === '') {
            return self::$settings;
        }

        if (!str_contains($key, '.')) {
            return self::$settings[$key] ?? $default;
        }

        $parts = explode('.', $key);
        $data  = self::$settings;

        foreach ($parts as $part) {
            if (!is_array($data) || !array_key_exists($part, $data)) {
                return $default;
            }
            $data = $data[$part];
        }

        return $data;
    }
}
