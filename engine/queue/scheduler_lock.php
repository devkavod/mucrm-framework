<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Lock that lets only one process queue the same task in the same minute.
 * It is kept in the cache store (file or redis). With the file store, it
 * only works between processes on the same machine.
 *
 *   $lock = new scheduler_lock();
 *   if ($lock->acquire('App\\Jobs\\DailyReport', 55)) { ... }
 */
final class scheduler_lock
{
    private store $store;

    /** How long the lock lasts, in seconds, when none is given: less than the 1 minute between two cron runs. */
    private int $ttl;

    public function __construct(?store $store = null, int $ttl = 55)
    {
        $this->store = $store ?? cache_manager::store('scheduler');
        $this->ttl   = max(1, $ttl);
    }

    /**
     * Tries to get the lock of this task for this minute. Returns true for whoever got it.
     *
     * @param string $task Name that is always the same for the task (the job's full class name, for example).
     */
    public function acquire(string $task, ?int $ttl = null): bool
    {
        $key = $this->key($task);

        return $this->store->add_seconds($key, 1, $ttl ?? $this->ttl);
    }

    /** Removes the lock, so the task can be queued again in this minute. */
    public function release(string $task): void
    {
        $this->store->forget($this->key($task));
    }

    /** Cache key of the lock: the task and the current minute. */
    public function key(string $task): string
    {
        return 'scheduler:lock:' . md5($task) . ':' . \MUCRM\engine\support\clock::format('YmdHi');
    }
}
