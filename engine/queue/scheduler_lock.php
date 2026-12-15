<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Scheduler mutex: only one process queues the same task in the same minute.
 * Uses the cache store (file or redis). Without shared Redis, the lock
 * only holds between processes on the same machine.
 *
 *   $lock = new scheduler_lock();
 *   if ($lock->acquire('App\\Jobs\\DailyReport', 55)) { ... }
 */
final class scheduler_lock
{
    private store $store;

    /** Default TTL (seconds): fits inside a 1-minute cron cycle. */
    private int $ttl;

    public function __construct(?store $store = null, int $ttl = 55)
    {
        $this->store = $store ?? cache_manager::store('scheduler');
        $this->ttl   = max(1, $ttl);
    }

    /**
     * Tries to take the lock for this task in this minute.
     *
     * @param string $task Stable name (e.g. the job's FQCN).
     */
    public function acquire(string $task, ?int $ttl = null): bool
    {
        $key = $this->key($task);

        return $this->store->add_seconds($key, 1, $ttl ?? $this->ttl);
    }

    public function release(string $task): void
    {
        $this->store->forget($this->key($task));
    }

    public function key(string $task): string
    {
        return 'scheduler:lock:' . md5($task) . ':' . \MUCRM\engine\support\clock::format('YmdHi');
    }
}
