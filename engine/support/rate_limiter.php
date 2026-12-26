<?php

namespace MUCRM\engine\support;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Limits how many times something can be done in a period: login attempts, form submissions,
 * API requests. The count is kept in the cache (file or redis, from system.cache.default).
 */
class rate_limiter
{
    protected store $cache;

    /**
     * @param store|null $cache Cache that keeps the count; null uses the default one.
     */
    public function __construct(?store $cache = null)
    {
        $this->cache = $cache ?? cache_manager::store('default');
    }

    /**
     * Tells whether the limit was reached for this key (for example an IP or user id).
     * It only looks; it does not count an attempt.
     *
     * @param string $key Unique id of the action (example: 'login_attempts:192.168.0.1').
     * @param int $maxAttempts Maximum number of attempts.
     * @return bool true when the limit was reached or passed.
     */
    public function too_many_attempts(string $key, int $maxAttempts): bool
    {
        $attempts = (int) $this->cache->get($key);

        return $attempts >= $maxAttempts;
    }

    /**
     * Counts one attempt and returns true when it may go on. The count comes before the action, so
     * requests sent at the same time cannot all pass on the last free attempt.
     *
     *   if (!$limiter->attempt('login:' . $email, 5, 60)) { ... wait available_in() ... }
     *
     * While the key is blocked, new attempts do not make the wait longer.
     */
    public function attempt(string $key, int $maxAttempts, int $decaySeconds = 60): bool
    {
        return !$this->too_many_attempts($key, $maxAttempts)
            && $this->hit($key, $decaySeconds) <= $maxAttempts;
    }

    /**
     * Counts one attempt and starts the waiting time again.
     * It counts even when the limit was already reached; attempt() does not.
     *
     * @param string $key Unique id of the action.
     * @param int $decaySeconds Seconds (minimum 1). After that long with no new attempt, the count goes back to zero.
     * @return int Number of attempts so far.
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
     * Sets the count of a key back to zero and ends the wait.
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
     * Tells how many seconds are left until the key can be used again.
     *
     * @param string $key Unique id of the action.
     * @return int 0 when there is no wait.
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
