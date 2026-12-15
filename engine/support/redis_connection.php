<?php

namespace MUCRM\engine\support;

/**
 * Redis client through the phpredis extension (`ext-redis`).
 * Predis is not a dependency. Without the extension, this fails early with a clear message.
 *
 *   redis_connection::client();           // default connection
 *   redis_connection::client('cache');    // system.redis.cache
 *   redis_connection::flush_for_test();
 */
final class redis_connection
{
    /** @var array<string, \Redis> */
    private static array $clients = [];

    /**
     * @throws \RuntimeException Without ext-redis, or when the connection fails.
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

        // phpredis sometimes returns false and sometimes throws RedisException
        // ("Connection refused", "WRONGPASS", ...) without naming the server.
        // Always use the same message with host and port. The password never appears.
        try {
            $connected = $redis->connect($host, $port, $timeout);
        } catch (\RedisException $e) {
            throw new \RuntimeException("Não foi possível conectar ao Redis em {$host}:{$port}: {$e->getMessage()}", 0, $e);
        }

        if (!$connected) {
            throw new \RuntimeException("Não foi possível conectar ao Redis em {$host}:{$port}.");
        }

        $password = $config['password'] ?? null;

        if (is_string($password) && $password !== '') {
            try {
                $authenticated = $redis->auth($password);
            } catch (\RedisException $e) {
                throw new \RuntimeException("O Redis em {$host}:{$port} recusou a senha: {$e->getMessage()}", 0, $e);
            }

            if ($authenticated === false) {
                throw new \RuntimeException("O Redis em {$host}:{$port} recusou a senha.");
            }
        }

        $database = (int) ($config['database'] ?? 0);

        // select() on a missing database returns false and throws nothing.
        // Continuing would write everything to database 0, mixed with whatever is already there.
        if ($database > 0 && $redis->select($database) === false) {
            throw new \RuntimeException("O Redis em {$host}:{$port} não tem o banco {$database} (veja databases no redis.conf).");
        }

        self::$clients[$name] = $redis;

        return $redis;
    }

    /** Drops in-memory clients (tests). */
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
