<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;
use PDOException;

/**
 * Fila de jobs no banco (tabela mucrm_jobs).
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
        $canonical = json_encode([
            'job'        => $body['job'] ?? '',
            'data'       => $body['data'] ?? [],
            'created_at' => $body['created_at'] ?? 0,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash_hmac('sha256', (string) $canonical, self::signing_key());
    }

    /**
     * Chave usada para HMAC de integridade da fila.
     *
     * Projetos novos usam system.app_key. system.license.master_key continua aceito
     * (e com prioridade) para não invalidar jobs já enfileirados em projetos antigos.
     */
    public static function signing_key(): string
    {
        $key = (string) (config('system.license.master_key') ?: config('system.app_key') ?: '');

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
                FROM mucrm_jobs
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
            INSERT INTO mucrm_jobs (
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
