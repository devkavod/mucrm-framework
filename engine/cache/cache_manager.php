<?php

namespace MUCRM\engine\cache;

/**
 * Gives access to the cache stores. Each name has its own store, so equal keys do not mix.
 * The driver comes from system.cache.default (file or redis). Without that setting: file.
 *
 * Usage:
 *   cache_manager::store('admin')->set('key', $value);
 *   cache_manager::context('user_login')->put('attempts', 1);
 */
class cache_manager
{
    /** @var array<string, store> */
    protected static array $stores = [];

    /** When true, every store is an array_cache, in memory (cache_fake). */
    private static bool $array_stores = false;

    /**
     * Returns the store with this name, creating it the first time.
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
     * Keeps every store in memory (tests). true turns it on; false goes back to the real driver.
     */
    public static function use_array_stores(bool $enabled = true): void
    {
        self::$array_stores = $enabled;
        self::$stores       = [];
    }

    /**
     * The same as store(); the name just reads better when it separates a subject (login, reports).
     *
     * @return store
     */
    public static function context(string $name): store
    {
        return self::store($name);
    }

    /**
     * Forgets the stores already created, so the next call reads the config again (tests).
     */
    public static function flush_for_test(): void
    {
        self::$stores = [];
    }

    /**
     * Calls the method on the default store: cache_manager::get('key').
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
