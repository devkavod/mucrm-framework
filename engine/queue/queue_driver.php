<?php

namespace MUCRM\engine\queue;

/**
 * What a queue driver (database, Redis...) must be able to do.
 * The worker always receives the same object from it (id, payload, attempts...).
 */
interface queue_driver
{
    public function push(job $job, int $delay = 0): bool;

    /**
     * Takes the next available job, so no other worker gets it. Returns null when there is none.
     *
     * @return object{id: mixed, payload: string, attempts: int, signature: ?string, queue: string}|null
     */
    public function reserve(?string $queueName): ?object;

    /** Removes a finished job from the queue. */
    public function delete(object $jobRow): void;

    /** Puts the job back on the queue after a failure, to try again in $delaySeconds seconds. */
    public function release(object $jobRow, int $delaySeconds, string $error): void;

    /**
     * Moves the job to the failed jobs (table or Redis list): it will not be tried again.
     *
     * @return bool false if the write fails.
     */
    public function fail(object $jobRow, string $error): bool;
}
