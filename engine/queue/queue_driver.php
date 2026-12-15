<?php

namespace MUCRM\engine\queue;

/**
 * Queue contract: database (default) or Redis.
 * The worker consumes the same jobRow shape (id, payload, attempts, …).
 */
interface queue_driver
{
    public function push(job $job, int $delay = 0): bool;

    /**
     * Reserves the next available job (or null).
     *
     * @return object{id: mixed, payload: string, attempts: int, signature: ?string, queue: string}|null
     */
    public function reserve(?string $queueName): ?object;

    public function delete(object $jobRow): void;

    /** Puts the job back on the queue after a recoverable failure. */
    public function release(object $jobRow, int $delaySeconds, string $error): void;

    /**
     * Moves it to a permanent failure (table or Redis list).
     *
     * @return bool false if the write fails.
     */
    public function fail(object $jobRow, string $error): bool;
}
