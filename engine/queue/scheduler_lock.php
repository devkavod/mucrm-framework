<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\store;

/**
 * Mutex do scheduler: só um processo enfileira a mesma tarefa no mesmo minuto.
 * Usa o store do cache (file ou redis). Sem Redis compartilhado, a trava
 * só vale entre processos da mesma máquina.
 *
 *   $lock = new scheduler_lock();
 *   if ($lock->acquire('App\\Jobs\\DailyReport', 55)) { ... }
 */
final class scheduler_lock
{
    private store $store;

    /** TTL padrão (segundos): cabe num ciclo de cron de 1 minuto. */
    private int $ttl;

    public function __construct(?store $store = null, int $ttl = 55)
    {
        $this->store = $store ?? cache_manager::store('scheduler');
        $this->ttl   = max(1, $ttl);
    }

    /**
     * Tenta adquirir a trava para a tarefa neste minuto.
     *
     * @param string $task Nome estável (ex.: FQCN do job).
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
