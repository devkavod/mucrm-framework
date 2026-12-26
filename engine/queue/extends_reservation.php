<?php

namespace MUCRM\engine\queue;

/**
 * For a queue driver that can hold a job for longer than system.queue.retry_after. The worker
 * uses it for a job whose $timeout is longer than that (or has no limit), so another
 * worker does not take the job while it is still running. The database and redis drivers
 * have it. In a driver without it, a job is always held for retry_after seconds.
 */
interface extends_reservation
{
    /**
     * Holds the job for $seconds, counted from now.
     */
    public function extend(object $jobRow, int $seconds): void;
}
