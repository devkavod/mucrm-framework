<?php

namespace MUCRM\engine\queue;

use InvalidArgumentException;

/**
 * Chain: each job only goes on the queue after the previous one succeeds.
 * If one fails for good, the following ones are not queued.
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
     * Queues only the first job; the others travel inside it, in chain.
     */
    public function dispatch(): bool
    {
        $jobs  = $this->jobs;
        $first = array_shift($jobs);

        $chain = [];

        foreach ($jobs as $job) {
            $chain[] = queue::pack_job($job);
        }

        $first->chain = $chain;

        return queue::push($first);
    }
}
