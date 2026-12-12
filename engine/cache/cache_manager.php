<?php

namespace MUCRM\engine\cache;

/**
 * Gerenciador de stores de cache isolados por contexto/namespace.
 * O driver vem de system.cache.default (file|redis). Sem chave, file.
 *
 * Uso:
 *   cache_manager::store('admin')->set('key', $value);
 *   cache_manager::context('user_login')->put('attempts', 1);
 */
class cache_manager
{
    /** @var array<string, store> */
    protected static array $stores = [];

    /** Quando true, make() devolve array_cache (cache_fake). */
    private static bool $array_stores = false;

    /**
     * Retorna (ou cria) um store isolado pelo nome.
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
     * Força stores em memória (testes). true liga; false volta ao driver real.
     */
    public static function use_array_stores(bool $enabled = true): void
    {
        self::$array_stores = $enabled;
        self::$stores       = [];
    }

    /**
     * Alias semântico de store() para namespaces de contexto.
     *
     * @return store
     */
    public static function context(string $name): store
    {
        return self::store($name);
    }

    /**
     * Troca o driver em runtime (testes). Limpa os stores em memória.
     */
    public static function flush_for_test(): void
    {
        self::$stores = [];
    }

    /**
     * Proxy para o store default — cache_manager::get('key').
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
