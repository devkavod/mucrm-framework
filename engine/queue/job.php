<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\support\log;
use Throwable;

/**
 * Base for queue jobs (queue_jobs table).
 *
 *   class send_report_job extends job
 *   {
 *       public function schedule(): ?string
 *       {
 *           return '@daily';          // optional: scheduled by cron:run
 *       }
 *
 *       public function handle(): void
 *       {
 *           $email = $this->data['email'];
 *           // ...
 *       }
 *   }
 *
 *   send_report_job::dispatch(['email' => 'admin@exemplo.com']);
 *
 * Jobs are run by php mucrm jobs:run and need to live in app/shared/jobs,
 * app/modules or the legacy MUCRM\Jobs namespace.
 *
 * Failures: the worker honors $tries and $backoff. Once the tries are used up, it
 * moves the job to queue_failed_jobs and calls failed(). $timeout is applied only
 * with the pcntl extension (Linux/macOS).
 */
abstract class job
{
    /**
     * Job data, stored as JSON on the queue.
     *
     * @var array<string, mixed>
     */
    protected array $data = [];

    /**
     * Maximum attempts, counting the first run.
     */
    public int $tries = 3;

    /**
     * Wait, in seconds, before each new attempt: the 1st item applies after the 1st
     * failure, the 2nd after the 2nd, and so on; the last item applies to the rest.
     *
     * @var list<int>
     */
    public array $backoff = [10, 30, 120];

    /**
     * Maximum run time, in seconds (0 = no limit). Applied only with the pcntl
     * extension (Linux/macOS); without it, ignored. Keep it under 90s: after that the
     * worker treats the reservation as abandoned and another worker may take the same job.
     */
    public int $timeout = 60;

    /**
     * Queue name, stored in the queue column.
     */
    public string $queue = 'default';

    /**
     * Does not queue if a job with the same signature() is already on the queue.
     */
    public bool $unique = false;

    /**
     * With $unique, also considers the data: jobs of the same class with different
     * data are not treated as duplicates.
     */
    public bool $uniqueByPayload = false;

    /**
     * Next jobs in the chain (only the worker fills / consumes this).
     * Each item: ['job' => FQCN, 'data' => array].
     *
     * @var list<array{job: class-string, data: array<string, mixed>}>|null
     */
    public ?array $chain = null;

    /**
     * Id of the batch this job belongs to (filled by queue::batch).
     */
    public ?string $batchId = null;

    /**
     * @param array<string, mixed> $data Job data.
     */
    public function __construct(array $data = [])
    {
        $this->data = $data;
    }

    /**
     * Cron expression for automatic scheduling by cron:run (e.g. '0 3 * * *',
     * '@daily'); null = runs only when dispatched. Only jobs in app/shared/jobs,
     * app/modules/{modulo}/jobs (and the legacy app/Jobs folder) are scheduled.
     */
    public function schedule(): ?string
    {
        return null;
    }

    /**
     * Data stored on the queue.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->data;
    }

    /**
     * Dedup key used by $unique: the class, or, with $uniqueByPayload,
     * a hash of the class plus the data.
     */
    public function signature(): string
    {
        if ($this->uniqueByPayload) {

            return md5(
                static::class .
                serialize($this->payload())
            );
        }

        return static::class;
    }

    /**
     * Runs the job. An exception makes the worker try again.
     */
    abstract public function handle(): void;

    /**
     * Called by the worker when the job fails for good (after moving it to
     * queue_failed_jobs); by default it writes to the log.
     */
    public function failed(Throwable $e): void
    {
        log::error(
            "Job falhou: " .
            static::class .
            " => " .
            $e->getMessage()
        );
    }

    /**
     * Creates the job with the data and puts it on the queue.
     *
     * @param array<string, mixed> $data  Job data.
     * @param int                  $delay Seconds until the job becomes available.
     * @return bool false if the job is a duplicate ($unique) or the write fails.
     */
    public static function dispatch(
        array $data = [],
        int $delay = 0
    ): bool {

        return queue::push(
            new static($data),
            $delay
        );
    }
}
