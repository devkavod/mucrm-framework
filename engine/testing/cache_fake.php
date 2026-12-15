<?php

namespace MUCRM\engine\testing;

use MUCRM\engine\cache\array_cache;
use MUCRM\engine\cache\cache_manager;

/**
 * Stand-in for the cache: every store becomes an in-memory array_cache.
 *
 *   cache_fake::fake();
 *   cache()->put('k', 'v', 10);
 *   cache_fake::assert_has('k');
 *   cache_fake::clear();
 */
final class cache_fake
{
    private static bool $active = false;

    public static function fake(): void
    {
        self::$active = true;
        cache_manager::use_array_stores();
    }

    public static function active(): bool
    {
        return self::$active;
    }

    public static function clear(): void
    {
        self::$active = false;
        cache_manager::flush_for_test();
        cache_manager::use_array_stores(false);
    }

    public static function assert_has(string $key, string $store = 'default'): void
    {
        if (cache_manager::store($store)->get($key) === null) {
            throw new \RuntimeException("Cache sem a chave {$key} no store {$store}.");
        }
    }

    public static function assert_missing(string $key, string $store = 'default'): void
    {
        if (cache_manager::store($store)->get($key) !== null) {
            throw new \RuntimeException("Cache ainda tem a chave {$key} no store {$store}.");
        }
    }

    /**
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
