<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;
use MUCRM\engine\support\log;
use PDO;
use PDOException;
use Throwable;

/**
 * Driver de fila no banco (tabela queue_jobs) — o comportamento de sempre.
 */
final class database_queue implements queue_driver
{
    public function push(job $job, int $delay = 0): bool
    {
        $db = connection::get_instance();

        $signature = null;

        if ($job->unique) {
            $signature = $job->signature();
        }

        $body = [
            'job'        => get_class($job),
            'data'       => $job->payload(),
            'tries'      => $job->tries,
            'created_at' => time(),
        ];

        $request_id = \MUCRM\engine\support\request_context::id();

        if ($request_id !== null) {
            $body['request_id'] = $request_id;
        }

        $body['mac'] = queue::sign_payload($body);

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
}
