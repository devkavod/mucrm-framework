<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;
use MUCRM\engine\support\log;
use PDO;
use Throwable;

class worker
{
    private object $db;

    /**
     * Máximo de jobs por execução
     */
    private int $maxJobs = 100;

    /**
     * Tempo para considerar um job abandonado
     */
    private int $retryAfter = 90;

    /**
     * Fila específica
     */
    private ?string $queue = null;

    public function __construct(?string $queue = null)
    {
        $this->db = connection::get_instance();

        $this->queue = $queue;
    }

    /**
     * Inicia processamento
     */
    public function run(): void
    {
        if (config('system.debug')) {
            log::info('Queue Worker iniciado');
        }

        $processed = 0;

        while ($processed < $this->maxJobs) {

            $job = $this->get_next_job();

            if (!$job) {
                break;
            }

            $this->process($job);

            $processed++;
        }

        if (config('system.debug')) {
            log::info("
                Worker finalizado.
                Jobs processados: {$processed}
            ");
        }
    }

    /**
     * Busca próximo job disponível
     */
    private function get_next_job(): ?object
    {
        $now = date('Y-m-d\TH:i:s');

        $expiredReservation = date(
            'Y-m-d\TH:i:s',
            time() - $this->retryAfter
        );

        $this->db->beginTransaction();

        try {

            $grammar = $this->db->grammar();

            $sql = $grammar->compile_queue_next_job(
                $this->queue !== null
            );

            $stmt = $this->db->prepare($sql);

            $params = [
                'expired' => $expiredReservation,
                'now'     => $now,
            ];

            if ($this->queue !== null) {
                $params['queue'] = $this->queue;
            }

            $stmt->execute($params);

            $job = $stmt->fetch(PDO::FETCH_OBJ);

            if (!$job) {

                $this->db->rollBack();

                return null;
            }

            /**
             * Reserva job
             */
            $update = $this->db->prepare("
                UPDATE mucrm_jobs
                SET
                    reserved_at = :now,
                    attempts = attempts + 1
                WHERE id = :id
            ");

            $update->execute([
                'now' => $now,
                'id'  => $job->id,
            ]);

            $this->db->commit();

            return $job;
        } catch (Throwable $e) {

            $this->db->rollBack();

            log::error($e);

            return null;
        }
    }

    /**
     * Executa job
     */
    private function process(object $jobRow): void
    {
        $start = microtime(true);

        try {

            $payload = json_decode(
                $jobRow->payload,
                true
            );

            if (!$payload || !is_array($payload)) {
                throw new \Exception(
                    'Payload inválido'
                );
            }

            $jobClass = $payload['job'] ?? null;
            $data     = $payload['data'] ?? [];
            $mac      = $payload['mac'] ?? null;

            if (!is_string($jobClass) || $jobClass === '') {
                throw new \Exception('Classe do job ausente');
            }

            // Allowlist: jobs da aplicação (legado Jobs\ + shared\jobs + modules)
            $allowed = str_starts_with($jobClass, 'MUCRM\\Jobs\\')
                || str_starts_with($jobClass, 'MUCRM\\shared\\jobs\\')
                || str_starts_with($jobClass, 'MUCRM\\modules\\');

            if (!$allowed) {
                throw new \Exception("job class não permitida: {$jobClass}");
            }

            if (!is_string($mac) || $mac === '') {
                throw new \Exception('Assinatura HMAC ausente no payload');
            }

            $expectedMac = queue::sign_payload($payload);

            if (!hash_equals($expectedMac, $mac)) {
                throw new \Exception('Assinatura HMAC inválida — possível adulteração da fila');
            }

            if (!class_exists($jobClass)) {
                throw new \Exception(
                    "job {$jobClass} não encontrada"
                );
            }

            if (!is_subclass_of($jobClass, job::class)) {
                throw new \Exception("job {$jobClass} deve estender " . job::class);
            }

            $job = new $jobClass(is_array($data) ? $data : []);

            if (!method_exists($job, 'handle')) {
                throw new \Exception(
                    "Método handle inexistente"
                );
            }

            if (config('system.debug')) {
                log::info("
                    Processando job {$jobClass}
                ");
            }

            /**
             * EXECUÇÃO
             */
            $job->handle();

            /**
             * REMOVE DA FILA
             */
            $delete = $this->db->prepare("
                DELETE FROM mucrm_jobs
                WHERE id = :id
            ");

            $delete->execute([
                'id' => $jobRow->id,
            ]);

            $time = round(
                microtime(true) - $start,
                2
            );

            if (config('system.debug')) {
                log::info("
                    job {$jobClass}
                    processado com sucesso
                    em {$time}s
                ");
            }
        } catch (Throwable $e) {

            log::error('Queue job falhou: ' . $e->getMessage(), [
                'job_id' => $jobRow->id ?? null,
                'file'   => $e->getFile(),
                'line'   => $e->getLine(),
            ]);

            $this->handle_failure(
                $jobRow,
                $e
            );
        }
    }

    /**
     * Retry / falha
     */
    private function handle_failure(
        object $jobRow,
        Throwable $exception
    ): void {

        $backoff = [
            1 => 10,
            2 => 30,
            3 => 120,
        ];

        $attempt = $jobRow->attempts;

        $maxTries = 3;

        if ($attempt < $maxTries) {

            $delay = $backoff[$attempt] ?? 60;

            $availableAt = date(
                'Y-m-d\TH:i:s',
                time() + $delay
            );

            log::warning("
                job {$jobRow->id} falhou.
                Tentativa {$attempt}/{$maxTries}.
                Retry em {$delay}s
            ");

            $stmt = $this->db->prepare("
                UPDATE mucrm_jobs
                SET
                    reserved_at = NULL,
                    available_at = :availableAt,
                    last_error = :error
                WHERE id = :id
            ");

            $stmt->execute([
                'availableAt' => $availableAt,
                'error'       => substr(
                    (string) $exception,
                    0,
                    4000
                ),
                'id' => $jobRow->id,
            ]);

            return;
        }

        $this->move_to_failed(
            $jobRow,
            $exception
        );
    }

    /**
     * Move para failed jobs
     */
    private function move_to_failed(
        object $jobRow,
        Throwable $exception
    ): void {

        $this->db->beginTransaction();

        try {

            $insert = $this->db->prepare("
                INSERT INTO mucrm_failed_jobs (
                    queue,
                    payload,
                    exception,
                    failed_at
                )
                VALUES (
                    :queue,
                    :payload,
                    :exception,
                    :failed_at
                )
            ");

            $insert->execute([
                'queue'     => $jobRow->queue,
                'payload'   => $jobRow->payload,
                'exception' => substr(
                    (string) $exception,
                    0,
                    4000
                ),
                'failed_at' => date(
                    'Y-m-d\TH:i:s'
                ),
            ]);

            $delete = $this->db->prepare("
                DELETE FROM mucrm_jobs
                WHERE id = :id
            ");

            $delete->execute([
                'id' => $jobRow->id,
            ]);

            $this->db->commit();

            log::error("
                job {$jobRow->id}
                movido para mucrm_failed_jobs
            ");
        } catch (Throwable $e) {

            $this->db->rollBack();

            log::error($e);
        }
    }
}
