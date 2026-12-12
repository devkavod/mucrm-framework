<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;

/**
 * Fila de jobs. O driver vem de system.queue.default (database|redis).
 * Sem chave, database — o comportamento de sempre (tabela queue_jobs).
 *
 * Dentro de DB::transaction(), o push no driver database entra na mesma
 * transação PDO. No Redis, o push só acontece depois do commit (outbox).
 *
 * Cada job é gravado com uma assinatura HMAC-SHA256 (ver signing_key()); o worker
 * recusa jobs com assinatura ausente ou inválida.
 */
class queue
{
    private static ?queue_driver $driver = null;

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
    public static function push(job $job, int $delay = 0): bool
    {
        if (self::should_defer_until_commit()) {
            connection::after_commit(static function () use ($job, $delay): void {
                self::driver()->push($job, $delay);
            });

            return true;
        }

        return self::driver()->push($job, $delay);
    }

    /**
     * Redis não entra na transação PDO: adia o push até o commit.
     */
    private static function should_defer_until_commit(): bool
    {
        $name = 'database';

        if (function_exists('config')) {
            $configured = config('system.queue.default');

            if (is_string($configured) && $configured !== '') {
                $name = strtolower($configured);
            }
        }

        if ($name !== 'redis') {
            return false;
        }

        try {
            $db = connection::get_instance();

            return method_exists($db, 'inTransaction') && $db->inTransaction();
        } catch (\Throwable) {
            return false;
        }
    }

    public static function driver(): queue_driver
    {
        if (self::$driver !== null) {
            return self::$driver;
        }

        $name = 'database';

        if (function_exists('config')) {
            $configured = config('system.queue.default');

            if (is_string($configured) && $configured !== '') {
                $name = strtolower($configured);
            }
        }

        self::$driver = match ($name) {
            'redis' => new redis_queue(self::redis_connection_name()),
            default => new database_queue(),
        };

        return self::$driver;
    }

    /** Troca o driver em runtime (testes). */
    public static function set_driver(?queue_driver $driver): void
    {
        self::$driver = $driver;
    }

    private static function redis_connection_name(): string
    {
        if (function_exists('config')) {
            $name = config('system.queue.redis');

            if (is_string($name) && $name !== '') {
                return $name;
            }

            $name = config('system.queue.connection');

            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        return 'default';
    }
}
