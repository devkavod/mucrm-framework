<?php

namespace MUCRM\engine\support;

/**
 * Cliente Redis via extensão phpredis (`ext-redis`).
 * Predis não entra no require. Sem a extensão, falha alto com mensagem clara.
 *
 *   redis_connection::client();           // conexão default
 *   redis_connection::client('cache');    // system.redis.cache
 *   redis_connection::flush_for_test();
 */
final class redis_connection
{
    /** @var array<string, \Redis> */
    private static array $clients = [];

    /**
     * @throws \RuntimeException Sem ext-redis ou falha de conexão.
     */
    public static function client(string $name = 'default'): \Redis
    {
        if (isset(self::$clients[$name])) {
            return self::$clients[$name];
        }

        if (!extension_loaded('redis') || !class_exists(\Redis::class)) {
            throw new \RuntimeException(
                'Driver Redis exige a extensão ext-redis do PHP. Instale-a ou use o driver file.'
            );
        }

        $config = self::config($name);
        $redis  = new \Redis();
        $host   = (string) ($config['host'] ?? '127.0.0.1');
        $port   = (int) ($config['port'] ?? 6379);
        $timeout = (float) ($config['timeout'] ?? 2.0);

        if (!$redis->connect($host, $port, $timeout)) {
            throw new \RuntimeException("Não foi possível conectar ao Redis em {$host}:{$port}.");
        }

        $password = $config['password'] ?? null;

        if (is_string($password) && $password !== '') {
            $redis->auth($password);
        }

        $database = (int) ($config['database'] ?? 0);

        if ($database > 0) {
            $redis->select($database);
        }

        self::$clients[$name] = $redis;

        return $redis;
    }

    /** Limpa clientes em memória (testes). */
    public static function flush_for_test(): void
    {
        foreach (self::$clients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        self::$clients = [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(string $name): array
    {
        $all = [];

        if (function_exists('config')) {
            $configured = config('system.redis');

            if (is_array($configured)) {
                $all = $configured;
            }
        }

        if (isset($all[$name]) && is_array($all[$name])) {
            return $all[$name];
        }

        if ($name !== 'default' && isset($all['default']) && is_array($all['default'])) {
            return $all['default'];
        }

        return [
            'host'     => '127.0.0.1',
            'port'     => 6379,
            'password' => null,
            'database' => 0,
            'timeout'  => 2.0,
        ];
    }
}
