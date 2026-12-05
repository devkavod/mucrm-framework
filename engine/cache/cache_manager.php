<?php

namespace MUCRM\engine\cache;

/**
 * Class CacheManager
 *
 * Gerenciador de stores de cache isolados por contexto/namespace.
 *
 * Uso:
 *   cache_manager::store('admin')->set('key', $value);
 *   cache_manager::context('user_login')->put('attempts', 1);
 *
 * @package App\mucrm\engine\cache
 */
class cache_manager
{
    /** @var array<string, file_cache> */
    protected static array $stores = [];

    /**
     * Retorna (ou cria) um store isolado pelo nome.
     *
     * @param string $name
     * @return file_cache
     */
    public static function store(string $name = 'default'): file_cache
    {
        $name = strtolower(trim($name)) ?: 'default';

        if (!isset(self::$stores[$name])) {
            self::$stores[$name] = new file_cache($name);
        }

        return self::$stores[$name];
    }

    /**
     * Alias semântico de store() para namespaces de contexto.
     *
     * @param string $name
     * @return file_cache
     */
    public static function context(string $name): file_cache
    {
        return self::store($name);
    }

    /**
     * Proxy para o store default — cache_manager::get('key').
     */
    public static function __callStatic(string $method, array $arguments)
    {
        return self::store('default')->{$method}(...$arguments);
    }
}
