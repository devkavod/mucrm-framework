<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;
use PDOException;

/**
 * Fila de jobs no banco (tabela queue_jobs).
 *
 * Cada job é gravado com uma assinatura HMAC-SHA256 (ver signing_key()); o worker
 * recusa jobs com assinatura ausente ou inválida.
 */
class queue
{
    /**
     * Assina o corpo serializável do job (job + data + created_at).
     */
    public static function sign_payload(array $body): string
    {
        // Jobs antigos (sem request_id) continuam com o mesmo MAC.
        $canonical = [
            'job'        => $body['job'] ?? '',
            'data'       => $body['data'] ?? [],
            'created_at' => $body['created_at'] ?? 0,
        ];

        if (array_key_exists('request_id', $body)) {
            $canonical['request_id'] = $body['request_id'];
        }

        return hash_hmac(
            'sha256',
            (string) json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            self::signing_key()
        );
    }

    /**
     * Chave usada para HMAC de integridade da fila (system.app_key).
     */
    public static function signing_key(): string
    {
        $key = (string) (config('system.app_key') ?: '');

        if ($key === '') {
            throw new \RuntimeException('Chave de assinatura da fila ausente: defina system.app_key em config/system.php.');
        }

        return $key;
    }

    /**
     * Coloca o job na fila. Prefira job::dispatch().
     *
     * @param job $job   Job a enfileirar.
     * @param int $delay Segundos até o job ficar disponível.
     * @return bool false se o job for duplicado ($unique) ou a gravação falhar.
     */
    public static function push(
        job $job,
        int $delay = 0
    ): bool {

        $db = connection::get_instance();

        // Chave de duplicidade ($unique), diferente do HMAC de integridade do payload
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

        $body['mac'] = self::sign_payload($body);

        $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $availableAt = date(
            'Y-m-d\TH:i:s',
            time() + $delay
        );

        // Já existe um job com a mesma chave de duplicidade?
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

            // Ex.: violação do índice único de signature
            return false;
        }
    }
}
