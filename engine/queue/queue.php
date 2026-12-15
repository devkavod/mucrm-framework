<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;

/**
 * Job queue. The driver comes from system.queue.default (database|redis).
 * With no key, database — the long-standing behavior (queue_jobs table).
 *
 * Inside DB::transaction(), a push on the database driver joins the same
 * PDO transaction. On Redis, the push happens only after commit (outbox).
 *
 * Each job is stored with an HMAC-SHA256 signature (see signing_key()); the worker
 * refuses jobs with a missing or invalid signature.
 */
class queue
{
    private static ?queue_driver $driver = null;

    /**
     * Signs the job's serializable body (job + data + created_at).
     * request_id, chain and batch_id join the MAC when they are present.
     *
     * @param string|null $key HMAC key; default: the current app_key.
     */
    public static function sign_payload(array $body, ?string $key = null): string
    {
        // Old jobs (no request_id/chain/batch_id) keep the same MAC.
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
     * Does the job's signature match the current app_key or a previous one
     * (APP_PREVIOUS_KEYS)? That way jobs already on the queue during a key:rotate
     * keep running.
     *
     * @param array<string, mixed> $payload
     */
    public static function verify_payload(array $payload, string $mac): bool
    {
        // With no current key, the push would already have failed: require it as before.
        self::signing_key();

        foreach (\MUCRM\engine\support\app_key::all() as $key) {
            if (hash_equals(self::sign_payload($payload, $key), $mac)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Builds the signed JSON stored on the queue from the job instance.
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
     * Chain: B only goes on the queue after A finishes successfully.
     *
     * @param list<job> $jobs
     */
    public static function chain(array $jobs): pending_chain
    {
        return new pending_chain($jobs);
    }

    /**
     * Batch: all of them go on the queue; progress lives in batch::find().
     *
     * @param list<job> $jobs
     */
    public static function batch(array $jobs): pending_batch
    {
        return new pending_batch($jobs);
    }

    /**
     * Key used for the queue integrity HMAC (system.app_key).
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
     * Puts the job on the queue. Prefer job::dispatch().
     *
     * @param job $job   Job to queue.
     * @param int $delay Seconds until the job becomes available.
     * @return bool false if the job is a duplicate ($unique) or the write fails.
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
     * Redis does not join the PDO transaction: the push waits until commit.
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

    /** Swaps the driver at runtime (tests). */
    public static function set_driver(?queue_driver $driver): void
    {
        self::$driver = $driver;
    }

    /**
     * Current driver without creating a new one (null if there has been no push/reserve yet).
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
