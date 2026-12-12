<?php

namespace MUCRM\engine\queue;

use InvalidArgumentException;

/**
 * Lote: todos os jobs entram na fila de uma vez; o progresso fica no store.
 *
 *   $lote = queue::batch([new JobA(), new JobB()])->name('import')->dispatch();
 */
final class pending_batch
{
    private string $name = '';

    /**
     * @param list<job> $jobs
     */
    public function __construct(private array $jobs)
    {
        if ($this->jobs === []) {
            throw new InvalidArgumentException('O lote precisa de pelo menos um job.');
        }

        foreach ($this->jobs as $job) {
            if (!$job instanceof job) {
                throw new InvalidArgumentException('Cada item do lote deve ser uma instância de ' . job::class);
            }
        }
    }

    public function name(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    /**
     * Cria o registro do lote e enfileira todos os jobs com o mesmo batch_id.
     */
    public function dispatch(): batch
    {
        $id = bin2hex(random_bytes(16));
        $lote = batch::create($id, $this->name, count($this->jobs));

        foreach ($this->jobs as $job) {
            $job->batchId = $id;
            queue::push($job);
        }

        return $lote;
    }
}
