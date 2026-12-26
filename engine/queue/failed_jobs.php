<?php

namespace MUCRM\engine\queue;

use InvalidArgumentException;
use RuntimeException;

/**
 * Jobs that failed for good (they used up $tries): list, retry and delete.
 * This is what jobs:failed, jobs:retry, jobs:forget and jobs:flush use,
 * and what an admin panel should call.
 *
 *   failed_jobs::all();                 // [['id' => '12', 'job' => 'MUCRM\shared\jobs\send_invoice', 'error' => '...', ...]]
 *   failed_jobs::retry('12');           // back on the original queue
 *   failed_jobs::retry_all();           // all of them
 *   failed_jobs::forget('12');          // delete one
 *   failed_jobs::flush('7d');           // delete those that failed more than 7 days ago
 *
 * Works with the configured queue driver (database or redis).
 */
final class failed_jobs
{
    /**
     * Lists failed jobs, newest first.
     *
     * @param int $limit Maximum items (0 = all).
     * @return list<array{id: string, queue: string, job: string, error: string, exception: string, failed_at: string, payload: string}>
     */
    public static function all(int $limit = 50): array
    {
        return array_map(
            static fn (object $row): array => self::describe($row),
            self::store()->failed_jobs(max(0, $limit))
        );
    }

    /**
     * One failed job by id, in the same shape as all(), or null.
     *
     * @return array{id: string, queue: string, job: string, error: string, exception: string, failed_at: string, payload: string}|null
     */
    public static function find(string|int $id): ?array
    {
        $row = self::store()->find_failed((string) $id);

        return $row !== null ? self::describe($row) : null;
    }

    /** How many failed jobs there are. */
    public static function count(): int
    {
        return count(self::store()->failed_jobs(0));
    }

    /** Puts the job back on its original queue. false if the id does not exist. */
    public static function retry(string|int $id): bool
    {
        $store = self::store();
        $row   = $store->find_failed((string) $id);

        return $row !== null && self::retry_row($store, $row);
    }

    /**
     * Puts every failed job back on the queue.
     *
     * @return int How many went back.
     */
    public static function retry_all(): int
    {
        $store = self::store();
        $count = 0;

        foreach ($store->failed_jobs(0) as $row) {
            if (self::retry_row($store, $row)) {
                $count++;
            }
        }

        return $count;
    }

    private static function retry_row(manages_failed_jobs $store, object $row): bool
    {
        $payload = json_decode((string) ($row->payload ?? ''), true);
        $batchId = is_array($payload) ? ($payload['batch_id'] ?? null) : null;

        if (!is_string($batchId) || $batchId === '') {
            return $store->retry_failed((string) $row->id);
        }

        // The batch is updated first: a fast worker could finish the job before the count changes.
        batch::record_retried($batchId);

        if ($store->retry_failed((string) $row->id)) {
            return true;
        }

        batch::record_failed($batchId);

        return false;
    }

    /** Deletes one failed job. false if the id does not exist. */
    public static function forget(string|int $id): bool
    {
        return self::store()->forget_failed((string) $id);
    }

    /**
     * Deletes failed jobs. With $older ('7d', '12h', '30m', '45s' or seconds),
     * only those that failed longer ago than that.
     *
     * @return int How many were deleted.
     */
    public static function flush(string|int|null $older = null): int
    {
        $before = $older === null || $older === '' ? null : time() - self::seconds($older);

        return self::store()->flush_failed($before);
    }

    /**
     * Turns '7d', '12h', '30m', '45s' or a number (seconds) into seconds.
     *
     * @throws InvalidArgumentException Unknown format.
     */
    public static function seconds(string|int $duration): int
    {
        if (is_int($duration)) {
            return max(0, $duration);
        }

        if (!preg_match('/^\s*(\d+)\s*([smhd]?)\s*$/i', $duration, $m)) {
            throw new InvalidArgumentException("Duração inválida: {$duration} (use 7d, 12h, 30m ou 45s).");
        }

        $unit = [
            ''  => 1,
            's' => 1,
            'm' => 60,
            'h' => 3600,
            'd' => 86400,
        ][strtolower($m[2])];

        return (int) $m[1] * $unit;
    }

    /**
     * The queue driver, if it stores failed jobs.
     */
    private static function store(): manages_failed_jobs
    {
        $driver = queue::driver();

        if (!$driver instanceof manages_failed_jobs) {
            throw new RuntimeException(
                'O driver de fila ' . get_class($driver) . ' não implementa ' . manages_failed_jobs::class . '.'
            );
        }

        return $driver;
    }

    /**
     * Turns the row from the driver into a readable array: the job class and the first line of the error.
     *
     * @return array{id: string, queue: string, job: string, error: string, exception: string, failed_at: string, payload: string}
     */
    private static function describe(object $row): array
    {
        $payload   = (string) ($row->payload ?? '');
        $decoded   = json_decode($payload, true);
        $exception = (string) ($row->exception ?? '');

        // The exception text starts with "RuntimeException: message in file:line".
        $firstLine = trim((string) strtok($exception, "\n"));

        if (mb_strlen($firstLine) > 300) {
            $firstLine = mb_substr($firstLine, 0, 297) . '...';
        }

        return [
            'id'        => (string) ($row->id ?? ''),
            'queue'     => (string) ($row->queue ?? 'default'),
            'job'       => is_array($decoded) && is_string($decoded['job'] ?? null) ? $decoded['job'] : '?',
            'error'     => $firstLine,
            'exception' => $exception,
            'failed_at' => str_replace('T', ' ', substr((string) ($row->failed_at ?? ''), 0, 19)),
            'payload'   => $payload,
        ];
    }
}
