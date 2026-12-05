<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;
use PDOException;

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
     */
    public static function signing_key(): string
    {
        $key = (string) (config('system.license.master_key') ?: config('system.app_key') ?: '');

        if ($key === '') {
            throw new \RuntimeException('Chave de assinatura da fila ausente (system.license.master_key).');
        }

        return $key;
    }

    public static function push(
        job $job,
        int $delay = 0
    ): bool {

        $db = connection::get_instance();

        /**
         * Signature única (dedupe) — distinta do HMAC de integridade no payload.
         */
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

        /**
         * Payload serializado
         */
        $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        /**
         * Delay
         */
        $availableAt = date(
            'Y-m-d\TH:i:s',
            time() + $delay
        );

        /**
         * Verifica duplicidade
         */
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

        /**
         * Insert
         */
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

            /**
             * Unique violation
             */
            return false;
        }
    }
}
