<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;
use MUCRM\engine\support\log;
use PDO;
use PDOException;
use Throwable;

/**
 * Driver de fila no banco (tabela queue_jobs) — o comportamento de sempre.
 * Os jobs que falham de vez ficam em queue_failed_jobs (ver failed_jobs).
 */
final class database_queue implements queue_driver, manages_failed_jobs, reports_queue_stats
{
    /**
     * Jobs por fila: prontos, agendados, em processamento e a espera do mais velho.
     * Uma consulta agrupada; reserva vencida (worker que morreu) conta como pronta,
     * igual ao reserve().
     */
    public function stats(): array
    {
        $db      = connection::get_instance();
        $now     = date('Y-m-d\TH:i:s');
        $expired = date('Y-m-d\TH:i:s', time() - 90);

        // Nomes diferentes para cada parâmetro: o PDO nativo não aceita repetir.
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

    public function push(job $job, int $delay = 0): bool
    {
        $db = connection::get_instance();

        $signature = null;

        if ($job->unique) {
            $signature = $job->signature();
        }

        $body = queue::serialize_job($job);

        $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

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

        try {
            return $stmt->execute([
                'queue'       => $job->queue,
                'payload'     => $payload,
                'signature'   => $signature,
                'availableAt' => $availableAt,
                'createdAt'   => date('Y-m-d\TH:i:s'),
            ]);
        } catch (PDOException $e) {
            return false;
        }
    }

    public function reserve(?string $queueName): ?object
    {
        $db = connection::get_instance();

        try {
            $db->beginTransaction();

            $grammar = $db->grammar();
            $expiredReservation = date('Y-m-d\TH:i:s', time() - 90);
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
            $db->rollBack();

            log::error('Erro ao buscar o próximo job da fila: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return null;
        }
    }

    public function delete(object $jobRow): void
    {
        $db = connection::get_instance();
        $delete = $db->prepare('DELETE FROM queue_jobs WHERE id = :id');
        $delete->execute(['id' => $jobRow->id]);
    }

    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
        $db = connection::get_instance();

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
            WHERE id = :id
        ");

        $stmt->execute([
            'availableAt' => $availableAt,
            'error'       => substr($error, 0, 4000),
            'id'          => $jobRow->id,
        ]);
    }

    public function fail(object $jobRow, string $error): bool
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
                'exception'  => substr($error, 0, 4000),
                'failed_at'  => date('Y-m-d\TH:i:s'),
            ]);

            $this->delete($jobRow);

            $db->commit();

            log::error("Job {$jobRow->id} movido para queue_failed_jobs.");

            return true;
        } catch (Throwable $e) {
            $db->rollBack();

            log::error("Erro ao mover o job {$jobRow->id} para queue_failed_jobs: " . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return false;
        }
    }

    // ─── Jobs falhos (queue_failed_jobs) ─────────────────────────────────────

    public function failed_jobs(int $limit = 50): array
    {
        $db = connection::get_instance();

        // Sem LIMIT/TOP no SQL (cada banco escreve de um jeito): lê na ordem e para no limite.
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

    public function retry_failed(string $id): bool
    {
        $db = connection::get_instance();

        return (bool) $db->transaction(function () use ($db, $id): bool {
            $failed = $this->find_failed($id);

            if ($failed === null) {
                return false;
            }

            // Mesmo payload (já assinado): o worker confere o HMAC de novo ao executar.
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

    public function forget_failed(string $id): bool
    {
        if (!ctype_digit($id)) {
            return false;
        }

        $delete = connection::get_instance()->prepare('DELETE FROM queue_failed_jobs WHERE id = :id');
        $delete->execute(['id' => (int) $id]);

        return $delete->rowCount() > 0;
    }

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
