<?php

namespace MUCRM\engine\support;

/**
 * SessionHandlerInterface em Redis (ext-redis).
 * Prefixo mucrm:session:{id}. TTL = session.gc_maxlifetime.
 */
final class redis_session_handler implements \SessionHandlerInterface
{
    private string $connection;

    private int $ttl;

    public function __construct(string $connection = 'default', ?int $ttl = null)
    {
        $this->connection = $connection !== '' ? $connection : 'default';
        $this->ttl        = max(60, $ttl ?? (int) ini_get('session.gc_maxlifetime') ?: 7200);
    }

    private function redis(): \Redis
    {
        return redis_connection::client($this->connection);
    }

    private function key(string $id): string
    {
        return 'mucrm:session:' . $id;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $value = $this->redis()->get($this->key($id));

        return is_string($value) ? $value : '';
    }

    public function write(string $id, string $data): bool
    {
        return (bool) $this->redis()->setex($this->key($id), $this->ttl, $data);
    }

    public function destroy(string $id): bool
    {
        $this->redis()->del($this->key($id));

        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        // TTL do Redis cuida da expiração.
        return 0;
    }
}
