<?php

namespace MUCRM\engine\core;

final class config
{
    /** @var array<string, mixed> */
    private static array $items = [];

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

        // Raiz primeiro (webshop.php), depois subpastas (webshop/excellent_options.php)
        // para mergear dentro do array já existente — igual ao support/config.
        foreach ($rootFiles as $key => $absolute) {
            self::dot_set($key, require $absolute);
        }

        foreach ($nestedFiles as $key => $absolute) {
            self::dot_set($key, require $absolute);
        }
    }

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

    public static function set(string $key, mixed $value): void
    {
        self::dot_set($key, $value);
    }

    public static function all(): array
    {
        return self::$items;
    }

    /**
     * Grava com notação ponto aninhada:
     * webshop/excellent_options.php → $items['webshop']['excellent_options']
     * (antes gravava a chave literal "webshop.excellent_options" e o get() nunca achava)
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
