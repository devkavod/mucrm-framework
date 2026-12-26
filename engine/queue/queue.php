<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;

/**
 * Job queue. The driver comes from system.queue.default (database or redis).
 * Without that setting: database (queue_jobs table).
 *
 * Inside DB::transaction(), the database driver saves the job in the same transaction: a
 * rollback removes the job too. With Redis, the job is only queued after the commit.
 *
 * Each job is stored with an HMAC-SHA256 signature, a code made with the app's secret key
 * that shows whether the data was changed (see signing_key()). The worker
 * refuses jobs with a missing or invalid signature.
 *
 * A job held by a worker for more than system.queue.retry_after seconds (default 90; the worker
 * asks for more time when the job's $timeout is longer) is treated as
 * abandoned: its worker died, and another one takes it.
 */
class queue
{
    /** Default of system.queue.retry_after, in seconds. */
    public const RETRY_AFTER = 90;

    /** Job settings that can be changed on one job and are stored with it on the queue. */
    private const JOB_OPTIONS = ['tries', 'timeout', 'backoff'];

    /** Settings stored for the next jobs of a chain, which the worker creates later. */
    private const CHAIN_OPTIONS = ['tries', 'timeout', 'backoff', 'queue', 'unique', 'uniqueByPayload'];

    private static ?queue_driver $driver = null;

    /**
     * Signs the main data of the job (job + data + created_at).
     * request_id, chain and batch_id are signed too when they are present. Options and
     * traceparent have a separate signature (see sign()).
     *
     * @param string|null $key Secret key; default: the current app_key.
     */
    public static function sign_payload(array $body, ?string $key = null): string
    {
        // Without these keys, the signature is made only from the three fields.
        $canonical = [
            'job'        => $body['job'] ?? '',
            'data'       => $body['data'] ?? [],
            'created_at' => $body['created_at'] ?? 0,
        ];

        foreach (['request_id', 'chain', 'batch_id'] as $key_name) {
            if (array_key_exists($key_name, $body)) {
                $canonical[$key_name] = $body[$key_name];
            }
        }

        return hash_hmac(
            'sha256',
            (string) json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $key ?? self::signing_key()
        );
    }

