<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;
use MUCRM\engine\support\log;
use PDO;
use PDOException;
use Throwable;

/**
 * Queue driver that keeps the jobs in the database (queue_jobs table).
 * Jobs that fail for good go to queue_failed_jobs (see failed_jobs).
 *
 * Taking a job from the queue is called reserving it. delete(), release() and fail() only
 * touch the job while it is still reserved by this worker:
 * the attempts column goes up on every reservation, so a row with another
 * number was already taken by someone else.
 */
final class database_queue implements queue_driver, manages_failed_jobs, reports_queue_stats, extends_reservation
{
    /**
     * For each queue: jobs ready to run, scheduled and running, and how long the oldest one waits.
     * It is a single query. A job whose worker died (expired reservation) counts as ready,
     * as in reserve().
     */
    public function stats(): array
    {
        $db      = connection::get_instance();
        $now     = date('Y-m-d\TH:i:s');
        $expired = date('Y-m-d\TH:i:s', time() - queue::retry_after());

        // Each parameter has its own name: PDO does not accept the same name twice in one query.
        $stmt = $db->prepare("
            SELECT
                queue,
                SUM(CASE WHEN (reserved_at IS NULL OR reserved_at <= :expired1) AND available_at <= :now1 THEN 1 ELSE 0 END) AS ready_count,
                SUM(CASE WHEN reserved_at IS NULL AND available_at > :now2 THEN 1 ELSE 0 END) AS delayed_count,
                SUM(CASE WHEN reserved_at IS NOT NULL AND reserved_at > :expired2 THEN 1 ELSE 0 END) AS reserved_count,
                MIN(CASE WHEN (reserved_at IS NULL OR reserved_at <= :expired3) AND available_at <= :now3 THEN available_at END) AS oldest_available
            FROM queue_jobs
            GROUP BY queue
        ");

        $stmt->execute([
            'expired1' => $expired,
            'expired2' => $expired,
            'expired3' => $expired,
            'now1'     => $now,
            'now2'     => $now,
            'now3'     => $now,
        ]);

        $stats = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $oldest = $row['oldest_available'] !== null ? strtotime((string) $row['oldest_available']) : false;

            $stats[(string) $row['queue']] = [
                'size'               => (int) $row['ready_count'],
                'delayed'            => (int) $row['delayed_count'],
                'reserved'           => (int) $row['reserved_count'],
                'oldest_age_seconds' => $oldest !== false ? max(0, time() - $oldest) : 0,
            ];
        }

        ksort($stats);

        return $stats;
    }

