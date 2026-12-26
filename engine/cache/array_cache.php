<?php

namespace MUCRM\engine\cache;

use Closure;
use MUCRM\engine\support\clock;

/**
 * Cache kept in memory: it disappears when the process ends. Made for tests (cache_fake).
 * The time comes from the framework clock, so a test can move it forward.
 */
final class array_cache implements store, releases_locks
{
    private string $namespace;

    /** @var array<string, array{expires: int, content: mixed}> */
    private array $items = [];

    public function __construct(string $namespace = 'default')
    {
        $this->namespace = strtolower(trim($namespace)) ?: 'default';
    }

    /** This store's namespace (the name that separates its keys). */
    public function get_namespace(): string
    {
        return $this->namespace;
    }

    /** Stores a value for a number of minutes. */
    public function set(string $key, $value, int $minutes = 1)
    {
        $this->set_seconds($key, $value, max(1, $minutes) * 60);
    }

    /** Stores a value for a number of seconds. */
    public function set_seconds(string $key, $value, int $seconds = 1): void
    {
        $this->items[$key] = [
            'expires' => clock::now() + max(1, $seconds),
            'content' => $value,
        ];
    }

    /** The same as set(). */
    public function put(string $key, $value, int $minutes = 1): void
    {
        $this->set($key, $value, $minutes);
    }

    /** Reads a value (null if it is missing or expired). */
    public function get($key)
    {
        $key = (string) $key;

        if (!isset($this->items[$key])) {
            return null;
        }

        if (clock::now() > $this->items[$key]['expires']) {
            unset($this->items[$key]);

            return null;
        }

        return $this->items[$key]['content'];
    }

    /** Adds 1 to a counter kept for a number of minutes and returns the new value. */
    public function increment(string $key, int $minutes = 1): int
    {
        return $this->increment_seconds($key, max(1, $minutes) * 60);
    }

    /** Adds 1 to a counter kept for a number of seconds and returns the new value. */
    public function increment_seconds(string $key, int $seconds = 1): int
    {
        $current = $this->get($key);
        $next    = (int) $current + 1;
        $this->set_seconds($key, $next, max(1, $seconds));

        return $next;
    }

    /** Returns the stored value; when there is none, runs the callback and stores its result. */
    public function remember(string $key, int $minutes, Closure $callback)
    {
        $value = $this->get($key);

        if ($value !== null) {
            return $value;
        }

        $value = $callback();
        $this->set($key, $value, $minutes);

        return $value;
    }

    /** Removes the key. */
    public function forget($key)
    {
        unset($this->items[(string) $key]);
    }

    /** Removes the key only if its value is $value. Returns false when nothing was removed. */
    public function forget_if(string $key, $value): bool
    {
        if ($this->get($key) === null || $this->get($key) !== $value) {
            return false;
        }

        $this->forget($key);

        return true;
    }

    /** Stores the value only if the key is missing or expired. Returns false when it already exists. */
    public function add_seconds(string $key, $value, int $seconds = 1): bool
    {
        if ($this->get($key) !== null) {
            return false;
        }

        $this->set_seconds($key, $value, $seconds);

        return true;
    }

    /** Removes everything from this store. */
    public function flush(): void
    {
        $this->items = [];
    }
}
