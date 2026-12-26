<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\cache\array_cache;
use MUCRM\engine\cache\cache_manager;

/**
 * Replaces the cache in tests: everything stays in memory.
 *
 *   cache_fake::fake();
 *   cache()->put('k', 'v', 10);
 *   cache_fake::assert_has('k');
 *   cache_fake::clear();
 */
final class cache_fake
{
    private static bool $active = false;

    /** Starts using the memory cache. */
    public static function fake(): void
    {
        self::$active = true;
        cache_manager::use_array_stores();
    }

    /** Is the fake on? */
    public static function active(): bool
    {
        return self::$active;
    }

    /** Goes back to the real cache. */
    public static function clear(): void
    {
        self::$active = false;
        cache_manager::flush_for_test();
        cache_manager::use_array_stores(false);
    }

    /** Fails if the key is not in the cache. */
    public static function assert_has(string $key, string $store = 'default'): void
    {
        if (cache_manager::store($store)->get($key) === null) {
            throw new \RuntimeException("Cache sem a chave {$key} no store {$store}.");
        }
    }

    /** Fails if the key is in the cache. */
    public static function assert_missing(string $key, string $store = 'default'): void
    {
        if (cache_manager::store($store)->get($key) !== null) {
            throw new \RuntimeException("Cache ainda tem a chave {$key} no store {$store}.");
        }
    }

    /**
     * Fails if the key does not have exactly this value.
     *
     * @param mixed $value
     */
    public static function assert_same(string $key, mixed $value, string $store = 'default'): void
    {
        $actual = cache_manager::store($store)->get($key);

        if ($actual !== $value) {
            throw new \RuntimeException('Valor de cache diferente do esperado para ' . $key . '.');
        }
    }
}
