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
     * request_id, chain e batch_id entram no MAC quando presentes.
     *
     * @param string|null $key Chave do HMAC; padrão: a app_key atual.
     */
    public static function sign_payload(array $body, ?string $key = null): string
    {
        // Jobs antigos (sem request_id/chain/batch_id) continuam com o mesmo MAC.
        $canonical = [
            'job'        => $body['job'] ?? '',
            'data'       => $body['data'] ?? [],
            'created_at' => $body['created_at'] ?? 0,
        ];

        if (array_key_exists('request_id', $body)) {
            $canonical['request_id'] = $body['request_id'];
        }

        if (array_key_exists('chain', $body)) {
            $canonical['chain'] = $body['chain'];
        }

        if (array_key_exists('batch_id', $body)) {
            $canonical['batch_id'] = $body['batch_id'];
        }

        return hash_hmac(
            'sha256',
            (string) json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $key ?? self::signing_key()
        );
    }

    /**
     * A assinatura do job confere com a app_key atual ou com uma anterior
     * (APP_PREVIOUS_KEYS)? Assim os jobs que estavam na fila durante um key:rotate
     * continuam rodando.
     *
     * @param array<string, mixed> $payload
     */
    public static function verify_payload(array $payload, string $mac): bool
    {
        // Sem chave atual, o push já teria falhado: exige como antes.
        self::signing_key();

        foreach (\MUCRM\engine\support\app_key::all() as $key) {
            if (hash_equals(self::sign_payload($payload, $key), $mac)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Monta o JSON assinado gravado na fila a partir da instância do job.
     *
     * @return array<string, mixed>
     */
    public static function serialize_job(job $job): array
    {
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

        if ($job->chain !== null && $job->chain !== []) {
            $body['chain'] = $job->chain;
        }

        if ($job->batchId !== null && $job->batchId !== '') {
            $body['batch_id'] = $job->batchId;
        }

        $body['mac'] = self::sign_payload($body);

        return $body;
    }

    /**
     * Cadeia: B só entra na fila depois que A termina com sucesso.
     *
     * @param list<job> $jobs
     */
    public static function chain(array $jobs): pending_chain
    {
        return new pending_chain($jobs);
    }

    /**
     * Lote: todos entram na fila; o progresso fica em batch::find().
     *
     * @param list<job> $jobs
     */
    public static function batch(array $jobs): pending_batch
    {
        return new pending_batch($jobs);
    }

    /**
     * Chave usada para HMAC de integridade da fila (system.app_key).
     */
    public static function signing_key(): string
    {
        $key = \MUCRM\engine\support\app_key::current();

        if ($key === null) {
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

    /**
     * Driver atual sem criar um novo (null se ainda não houve push/reserve).
     */
    public static function current_driver(): ?queue_driver
    {
        return self::$driver;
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
