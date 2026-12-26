<?php

namespace MUCRM\engine\cache;

use Closure;
use MUCRM\engine\support\log;
use MUCRM\engine\support\redis_connection;

/**
 * Cache stored in Redis (a fast in-memory database; needs the PHP redis extension).
 * Each namespace is a prefix in the key names, so equal keys do not mix.
 * Values are the same JSON as in file_cache (expires + content); counters are plain integers.
 */
final class redis_cache implements store, releases_locks
{
    protected string $namespace;

    protected string $connection;

    public function __construct(string $namespace = 'default', string $connection = 'default')
    {
        $this->namespace  = $this->sanitize_namespace($namespace);
        $this->connection = $connection !== '' ? $connection : 'default';
    }

    /** This store's namespace (the name that separates its keys). */
    public function get_namespace(): string
    {
        return $this->namespace;
    }

    /** Turns the namespace into a safe name for the key. */
    protected function sanitize_namespace(string $namespace): string
    {
        $namespace = strtolower(trim($namespace));
        $namespace = preg_replace('/[^a-z0-9_\-]/', '_', $namespace) ?: 'default';

        return $namespace === '' ? 'default' : $namespace;
    }

    /** The full name of the key in Redis. */
    protected function redis_key(string $key): string
    {
        return 'mucrm:cache:' . $this->namespace . ':' . $key;
    }

    /** The connected Redis client. */
    protected function redis(): \Redis
    {
        return redis_connection::client($this->connection);
    }

    /**
     * The Redis client and the full name of a key, for commands this class does not have
     * (the metrics use them).
     *
     * @internal
     * @return array{0: \Redis, 1: string}
     */
    public function raw(string $key): array
    {
        return [$this->redis(), $this->redis_key($key)];
    }

    /**
     * Stores a value for a number of minutes.
     *
     * @param mixed $value
     */
    public function set(string $key, $value, int $minutes = 1)
    {
        $this->set_seconds($key, $value, max(1, $minutes) * 60);
    }

    /**
     * Stores a value for a number of seconds.
     *
     * @param mixed $value
     */
    public function set_seconds(string $key, $value, int $seconds = 1): void
    {
        $seconds = max(1, $seconds);
        $payload = envelope::encode($key, $value, time() + $seconds);

        $this->redis()->setex($this->redis_key($key), $seconds, $payload);
    }

    /**
     * The same as set().
     *
     * @param mixed $value
     */
    public function put(string $key, $value, int $minutes = 1): void
    {
        $this->set($key, $value, $minutes);
    }

    /** Reads a value (null if it is missing or expired). */
    public function get($key)
    {
        $raw = $this->redis()->get($this->redis_key((string) $key));

        if ($raw === false || $raw === null || $raw === '') {
            return null;
        }

        $data = json_decode((string) $raw, true);

        // A counter (see increment_seconds()). Redis itself deletes it when its time ends.
        if (is_int($data)) {
            return $data;
        }

        // Expired or invalid: only return null. Redis deletes the key by itself when its
        // time ends, and deleting it here could remove a value that another process
        // has just written.
        if (!is_array($data) || !isset($data['expires']) || time() > (int) $data['expires']) {
            return null;
        }

        return $data['content'] ?? null;
    }

    /** Adds 1 to a counter kept for a number of minutes and returns the new value. */
    public function increment(string $key, int $minutes = 1): int
    {
        return $this->increment_seconds($key, max(1, $minutes) * 60);
    }

    /**
     * Adds 1 to the counter with INCR, which Redis does in one step: two processes at the
     * same moment both count. The attempt limits (login, for example) use this counter.
     * Each call starts the time again, as in file_cache.
     *
     * The counter is a plain integer in Redis, not the JSON of set_seconds(); get() reads both.
     */
    public function increment_seconds(string $key, int $seconds = 1): int
    {
        $seconds = max(1, $seconds);
        $redis   = $this->redis();

        $redis->multi();
        $redis->incr($this->redis_key($key));
        $redis->expire($this->redis_key($key), $seconds);
        $result = $redis->exec();

        if (is_array($result) && is_int($result[0] ?? null)) {
            return $result[0];
        }

        // INCR fails when the key holds the JSON of set_seconds().
        return $this->increment_stored_value($redis, $key, $seconds);
    }

    /**
     * Turns a value written by set_seconds() into a plain integer, already with 1 added.
     * WATCH and EXEC: Redis only writes if nobody changed the key in the meantime.
     */
    private function increment_stored_value(\Redis $redis, string $key, int $seconds): int
    {
        for ($try = 0; $try < 100; $try++) {
            $redis->watch($this->redis_key($key));

            $current = $this->get($key);
            $next    = (is_numeric($current) ? (int) $current : 0) + 1;

            $redis->multi();
            $redis->setex($this->redis_key($key), $seconds, (string) $next);

            if ($redis->exec()) {
                return $next;
            }

            usleep(random_int(0, 1000));
        }

        throw new \RuntimeException("Cache: não foi possível somar no contador {$key} do Redis.");
    }
    /** Returns the stored value; when there is none, runs the callback and stores its result. */
    public function remember(string $key, int $minutes, Closure $callback)
    {
        $value = $this->get($key);

        if ($value !== null) {
            return $value;
        }

        $value = $callback();

        try {
            $this->set($key, $value, $minutes);
        } catch (\InvalidArgumentException $e) {
            // The value could not be stored, but it is still the right answer.
            log::error($e->getMessage());
        }

        return $value;
    }

    /** Removes the key. */
    public function forget($key)
    {
        $this->redis()->del($this->redis_key((string) $key));
    }

    /**
     * Removes the key only if its value is $value. Returns false when nothing was removed.
     * WATCH and EXEC: Redis only deletes if nobody changed the key in the meantime.
     */
    public function forget_if(string $key, $value): bool
    {
        $redis = $this->redis();
        $redis->watch($this->redis_key($key));

        if ($this->get($key) !== $value) {
            $redis->unwatch();

            return false;
        }

        $redis->multi();
        $redis->del($this->redis_key($key));

        return (bool) $redis->exec();
    }
    /**
     * Stores the value only if the key is missing. Returns false when it already exists.
     *
     * @param mixed $value
     */
    public function add_seconds(string $key, $value, int $seconds = 1): bool
    {
        $seconds = max(1, $seconds);
        $payload = envelope::encode($key, $value, time() + $seconds);

        // SET key value EX seconds NX: NX means "only if the key does not exist". It must be a
        // list value: ['nx' => true] is ignored, and the key would always be overwritten.
        return (bool) $this->redis()->set(
            $this->redis_key($key),
            $payload,
            ['nx', 'ex' => $seconds]
        );
    }
}
