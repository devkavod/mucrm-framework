<?php

namespace MUCRM\engine\cache;

use Closure;

/**
 * Contract for a cache store (file, Redis, …).
 * The rate limiter and cache_manager only talk to this interface.
 */
interface store
{
    public function get_namespace(): string;

    /** @param mixed $value */
    public function set(string $key, $value, int $minutes = 1);

    /** @param mixed $value */
    public function set_seconds(string $key, $value, int $seconds = 1): void;

    /** @param mixed $value */
    public function put(string $key, $value, int $minutes = 1): void;

    /** @return mixed|null */
    public function get($key);

    public function increment(string $key, int $minutes = 1): int;

    public function increment_seconds(string $key, int $seconds = 1): int;

    /** @return mixed */
    public function remember(string $key, int $minutes, Closure $callback);

    /** @param string|int $key */
    public function forget($key);

    /**
     * Writes only if the key is missing (or already expired).
     * Used by the scheduler lock and similar mutexes.
     *
     * @param mixed $value
     */
    public function add_seconds(string $key, $value, int $seconds = 1): bool;
}
