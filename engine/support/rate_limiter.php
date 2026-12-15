<?php

namespace MUCRM\engine\support;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Rate-limits actions in the system.
 * Useful against brute-force logins, form spam, or too many API requests.
 * The store comes from cache_manager (file or redis, per system.cache.default).
 */
class rate_limiter
{
    protected store $cache;

    /**
     * @param store|null $cache Injectable store; default: cache_manager::store('default').
     */
    public function __construct(?store $cache = null)
    {
        $this->cache = $cache ?? cache_manager::store('default');
    }

    /**
     * Whether a key (for example an IP or user id) has passed the attempt limit.
     *
     * @param string $key Unique id of the action (example: 'login_attempts:192.168.0.1').
     * @param int $maxAttempts Maximum number of times the action may run.
     * @return bool True when the limit has been reached or passed.
     */
    public function too_many_attempts(string $key, int $maxAttempts): bool
    {
        $attempts = (int) $this->cache->get($key);

        return $attempts >= $maxAttempts;
    }

    /**
     * Records a new attempt for the key and refreshes the lockout window.
     * If the key already exists, the attempt count goes up and the timer restarts.
     *
     * @param string $key Unique id of the action.
     * @param int $decaySeconds Expiry in seconds (minimum 1). After that long with no new attempts, the counter resets.
     * @return int Updated number of recorded attempts.
     */
    public function hit(string $key, int $decaySeconds = 1): int
    {
        $timerKey     = $key . ':timer';
        $decaySeconds = max(1, $decaySeconds);

        $attempts = $this->cache->increment_seconds($key, $decaySeconds);

        $this->cache->set_seconds($timerKey, time() + $decaySeconds, $decaySeconds);

        return $attempts;
    }

    /**
     * Clears the attempt count and timer for a key.
     * Call this when the action succeeds (for example a successful login).
     *
     * @param string $key Unique id of the action.
     */
    public function clear(string $key): void
    {
        $this->cache->forget($key);
        $this->cache->forget($key . ':timer');
    }

    /**
     * Seconds left until the lockout for a key expires.
     *
     * @param string $key Unique id of the action.
     * @return int Seconds remaining (0 if it has already expired).
     */
    public function available_in(string $key): int
    {
        $expiresAt = (int) $this->cache->get($key . ':timer');

        if ($expiresAt <= time()) {
            return 0;
        }

        return $expiresAt - time();
    }
}
