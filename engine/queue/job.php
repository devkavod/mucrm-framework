<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\support\log;
use Throwable;

/**
 * Base class of the queue jobs: work that runs later, outside the page request.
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
 * app/modules or the MUCRM\Jobs namespace.
 *
 * Failures: the worker follows $tries and $backoff. Once the tries are used up, it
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
     * How long to wait, in seconds, before each new try: the 1st item is used after the 1st
     * failure, the 2nd after the 2nd, and so on; the last item is used for all the others.
     *
     * @var list<int>
     */
    public array $backoff = [10, 30, 120];

    /**
     * Maximum run time, in seconds (0 = no limit). Applied only with the pcntl
     * extension (Linux/macOS); without it, the job is not interrupted. The worker holds the
     * job for this long plus 30s (a day when it is 0), so no other worker takes it while it
     * is running.
     */
    public int $timeout = 60;

    /**
     * Queue name, stored in the queue column.
     */
    public string $queue = 'default';

    /**
     * When true, the job is not queued if one with the same signature() is already waiting.
     */
    public bool $unique = false;

    /**
     * With $unique, also compares the data: two jobs of the same class with different
     * data can wait on the queue together.
     */
    public bool $uniqueByPayload = false;

    /**
     * Next jobs of the chain (only the worker fills in and reads this).
     * Each item: ['job' => full class name, 'data' => array, 'options' => array (only if changed)].
     *
     * @var list<array{job: class-string, data: array<string, mixed>, options?: array<string, mixed>}>|null
     */
    public ?array $chain = null;

    /**
     * Id of the batch this job belongs to (filled in by queue::batch).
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
     * Cron expression that makes cron:run queue the job by itself (for example '0 3 * * *' or
     * '@daily'); null = runs only when dispatched. Only jobs in app/shared/jobs,
     * app/modules/{modulo}/jobs and app/Jobs are scheduled.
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
     * Text that $unique uses to find an equal job: the class name or, with
     * $uniqueByPayload, a hash (short code) made from the class and the data.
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
     * @return bool false if an equal job is already on the queue ($unique).
     * @throws Throwable When the write fails or the data cannot become JSON.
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
