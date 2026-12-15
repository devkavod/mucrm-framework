<?php

namespace MUCRM\engine\queue;

/**
 * Queue driver that keeps jobs that failed for good and can list them,
 * put them back on the queue and delete them. The database and redis drivers
 * implement this; an app's own driver only needs to if it wants the
 * jobs:failed, jobs:retry, jobs:forget and jobs:flush commands.
 *
 * Each failed job is an object with: id, queue, payload, exception and failed_at
 * ('Y-m-d H:i:s' or 'Y-m-d\TH:i:s').
 */
interface manages_failed_jobs
{
    /**
     * Failed jobs, newest first.
     *
     * @param int $limit Maximum items (0 = all).
     * @return list<object>
     */
    public function failed_jobs(int $limit = 50): array;

    /** One failed job by id, or null. */
    public function find_failed(string $id): ?object;

    /**
     * Puts the failed job back on its original queue (tries reset, available now)
     * and removes it from the failed list.
     *
     * @return bool false if the id does not exist.
     */
    public function retry_failed(string $id): bool;

    /** Deletes one failed job. false if the id does not exist. */
    public function forget_failed(string $id): bool;

    /**
     * Deletes failed jobs; with $before (timestamp), only those that failed before it.
     *
     * @return int How many were deleted.
     */
    public function flush_failed(?int $before = null): int;
}
