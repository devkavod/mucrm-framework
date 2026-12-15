<?php

namespace MUCRM\engine\support\config;

/**
 * Holds the global MUCRM application settings.
 * Nested arrays and files in subfolders are reached with dot notation.
 *
 * Example: config/newfolder/file.php → config::get('newfolder.file.key')
 */
class config
{
    /**
     * Central store of configuration keys and values.
     *
     * @var array
     */
    private static $settings = [];

    /**
     * Loads every PHP configuration file, recursively.
     *
     * Files at the root become the filename key (app.php → app).
     * Files in subfolders use dot notation from the relative path
     * (newfolder/file.php → newfolder.file).
     *
     * @param string $root Absolute path of config (or the legacy project root).
     *
     * @return self
     */
    public static function load($root)
    {
        $configPath = rtrim(str_replace(['\\'], '/', (string) $root), '/');

        // Accepts either the config folder path or the project root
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
            $key      = str_replace('/', '.', substr($relative, 0, -4)); // drop .php

            if ($key === '') {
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
     * Returns the full configuration store (useful for a production cache).
     *
     * @return array
     */
    public static function all(): array
    {
        return self::$settings;
    }

    /**
     * Sets a configuration value.
     *
     * @param string $key Configuration key.
     * @param mixed $value Value to store.
     */
    public static function set($key, $value)
    {
        $keys   = explode('.', $key);
        $config = &self::$settings; // Reference into the original array

        foreach ($keys as $i => $innerKey) {
            // Still walking toward the last segment of the dotted key
            if ($i < count($keys) - 1) {
                if (!isset($config[$innerKey]) || !is_array($config[$innerKey])) {
                    $config[$innerKey] = [];
                }
                $config = &$config[$innerKey]; // Step one level down
            } else {
                // Last segment (for example 'base_url'): set the value
                $config[$innerKey] = $value;
            }
        }
    }

    /**
     * Reads a configuration value.
     *
     * Dot syntax reaches into nested arrays.
     * Example: config::get('database.sqlserver.host')
     *
     * @param string $key Configuration key (supports dot notation).
     * @param mixed $default Value returned when the key is missing.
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