    /**
     * Puts the job on the queue, available after $delay seconds.
     *
     * @return bool false if a job marked as $unique is already there.
     */
    public function push(job $job, int $delay = 0): bool
    {
        $db = connection::get_instance();

        $signature = null;

        if ($job->unique) {
            $signature = $job->signature();
        }

        $body = queue::serialize_job($job);

        $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $availableAt = date(
            'Y-m-d\TH:i:s',
            time() + $delay
        );

        if ($job->unique) {
            $check = $db->prepare("
                SELECT COUNT(*)
                FROM queue_jobs
                WHERE signature = :signature
            ");

            $check->execute([
                'signature' => $signature,
            ]);

            if ($check->fetchColumn() > 0) {
                return false;
            }
        }

        $insert = static function () use ($db, $job, $payload, $signature, $availableAt): bool {
            $stmt = $db->prepare("
                INSERT INTO queue_jobs (
                    queue,
                    payload,
                    signature,
                    attempts,
                    available_at,
                    created_at
                )
                VALUES (
                    :queue,
                    :payload,
                    :signature,
                    0,
                    :availableAt,
                    :createdAt
                )
            ");

            return $stmt->execute([
                'queue'       => $job->queue,
                'payload'     => $payload,
                'signature'   => $signature,
                'availableAt' => $availableAt,
                'createdAt'   => date('Y-m-d\TH:i:s'),
            ]);
        };

        if (!$job->unique) {
            return $insert();
        }

        try {
            // Inside the app's transaction, use a savepoint (a point to go back to): on PostgreSQL,
            // a refused INSERT would otherwise cancel everything the app did in the transaction.
            return $db->inTransaction() ? (bool) $db->transaction($insert) : $insert();
        } catch (PDOException $e) {
            // Another process queued the same unique job after the check above and before the INSERT.
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * Takes the next job, or returns null. If the database closed the connection, connects again
     * and tries once more. When that fails too, the error goes up and the worker exits, so the
     * program that keeps it running starts another. Without the error, a database that is down
     * would look like an empty queue.
     */
    public function reserve(?string $queueName): ?object
    {
        return $this->with_reconnect(fn (): ?object => $this->reserve_next($queueName));
    }

    private function reserve_next(?string $queueName): ?object
    {
        $db = connection::get_instance();

        try {
            $db->beginTransaction();

            $grammar = $db->grammar();
            $expiredReservation = date('Y-m-d\TH:i:s', time() - queue::retry_after());
            $now = date('Y-m-d\TH:i:s');

            $sql = $grammar->compile_queue_next_job($queueName !== null);

            $stmt = $db->prepare($sql);

            $params = [
                'expired' => $expiredReservation,
                'now'     => $now,
            ];

            if ($queueName !== null) {
                $params['queue'] = $queueName;
            }

            $stmt->execute($params);

            $job = $stmt->fetch(PDO::FETCH_OBJ);

            if (!$job) {
                $db->rollBack();

                return null;
            }

            $update = $db->prepare("
                UPDATE queue_jobs
                SET
                    reserved_at = :now,
                    attempts = attempts + 1
                WHERE id = :id
            ");

            $update->execute([
                'now' => $now,
                'id'  => $job->id,
            ]);

            $db->commit();

            $job->attempts = (int) $job->attempts + 1;

            return $job;
        } catch (Throwable $e) {
            if (connection::lost_connection($e)) {
                throw $e;
            }

            $db->rollBack();

            log::error('Erro ao buscar o próximo job da fila: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return null;
        }
    }

    /**
     * Runs the callback. If the database had closed the connection (restart, too long without
     * use), connects again and runs it once more. Inside a transaction it does not try again:
     * what the transaction had done is lost, and the caller must get the error.
     */
    private function with_reconnect(callable $callback): mixed
    {
        $insideTransaction = connection::get_instance()->inTransaction();

        try {
            return $callback();
        } catch (Throwable $e) {
            if ($insideTransaction || !connection::lost_connection($e)) {
                throw $e;
            }

            log::warning('A conexão da fila com o banco caiu; abrindo outra: ' . $e->getMessage());
            connection::forget();

            return $callback();
        }
    }

    /**
     * SQL condition and parameters that match the job only while this worker still holds it.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function own_reservation(object $jobRow): array
    {
        if (!isset($jobRow->attempts)) {
            return ['id = :id', ['id' => $jobRow->id]];
        }

        return ['id = :id AND attempts = :attempts', ['id' => $jobRow->id, 'attempts' => (int) $jobRow->attempts]];
    }

    /** Holds the job for $seconds from now, so no other worker takes it. */
    public function extend(object $jobRow, int $seconds): void
    {
        [$where, $params] = self::own_reservation($jobRow);

        // The reservation ends retry_after seconds after reserved_at. So reserved_at receives
        // the time that makes it end exactly $seconds from now.
        $reservedAt = date('Y-m-d\TH:i:s', time() + $seconds - queue::retry_after());

        $this->with_reconnect(static fn (): bool => connection::get_instance()
            ->prepare("UPDATE queue_jobs SET reserved_at = :reservedAt WHERE {$where}")
            ->execute(['reservedAt' => $reservedAt] + $params));
    }

    /** Removes a finished job from the queue. */
    public function delete(object $jobRow): void
    {
        [$where, $params] = self::own_reservation($jobRow);

        $this->with_reconnect(static fn (): bool => connection::get_instance()
            ->prepare("DELETE FROM queue_jobs WHERE {$where}")
            ->execute($params));
    }

    /** Puts the job back on the queue, to run again after $delaySeconds seconds. */
    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
        $this->with_reconnect(function () use ($jobRow, $delaySeconds, $error): void {
            $this->release_reserved($jobRow, $delaySeconds, $error);
        });
    }

    private function release_reserved(object $jobRow, int $delaySeconds, string $error): void
    {
        $db = connection::get_instance();

        [$where, $params] = self::own_reservation($jobRow);

        $availableAt = date(
            'Y-m-d\TH:i:s',
            time() + $delaySeconds
        );

        $stmt = $db->prepare("
            UPDATE queue_jobs
            SET
                reserved_at = NULL,
                available_at = :availableAt,
                last_error = :error
            WHERE {$where}
        ");

        $stmt->execute([
            'availableAt' => $availableAt,
            'error'       => mb_strcut($error, 0, 4000, 'UTF-8'),
        ] + $params);

        if ($stmt->rowCount() === 0) {
            log::warning("O job {$jobRow->id} não voltou para a fila: outro worker já o pegou (reserva vencida).");
        }
    }

    /** Moves the job to the failed jobs table. Returns false when it was not moved. */
    public function fail(object $jobRow, string $error): bool
    {
        return (bool) $this->with_reconnect(fn (): bool => $this->move_to_failed($jobRow, $error));
    }

    private function move_to_failed(object $jobRow, string $error): bool
    {
        $db = connection::get_instance();

        $db->beginTransaction();

        try {
            $insert = $db->prepare("
                INSERT INTO queue_failed_jobs (
                    queue,
                    payload,
                    exception,
                    failed_at
                ) VALUES (
                    :queue,
                    :payload,
                    :exception,
                    :failed_at
                )
            ");

            $insert->execute([
                'queue'      => $jobRow->queue ?? 'default',
                'payload'    => $jobRow->payload,
                'exception'  => mb_strcut($error, 0, 4000, 'UTF-8'),
                'failed_at'  => date('Y-m-d\TH:i:s'),
            ]);

            [$where, $params] = self::own_reservation($jobRow);

            $delete = $db->prepare("DELETE FROM queue_jobs WHERE {$where}");
            $delete->execute($params);

            if ($delete->rowCount() === 0 && $this->still_queued($jobRow)) {
                $db->rollBack();

                log::warning("O job {$jobRow->id} não foi movido para queue_failed_jobs: outro worker já o pegou (reserva vencida).");

                return false;
            }

            $db->commit();

            log::error("Job {$jobRow->id} movido para queue_failed_jobs.");

            return true;
        } catch (Throwable $e) {
            if (connection::lost_connection($e)) {
                throw $e;
            }

            $db->rollBack();

            log::error("Erro ao mover o job {$jobRow->id} para queue_failed_jobs: " . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return false;
        }
    }

    private function still_queued(object $jobRow): bool
    {
        $stmt = connection::get_instance()->prepare('SELECT COUNT(*) FROM queue_jobs WHERE id = :id');
        $stmt->execute(['id' => $jobRow->id]);

        return (int) $stmt->fetchColumn() > 0;
    }

    // Failed jobs (queue_failed_jobs)

    /**
     * Failed jobs, newest first.
     *
     * @param int $limit Maximum items (0 = all).
     * @return list<object>
     */
    public function failed_jobs(int $limit = 50): array
    {
        $db = connection::get_instance();

        // Each database writes LIMIT in a different way, so read in order and stop at the limit.
        $stmt = $db->prepare('SELECT id, queue, payload, exception, failed_at FROM queue_failed_jobs ORDER BY id DESC');
        $stmt->execute();

        $rows = [];

        while (($row = $stmt->fetch(PDO::FETCH_OBJ)) !== false) {
            $rows[] = $row;

            if ($limit > 0 && count($rows) >= $limit) {
                break;
            }
        }

        $stmt->closeCursor();

        return $rows;
    }

    /** One failed job by id, or null. */
    public function find_failed(string $id): ?object
    {
        if (!ctype_digit($id)) {
            return null;
        }

        $stmt = connection::get_instance()->prepare(
            'SELECT id, queue, payload, exception, failed_at FROM queue_failed_jobs WHERE id = :id'
        );
        $stmt->execute(['id' => (int) $id]);

        $row = $stmt->fetch(PDO::FETCH_OBJ);
        $stmt->closeCursor();

        return $row !== false ? $row : null;
    }

    /** Puts the failed job back on its original queue. Returns false if the id does not exist. */
    public function retry_failed(string $id): bool
    {
        $db = connection::get_instance();

        return (bool) $db->transaction(function () use ($db, $id): bool {
            $failed = $this->find_failed($id);

            if ($failed === null) {
                return false;
            }

            // The job goes back with the signature it already had: the worker checks it again.
            $insert = $db->prepare("
                INSERT INTO queue_jobs (queue, payload, signature, attempts, available_at, created_at)
                VALUES (:queue, :payload, NULL, 0, :availableAt, :createdAt)
            ");

            $now = date('Y-m-d\TH:i:s');

            $insert->execute([
                'queue'       => (string) ($failed->queue ?? 'default'),
                'payload'     => (string) $failed->payload,
                'availableAt' => $now,
                'createdAt'   => $now,
            ]);

            $delete = $db->prepare('DELETE FROM queue_failed_jobs WHERE id = :id');
            $delete->execute(['id' => (int) $id]);

            return true;
        });
    }

    /** Deletes one failed job. Returns false if the id does not exist. */
    public function forget_failed(string $id): bool
    {
        if (!ctype_digit($id)) {
            return false;
        }

        $delete = connection::get_instance()->prepare('DELETE FROM queue_failed_jobs WHERE id = :id');
        $delete->execute(['id' => (int) $id]);

        return $delete->rowCount() > 0;
    }

    /** Deletes failed jobs and returns how many. With $before (timestamp), only those that failed before it. */
    public function flush_failed(?int $before = null): int
    {
        $db = connection::get_instance();

        if ($before === null) {
            $delete = $db->prepare('DELETE FROM queue_failed_jobs');
            $delete->execute();

            return $delete->rowCount();
        }

        $delete = $db->prepare('DELETE FROM queue_failed_jobs WHERE failed_at < :before');
        $delete->execute(['before' => date('Y-m-d\TH:i:s', $before)]);

        return $delete->rowCount();
    }
}
