<?php

namespace MUCRM\engine\support;

/**
 * Keeps the PHP sessions in Redis (redis extension) instead of files, so several servers can
 * share them. PHP calls these methods by itself.
 *
 * Each session is the key mucrm:session:{id}, and Redis deletes it after
 * session.gc_maxlifetime seconds without use.
 */
final class redis_session_handler implements \SessionHandlerInterface
{
    private string $connection;

    private int $ttl;

    /**
     * @param string   $connection Name of the Redis connection.
     * @param int|null $ttl        Seconds a session stays without use (minimum 60); null uses session.gc_maxlifetime.
     */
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

    /** Nothing to open: the connection is made when it is needed. */
    public function open(string $path, string $name): bool
    {
        return true;
    }

    /** Nothing to close. */
    public function close(): bool
    {
        return true;
    }

    /** Returns the data of the session, or '' when it does not exist. */
    public function read(string $id): string|false
    {
        $value = $this->redis()->get($this->key($id));

        return is_string($value) ? $value : '';
    }

    /** Saves the data and starts counting the time again. */
    public function write(string $id, string $data): bool
    {
        return (bool) $this->redis()->setex($this->key($id), $this->ttl, $data);
    }

    /** Deletes the session. */
    public function destroy(string $id): bool
    {
        $this->redis()->del($this->key($id));

        return true;
    }

    /** PHP calls this to delete old sessions. Here there is nothing to do. */
    public function gc(int $max_lifetime): int|false
    {
        // Redis already deletes the expired ones.
        return 0;
    }
}
