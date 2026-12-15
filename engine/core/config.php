<?php

namespace MUCRM\engine\core;

/**
 * Configuration repository read by the config() helper.
 *
 * Each file under config/ becomes a dot-notation key: config/system.php
 * is 'system' and config/webshop/options.php is 'webshop.options'.
 *
 *   config('system.environment');
 *   config('mail.port', 587);   // default when the key is missing
 *
 * Boot keeps this repository in sync with support\config\config.
 */
final class config
{
    /** @var array<string, mixed> */
    private static array $items = [];

    /**
     * Reloads configuration. Root files are read before nested ones,
     * which are merged into them.
     *
     * @param string $root The config directory, or a project root that contains it.
     */
    public static function load(string $root): void
    {
        self::$items = [];

        $configPath = rtrim(str_replace('\\', '/', $root), '/');

        if (!str_ends_with($configPath, '/config') && is_dir($configPath . '/config')) {
            $configPath .= '/config';
        }

        if (!is_dir($configPath)) {
            return;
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
            $key      = str_replace('/', '.', substr($relative, 0, -4));

            if ($key === '') {
                continue;
            }

            if (str_contains($key, '.')) {
                $nestedFiles[$key] = $absolute;
            } else {
                $rootFiles[$key] = $absolute;
            }
        }

        // Root files first (webshop.php), then nested ones (webshop/excellent_options.php),
        // so they merge into the array already loaded, same as support/config.
        foreach ($rootFiles as $key => $absolute) {
            self::dot_set($key, require $absolute);
        }

        foreach ($nestedFiles as $key => $absolute) {
            self::dot_set($key, require $absolute);
        }
    }

    /**
     * Reads a value by dot notation. 'app.base_url' and 'app.domain' are
     * resolved by url_manager.
     *
     * @param string|null $key     Key; null or '' returns every setting.
     * @param mixed       $default Returned when the key does not exist.
     */
    public static function get(?string $key = null, mixed $default = null): mixed
    {
        if ($key === 'app.base_url') {
            return \MUCRM\engine\support\url_manager::get_base_url();
        }

        if ($key === 'app.domain') {
            return \MUCRM\engine\support\url_manager::get_domain();
        }

        if ($key === null || $key === '') {
            return self::$items;
        }

        $segments = explode('.', $key);
        $current  = self::$items;

        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }

            $current = $current[$segment];
        }

        return $current;
    }

    /**
     * Sets a value in memory, without writing the file.
     *
     * @param string $key   Dot-notation key.
     * @param mixed  $value Value.
     */
    public static function set(string $key, mixed $value): void
    {
        self::dot_set($key, $value);
    }

    /**
     * @return array<string, mixed> Every loaded setting.
     */
    public static function all(): array
    {
        return self::$items;
    }

    /**
     * Writes with nested dot notation:
     * webshop/excellent_options.php → $items['webshop']['excellent_options']
     */
    private static function dot_set(string $key, mixed $value): void
    {
        $keys   = explode('.', $key);
        $config = &self::$items;

        foreach ($keys as $i => $innerKey) {
            if ($i < count($keys) - 1) {
                if (!isset($config[$innerKey]) || !is_array($config[$innerKey])) {
                    $config[$innerKey] = [];
                }

                $config = &$config[$innerKey];
                continue;
            }

            $config[$innerKey] = $value;
        }
    }
}
