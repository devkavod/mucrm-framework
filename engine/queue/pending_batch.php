<?php

namespace MUCRM\engine\queue;

use InvalidArgumentException;

/**
 * A batch being built: all its jobs go on the queue together, and the progress is kept in batch.
 *
 *   $lote = queue::batch([new JobA(), new JobB()])->name('import')->dispatch();
 *
 * Optional jobs for the end of the batch, each one queued only once:
 *
 *   queue::batch($jobs)
 *       ->then(new publish_import(['file' => $path]))      // all of them succeeded
 *       ->catch(new warn_import_failed(['file' => $path])) // the first one that fails for good
 *       ->finally(new delete_upload(['file' => $path]))    // all done, with or without failures
 *       ->dispatch();
 */
final class pending_batch
{
    private string $name = '';

    /** @var array<string, job> */
    private array $callbacks = [];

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

    /** Name of the batch, to recognize it later. */
    public function name(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    /** Job queued when every job of the batch has succeeded. */
    public function then(job $job): self
    {
        $this->callbacks['then'] = $job;

        return $this;
    }

    /** Job queued when the first job of the batch fails for good. */
    public function catch(job $job): self
    {
        $this->callbacks['catch'] = $job;

        return $this;
    }

    /** Job queued when every job is done, with or without failures. */
    public function finally(job $job): self
    {
        $this->callbacks['finally'] = $job;

        return $this;
    }

    /**
     * Creates the batch record and queues every job with the batch id. A unique job
     * that is already on the queue is left out of the count.
     */
    public function dispatch(): batch
    {
        $id = bin2hex(random_bytes(16));
        $lote = batch::create($id, $this->name, count($this->jobs), $this->callbacks);

        foreach ($this->jobs as $job) {
            $job->batchId = $id;

            if (!queue::push($job)) {
                batch::record_refused($id);
            }
        }

        return $lote->refresh();
    }
}
