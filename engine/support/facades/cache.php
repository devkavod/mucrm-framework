<?php

namespace MUCRM\engine\support\facades;

use MUCRM\engine\cache\{cache_manager, store};

/**
 * Short way to use the cache: cache::get(), cache::set(), cache::remember()...
 *
 * Each store is a separate cache: the same key in two stores holds two values.
 *
 * @method static mixed get($key)
 * @method static void set(string $key, $value, int $minutes = 1)
 * @method static void set_seconds(string $key, $value, int $seconds = 1)
 * @method static void put(string $key, $value, int $minutes = 1)
 * @method static void forget($key)
 * @method static mixed remember(string $key, int $minutes, \Closure $callback)
 * @method static int increment(string $key, int $minutes = 1)
 * @method static int increment_seconds(string $key, int $seconds = 1)
 */
class cache
{
    /**
     * Returns the store with this name.
     */
    public static function store(string $name = 'default'): store
    {
        return cache_manager::store($name);
    }

    /**
     * Same as store(), for code that reads better as cache::context('checkout').
     */
    public static function context(string $name): store
    {
        return cache_manager::context($name);
    }

    /**
     * Sends any other static call (cache::get()) to the default store.
     */
    public static function __callStatic(string $method, array $args)
    {
        return cache_manager::store('default')->{$method}(...$args);
    }
}
