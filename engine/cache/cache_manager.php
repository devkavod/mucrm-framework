<?php

namespace MUCRM\engine\cache;

/**
 * Manager for cache stores isolated by context or namespace.
 * The driver comes from system.cache.default (file|redis). With no key, file.
 *
 * Uso:
 *   cache_manager::store('admin')->set('key', $value);
 *   cache_manager::context('user_login')->put('attempts', 1);
 */
class cache_manager
{
    /** @var array<string, store> */
    protected static array $stores = [];

    /** When true, make() returns array_cache (cache_fake). */
    private static bool $array_stores = false;

    /**
     * Returns (or creates) a store isolated by name.
     *
     * @return store
     */
    public static function store(string $name = 'default'): store
    {
        $name = strtolower(trim($name)) ?: 'default';

        if (!isset(self::$stores[$name])) {
            self::$stores[$name] = self::make($name);
        }

        return self::$stores[$name];
    }

    /**
     * Forces in-memory stores (tests). true turns them on; false goes back to the real driver.
     */
    public static function use_array_stores(bool $enabled = true): void
    {
        self::$array_stores = $enabled;
        self::$stores       = [];
    }

    /**
     * Semantic alias of store() for context namespaces.
     *
     * @return store
     */
    public static function context(string $name): store
    {
        return self::store($name);
    }

    /**
     * Swaps the driver at runtime (tests). Clears the in-memory stores.
     */
    public static function flush_for_test(): void
    {
        self::$stores = [];
    }

    /**
     * Proxy to the default store — cache_manager::get('key').
     */
    public static function __callStatic(string $method, array $arguments)
    {
        return self::store('default')->{$method}(...$arguments);
    }

    private static function make(string $namespace): store
    {
        if (self::$array_stores) {
            return new array_cache($namespace);
        }

        $driver = 'file';

        if (function_exists('config')) {
            $configured = config('system.cache.default');

            if (is_string($configured) && $configured !== '') {
                $driver = strtolower($configured);
            }
        }

        return match ($driver) {
            'redis' => new redis_cache(
                $namespace,
                self::redis_connection_name()
            ),
            default => new file_cache($namespace),
        };
    }

    private static function redis_connection_name(): string
    {
        if (function_exists('config')) {
            $name = config('system.cache.redis');

            if (is_string($name) && $name !== '') {
                return $name;
            }

            $name = config('system.cache.connection');

            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        return 'default';
    }
}
