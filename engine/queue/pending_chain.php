<?php

namespace MUCRM\engine\queue;

use InvalidArgumentException;

/**
 * Cadeia: o próximo job só entra na fila depois que o atual termina com sucesso.
 * Falha definitiva no meio interrompe o resto (não enfileira os seguintes).
 *
 *   queue::chain([new JobA(), new JobB(), new JobC()])->dispatch();
 */
final class pending_chain
{
    /**
     * @param list<job> $jobs
     */
    public function __construct(private array $jobs)
    {
        if ($this->jobs === []) {
            throw new InvalidArgumentException('A cadeia precisa de pelo menos um job.');
        }

        foreach ($this->jobs as $job) {
            if (!$job instanceof job) {
                throw new InvalidArgumentException('Cada item da cadeia deve ser uma instância de ' . job::class);
            }
        }
    }

    /**
     * Enfileira só o primeiro job; o restante vai no payload como chain.
     */
    public function dispatch(): bool
    {
        $jobs  = $this->jobs;
        $first = array_shift($jobs);

        $chain = [];

        foreach ($jobs as $job) {
            $chain[] = [
                'job'  => get_class($job),
                'data' => $job->payload(),
            ];
        }

        $first->chain = $chain;

        return queue::push($first);
    }
}
