<?php

namespace MUCRM\engine\cache;

use Closure;

/**
 * What every cache store (file, Redis...) must be able to do.
 * The rest of the framework uses the cache only through these methods.
 */
interface store
{
    public function get_namespace(): string;

    /**
     * Stores a value for a number of minutes.
     *
     * @param mixed $value
     */
    public function set(string $key, $value, int $minutes = 1);

    /**
     * Stores a value for a number of seconds.
     *
     * @param mixed $value
     */
    public function set_seconds(string $key, $value, int $seconds = 1): void;

    /**
     * The same as set().
     *
     * @param mixed $value
     */
    public function put(string $key, $value, int $minutes = 1): void;

    /**
     * Reads a value (null if it is missing or expired).
     *
     * @return mixed|null
     */
    public function get($key);

    /** Adds 1 to a counter kept for a number of minutes and returns the new value. */
    public function increment(string $key, int $minutes = 1): int;

    /** Adds 1 to a counter kept for a number of seconds and returns the new value. */
    public function increment_seconds(string $key, int $seconds = 1): int;

    /**
     * Returns the stored value; when there is none, runs the callback and stores its result.
     *
     * @return mixed
     */
    public function remember(string $key, int $minutes, Closure $callback);

    /**
     * Removes the key.
     *
     * @param string|int $key
     */
    public function forget($key);

    /**
     * Stores the value only if the key is missing or expired. Returns true for whoever stored it,
     * so it works as a lock: only one process gets true.
     *
     * @param mixed $value
     */
    public function add_seconds(string $key, $value, int $seconds = 1): bool;
}
