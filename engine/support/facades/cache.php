<?php

namespace MUCRM\engine\support\facades;

use MUCRM\engine\cache\{cache_manager, file_cache};

/**
 * facade Cache — acesso estático a stores isolados.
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
     * Retorna um store isolado por nome.
     */
    public static function store(string $name = 'default'): file_cache
    {
        return cache_manager::store($name);
    }

    /**
     * Alias semântico de store() para namespaces de contexto.
     */
    public static function context(string $name): file_cache
    {
        return cache_manager::context($name);
    }

    /**
     * Encaminha chamadas estáticas para o store default.
     */
    public static function __callStatic(string $method, array $args)
    {
        return cache_manager::store('default')->{$method}(...$args);
    }
}