    /**
     * The data with its signatures: mac and, when there are options or a traceparent, extra_mac.
     *
     * @internal
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function sign(array $body): array
    {
        $body['mac'] = self::sign_payload($body);

        if (isset($body['options']) || isset($body['traceparent'])) {
            $body['extra_mac'] = self::sign_extras($body, $body['mac'], self::signing_key());
        }

        return $body;
    }

    /**
     * Signs what the mac does not cover. The mac is part of this signature, so the options
     * of one job are not valid in another.
     *
     * @param array<string, mixed> $body
     */
    private static function sign_extras(array $body, string $mac, string $key): string
    {
        return hash_hmac('sha256', (string) json_encode([
            'mac'         => $mac,
            'options'     => $body['options'] ?? null,
            'traceparent' => $body['traceparent'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $key);
    }

    /**
     * Does the job's signature match the current app_key or a previous one
     * (APP_PREVIOUS_KEYS)? With the previous ones, jobs that were waiting during a key:rotate
     * still run.
     *
     * @param array<string, mixed> $payload
     */
    public static function verify_payload(array $payload, string $mac): bool
    {
        // Without a current key this throws an error, as it does when queueing.
        self::signing_key();

        foreach (\MUCRM\engine\support\app_key::all() as $key) {
            if (hash_equals(self::sign_payload($payload, $key), $mac)) {
                return !(isset($payload['options']) || isset($payload['traceparent']))
                    || hash_equals(self::sign_extras($payload, $mac, $key), (string) ($payload['extra_mac'] ?? ''));
            }
        }

        return false;
    }

    /**
     * Turns the job into the signed array that is stored on the queue as JSON.
     *
     * @return array<string, mixed>
     * @throws \InvalidArgumentException When the job data cannot become JSON.
     */
    public static function serialize_job(job $job): array
    {
        $body = [
            'job'        => get_class($job),
            'data'       => self::plain_data($job),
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

        $options = self::changed_options($job, self::JOB_OPTIONS);

        if ($options !== []) {
            $body['options'] = $options;
        }

        // Links the job to the request that queued it, so both appear together in the tracing.
        $traceparent = \MUCRM\engine\telemetry\tracer::traceparent();

        if ($traceparent !== null) {
            $body['traceparent'] = $traceparent;
        }

        return self::sign($body);
    }

    /**
     * The job data as the worker will read it, after becoming JSON (an object becomes an array).
     * The signature is made from this, so it is still valid when the worker checks it.
     *
     * @return array<string, mixed>
     * @throws \InvalidArgumentException When the data cannot become JSON (text that is not UTF-8, NAN).
     */
    private static function plain_data(job $job): array
    {
        try {
            $json = json_encode($job->payload(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Os dados do job ' . get_class($job) . ' não viram JSON: ' . $e->getMessage(), 0, $e);
        }

        return (array) json_decode($json, true);
    }

    /**
     * Settings changed on this job ($job->tries = 1) that differ from the class. Only these
     * go on the queue; the others are read from the class when the job runs.
     *
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private static function changed_options(job $job, array $names): array
    {
        $defaults = (new \ReflectionClass($job))->getDefaultProperties();
        $changed  = [];

        foreach ($names as $name) {
            if ($job->{$name} !== ($defaults[$name] ?? null)) {
                $changed[$name] = $job->{$name};
            }
        }

        return $changed;
    }

    /**
     * @internal The job as an array, for a chain or a batch: ['job' => ..., 'data' => ..., 'options' => ...].
     *
     * @return array{job: class-string<job>, data: array<string, mixed>, options?: array<string, mixed>}
     */
    public static function pack_job(job $job): array
    {
        $item    = ['job' => get_class($job), 'data' => self::plain_data($job)];
        $options = self::changed_options($job, self::CHAIN_OPTIONS);

        if ($options !== []) {
            $item['options'] = $options;
        }

        return $item;
    }

    /**
     * @internal Creates the job again from pack_job(). Check the signature of the data first.
     *
     * @param array<string, mixed> $item
     * @throws \RuntimeException When the class does not exist or is not a job.
     */
    public static function unpack_job(array $item): job
    {
        $class = $item['job'] ?? null;

        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, job::class)) {
            throw new \RuntimeException('Classe de job inválida: ' . (is_string($class) ? $class : gettype($class)));
        }

        $job = new $class(is_array($item['data'] ?? null) ? $item['data'] : []);
        self::apply_options($job, $item['options'] ?? null);

        return $job;
    }

    /**
     * @internal Puts back on the job the settings that came with it from the queue (signature already checked).
     */
    public static function apply_options(job $job, mixed $options): void
    {
        foreach (is_array($options) ? $options : [] as $name => $value) {
            if (in_array($name, self::CHAIN_OPTIONS, true)) {
                $job->{$name} = $value;
            }
        }
    }

    /**
     * Seconds until a reserved job is treated as abandoned (system.queue.retry_after).
     */
    public static function retry_after(): int
    {
        $configured = function_exists('config') ? config('system.queue.retry_after') : null;

        return is_numeric($configured) && (int) $configured > 0 ? (int) $configured : self::RETRY_AFTER;
    }

    /**
     * Chain: each job only goes on the queue after the previous one succeeds.
     *
     * @param list<job> $jobs
     */
    public static function chain(array $jobs): pending_chain
    {
        return new pending_chain($jobs);
    }

    /**
     * Batch: all the jobs go on the queue together; see the progress with batch::find().
     *
     * @param list<job> $jobs
     */
    public static function batch(array $jobs): pending_batch
    {
        return new pending_batch($jobs);
    }

    /**
     * Secret key that signs the jobs (system.app_key).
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
     * Puts the job on the queue. In the app, prefer job::dispatch().
     *
     * @param job $job   Job to queue.
     * @param int $delay Seconds until the job becomes available.
     * @return bool false if an equal job is already on the queue ($unique).
     * @throws \Throwable When the write fails or the data cannot become JSON.
     */
    public static function push(job $job, int $delay = 0): bool
    {
        if (self::should_defer_until_commit()) {
            // Data that cannot be stored must fail here, on the dispatch line, not after the commit.
            self::plain_data($job);

            connection::after_commit(static function () use ($job, $delay): void {
                self::driver()->push($job, $delay);
            });

            return true;
        }

        return self::driver()->push($job, $delay);
    }

    /**
     * Redis does not take part in the database transaction: the job waits for the commit.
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

    /** The queue driver from the config, created on the first call. */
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

    /** Changes the driver (tests). null goes back to the one in the config. */
    public static function set_driver(?queue_driver $driver): void
    {
        self::$driver = $driver;
    }

    /**
     * The current driver, without creating one (null if the queue has not been used yet).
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
