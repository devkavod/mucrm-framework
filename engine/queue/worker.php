<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\database\connection;
use MUCRM\engine\eloquent\model;
use MUCRM\engine\foundation\maintenance;
use MUCRM\engine\support\auth\auth;
use MUCRM\engine\support\exception_reporter;
use MUCRM\engine\support\log;
use MUCRM\engine\support\request_context;
use MUCRM\engine\support\translator;
use MUCRM\engine\telemetry\metrics;
use MUCRM\engine\telemetry\tracer;
use Throwable;

/**
 * Takes jobs from the queue and runs them, after checking the signature and the class of each one.
 *
 * Two modes:
 *   run()   php mucrm jobs:run: up to 100 jobs, then exits when the queue is empty (cron every minute).
 *   work()  php mucrm jobs:work: keeps running and sleeps when there is no job. Use it with a
 *           program that starts it again when it exits (supervisor, systemd, Kubernetes): it exits
 *           by itself at --max-time, --memory or --max-jobs. On SIGTERM (the system asking it
 *           to stop) it finishes the current job first.
 *
 * Priority: with 'high,default,low', default is only looked at when high is empty,
 * and so on; after each job it starts again from the first.
 *
 * A job that fails goes back on the queue according to the job's $backoff and, once $tries
 * is used up, becomes a permanent failure and failed() is called. With the defaults (3 tries,
 * [10, 30, 120]), it waits 10s, then 30s, and fails on the third. A job whose worker died is
 * picked up again after system.queue.retry_after seconds (90), and that counts as a try.
 *
 * Each job starts clean: the models and the login kept in memory by the previous one are gone,
 * the language is the one in config, and a transaction left open is rolled back (and the job
 * that left it open fails).
 *
 * With the pcntl extension (Linux/macOS), a job that runs past $timeout seconds is
 * interrupted and counts as a failure. Without pcntl (e.g. Windows) there is no time limit.
 */
class worker
{
    /** Jobs of the framework itself that the worker accepts (they are not in the app's namespaces). */
    private const ENGINE_JOBS = [
        \MUCRM\engine\mail\send_mail_job::class,
        \MUCRM\engine\notification\send_notification_job::class,
        \MUCRM\engine\console\run_command_job::class,
        \MUCRM\engine\event\run_listener_job::class,
    ];

    /** Extra time, in seconds, that the job stays held after its $timeout. */
    private const RESERVATION_MARGIN = 30;

    /** How long a job without a time limit ($timeout = 0) is held, in seconds. */
    private const RESERVATION_WITHOUT_LIMIT = 86400;

    /**
     * Maximum jobs per run() execution.
     */
    private int $maxJobs = 100;

    /**
     * Queues in priority order (null = all of them, no order).
     *
     * @var list<string>|null
     */
    private ?array $queues = null;

    private queue_driver $driver;

    /**
     * true after a request to stop (SIGTERM, SIGINT, SIGQUIT or stop()): the current job
     * finishes and work() exits before taking the next one.
     */
    private bool $shouldQuit = false;

    /**
     * @param string|null $queue Queue to process (the queue column), or several in
     *                           priority order separated by commas ('high,default'); null
     *                           processes all of them.
     */
    public function __construct(?string $queue = null, ?queue_driver $driver = null)
    {
        $this->queues = self::parse_queues($queue);
        $this->driver = $driver ?? queue::driver();
    }

    /**
     * Splits the queue names: 'high, default,,low' → ['high', 'default', 'low']; empty → null (all).
     *
     * @return list<string>|null
     */
    public static function parse_queues(?string $queue): ?array
    {
        if ($queue === null) {
            return null;
        }

        $names = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $queue)),
            static fn (string $name): bool => $name !== ''
        )));

        return $names !== [] ? $names : null;
    }

    /**
     * Queues this worker processes, in order (null = all).
     *
     * @return list<string>|null
     */
    public function queues(): ?array
    {
        return $this->queues;
    }

    /**
     * Runs jobs until the queue is empty or the limit of jobs is reached.
     */
    public function run(): void
    {
        if (config('system.debug')) {
            log::info('Worker da fila iniciado.');
        }

        $processed = 0;

        while ($processed < $this->maxJobs) {
            $job = $this->next_job();

            if (!$job) {
                break;
            }

            $this->process($job);

            $processed++;
        }

        if (config('system.debug')) {
            log::info("Worker da fila finalizado: {$processed} job(s) processado(s).");
        }
    }

    /**
     * Keeps running jobs until it reaches a limit or is asked to stop.
     *
     * Options:
     *   sleep           seconds to wait when there is no job (default 3)
     *   max_time        exits after N seconds (0 = no limit)
     *   memory          exits when the process goes over N MB (default 128; 0 = no limit)
     *   max_jobs        exits after N jobs (0 = no limit)
     *   stop_when_empty exits when the queue is empty (handy in deploys and tests)
     *
     * In maintenance (php mucrm down), it does not take jobs: it sleeps and checks again.
     *
     * @param array{sleep?: int, max_time?: int, memory?: int, max_jobs?: int, stop_when_empty?: bool} $options
     * @return string Why it exited: stopped, max_time, memory, max_jobs, empty or restart.
     */
    public function work(array $options = []): string
    {
        $sleep         = max(0, (int) ($options['sleep'] ?? 3));
        $maxTime       = max(0, (int) ($options['max_time'] ?? 0));
        $memory        = max(0, (int) ($options['memory'] ?? 128));
        $maxJobs       = max(0, (int) ($options['max_jobs'] ?? 0));
        $stopWhenEmpty = (bool) ($options['stop_when_empty'] ?? false);

        $this->shouldQuit = false;
        $started          = $this->now();
        $startedAt        = microtime(true);
        $processed        = 0;
        $previousSignals  = $this->listen_for_signals();

        if (config('system.debug')) {
            log::info('Worker da fila de pé (jobs:work).');
        }

        try {
            while (true) {
                $reason = $this->stop_reason($started, $processed, $maxTime, $memory, $maxJobs);

                // Someone ran jobs:restart (or key:rotate) after this worker started: exit, so that
                // another one starts with the new code and config.
                if ($reason === null && self::restart_requested_after($startedAt)) {
                    $reason = 'restart';
                }

                if ($reason !== null) {
                    return $reason;
                }

                if (maintenance::active()) {
                    $this->pause(max(1, $sleep));

                    continue;
                }

                $job = $this->next_job();

                if ($job === null) {
                    if ($stopWhenEmpty) {
                        return 'empty';
                    }

                    $this->pause($sleep);

                    continue;
                }

                $this->process($job);
                $processed++;
            }
        } finally {
            $this->stop_listening($previousSignals);

            if (config('system.debug')) {
                log::info("Worker da fila parou: {$processed} job(s) processado(s).");
            }
        }
    }

    /**
     * Asks it to stop: the job in progress finishes and work() exits before the next one.
     * This is what SIGTERM calls.
     */
    public function stop(): void
    {
        $this->shouldQuit = true;
    }

    /** Has a stop already been requested? */
    public function stopping(): bool
    {
        return $this->shouldQuit;
    }

    /**
     * File where jobs:restart writes the time of the request. It is in storage/framework,
     * so with several servers the command must run on each one.
     */
    public static function restart_file(): string
    {
        return \MUCRM\engine\core\kernel::base_path('storage/framework/queue-restart');
    }

    /**
     * Asks the running workers (jobs:work) to exit after the current job.
     */
    public static function request_restart(): void
    {
        $file = self::restart_file();

        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0775, true) && !is_dir(dirname($file))) {
            throw new \RuntimeException('Não foi possível criar storage/framework.');
        }

        if (file_put_contents($file, sprintf('%.6F', microtime(true)), LOCK_EX) === false) {
            throw new \RuntimeException('Não foi possível gravar storage/framework/queue-restart.');
        }
    }

    /**
     * Was a restart requested after $since (microtime)?
     */
    public static function restart_requested_after(float $since): bool
    {
        $file = self::restart_file();

        if (!is_file($file)) {
            return false;
        }

        $requested = (float) trim((string) @file_get_contents($file));

        return $requested > $since;
    }

    /**
     * Takes the next job in order of priority: the second queue is only used
     * when the first has no job available.
     */
    protected function next_job(): ?object
    {
        if ($this->queues === null) {
            return $this->driver->reserve(null);
        }

        foreach ($this->queues as $queue) {
            $job = $this->driver->reserve($queue);

            if ($job !== null) {
                return $job;
            }
        }

        return null;
    }

    /**
     * Why work() must exit, or null to keep going.
     */
    private function stop_reason(float $started, int $processed, int $maxTime, int $memory, int $maxJobs): ?string
    {
        if ($this->shouldQuit) {
            return 'stopped';
        }

        if ($maxJobs > 0 && $processed >= $maxJobs) {
            return 'max_jobs';
        }

        if ($maxTime > 0 && $this->now() - $started >= $maxTime) {
            return 'max_time';
        }

        if ($memory > 0 && $this->memory_mb() >= $memory) {
            return 'memory';
        }

        return null;
    }

    /** Waits when there is no job (overridden in tests). */
    protected function pause(int $seconds): void
    {
        if ($seconds > 0) {
            // A signal wakes it up early; the loop then checks whether it was asked to stop.
            sleep($seconds);
        }
    }

    /** Current time in seconds (replaced in tests). */
    protected function now(): float
    {
        return microtime(true);
    }

    /** Memory in use by the process, in MB (overridden in tests). */
    protected function memory_mb(): float
    {
        return memory_get_usage(true) / 1048576;
    }

    /**
     * With pcntl, SIGTERM, SIGINT and SIGQUIT ask the worker to stop instead of killing the
     * process in the middle of a job. Returns how PHP was handling signals before, to put it
     * back later (null without pcntl).
     */
    private function listen_for_signals(): ?bool
    {
        if (!self::supports_signals()) {
            return null;
        }

        $previous = pcntl_async_signals(true);

        foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
            pcntl_signal($signal, function (): void {
                $this->stop();
            });
        }

        return $previous;
    }

    private function stop_listening(?bool $previous): void
    {
        if ($previous === null) {
            return;
        }

        foreach ([SIGTERM, SIGINT, SIGQUIT] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }

        pcntl_async_signals($previous);
    }

    /**
     * Whether PHP has pcntl with the stop signals (they don't exist on Windows).
     */
    public static function supports_signals(): bool
    {
        return function_exists('pcntl_signal')
            && function_exists('pcntl_async_signals')
            && defined('SIGTERM')
            && defined('SIGQUIT');
    }

    /**
     * Checks and runs one job, then removes it from the queue or handles its failure.
     */
    private function process(object $jobRow): void
    {
        $start  = microtime(true);
        $job    = null;
        $levels = connection::transaction_levels();
        $locale = translator::get_locale();

        $this->start_clean($jobRow);

        // Name for the metrics. It only receives the class after the check: a job with changed
        // data must not create a metric with an invented name.
        $metricStart  = hrtime(true);
        $metricJob    = 'invalido';
        $metricStatus = 'error';

        try {
            $payload   = $this->verified_payload($jobRow);
            $jobClass  = $payload['job'];
            $metricJob = $jobClass;

            $job        = new $jobClass(is_array($payload['data'] ?? null) ? $payload['data'] : []);
            $job->queue = (string) ($jobRow->queue ?? $job->queue);
            queue::apply_options($job, $payload['options'] ?? null);

            $this->refuse_too_many_attempts($jobRow, $job);
            $this->hold_reservation($jobRow, $job);

            if (config('system.debug')) {
                log::info("Processando job {$jobClass}.");
            }

            tracer::continue_from(is_string($payload['traceparent'] ?? null) ? $payload['traceparent'] : null);

            $jobSpan = tracer::start('queue.job', [
                'messaging.system'        => 'mucrm.queue',
                'messaging.destination'   => (string) ($jobRow->queue ?? 'default'),
                'code.function'           => $jobClass,
                'messaging.message_id'    => (string) ($jobRow->id ?? ''),
            ]);

            try {
                $this->handle_with_timeout($job);

                if (connection::rollback_to_levels($levels)) {
                    throw new \RuntimeException("O job {$jobClass} terminou com uma transação aberta (faltou o commit); ela foi desfeita.");
                }

                // The job has already succeeded: an error from here on is not a failure of the job
                // and must not make it run again.
                $this->finish($jobRow, $payload);

                $metricStatus = 'ok';

                tracer::end($jobSpan);
            } catch (Throwable $jobError) {
                if ($jobSpan !== null) {
                    $jobSpan->error = true;
                    tracer::end($jobSpan, ['exception.message' => $jobError->getMessage()]);
                }

                throw $jobError;
            }

            $time = round(
                microtime(true) - $start,
                2
            );

            if (config('system.debug')) {
                log::info("Job {$jobClass} processado com sucesso em {$time}s.");
            }
        } catch (Throwable $e) {
            // Must come before release() and fail(): inside a transaction left open, the rollback would undo them.
            connection::rollback_to_levels($levels);
            $this->drop_lost_connections($e);

            log::error('Job da fila falhou: ' . $e->getMessage(), [
                'job_id' => $jobRow->id ?? null,
                'file'   => $e->getFile(),
                'line'   => $e->getLine(),
            ]);

            $this->handle_failure(
                $jobRow,
                $e,
                $job instanceof job ? $job : null
            );
        } finally {
            $this->record_job_metrics((string) ($jobRow->queue ?? 'default'), $metricJob, $metricStatus, $metricStart);

            tracer::forget_remote();
            translator::set_locale($locale);
            request_context::end();
        }
    }

    /**
     * Clears what the previous job left in memory, since the worker runs for hours in one process.
     */
    private function start_clean(object $jobRow): void
    {
        $payload    = json_decode((string) ($jobRow->payload ?? ''), true);
        $request_id = is_array($payload) ? ($payload['request_id'] ?? null) : null;

        request_context::start(is_string($request_id) && $request_id !== '' ? $request_id : null);
        translator::boot_from_config();
        model::flush_model_cache();
        auth::flush_cache();
        connection::forget_writes();
    }

    /**
     * The job's data, after checking its class and its HMAC signature.
     *
     * @return array<string, mixed>
     * @throws \Exception When something does not match.
     */
    private function verified_payload(object $jobRow): array
    {
        $payload = json_decode((string) $jobRow->payload, true);

        if (!$payload || !is_array($payload)) {
            throw new \Exception('Payload inválido');
        }

        $jobClass = $payload['job'] ?? null;
        $mac      = $payload['mac'] ?? null;

        if (!is_string($jobClass) || $jobClass === '') {
            throw new \Exception('Classe do job ausente');
        }

        // Only these are accepted: jobs of the app (Jobs\, shared\jobs and modules) and a
        // few of the framework, by exact name.
        $allowed = str_starts_with($jobClass, 'MUCRM\\Jobs\\')
            || str_starts_with($jobClass, 'MUCRM\\shared\\jobs\\')
            || str_starts_with($jobClass, 'MUCRM\\modules\\')
            || in_array($jobClass, self::ENGINE_JOBS, true);

        if (!$allowed) {
            throw new \Exception("Classe de job não permitida: {$jobClass}");
        }

        if (!is_string($mac) || $mac === '') {
            throw new \Exception('Assinatura HMAC ausente no payload');
        }

        // Checks with the current app_key and the previous ones (key:rotate).
        if (!queue::verify_payload($payload, $mac)) {
            throw new \Exception('Assinatura HMAC inválida — possível adulteração da fila');
        }

        if (!class_exists($jobClass)) {
            throw new \Exception("Classe de job não encontrada: {$jobClass}");
        }

        if (!is_subclass_of($jobClass, job::class)) {
            throw new \Exception("A classe {$jobClass} deve estender " . job::class);
        }

        return $payload;
    }

    /**
     * A job that kills the process (out of memory, exit) never reaches handle_failure(). So the
     * tries are also counted here; without this, the job would come back forever.
     */
    private function refuse_too_many_attempts(object $jobRow, job $job): void
    {
        $previous = (int) ($jobRow->attempts ?? 1) - 1;

        if ($previous >= max(1, $job->tries)) {
            throw new \RuntimeException(
                'O job ' . get_class($job) . " já usou as {$job->tries} tentativa(s) e a última não terminou: o processo caiu ou passou do tempo da reserva."
            );
        }
    }

    /**
     * When a job may take longer than system.queue.retry_after, holds it for as long as it may
     * run. Without this, another worker would take it before it finished.
     */
    private function hold_reservation(object $jobRow, job $job): void
    {
        $seconds = $job->timeout > 0
            ? $job->timeout + self::RESERVATION_MARGIN
            : self::RESERVATION_WITHOUT_LIMIT;

        if ($seconds > queue::retry_after() && $this->driver instanceof extends_reservation) {
            $this->driver->extend($jobRow, $seconds);
        }
    }

    /**
     * The job succeeded: queues the next one in the chain, takes this one off the queue and
     * counts it on the batch.
     *
     * The next one is queued first. If the process dies between the two steps, this job runs again;
     * in the other order, the rest of the chain would be lost.
     *
     * @param array<string, mixed> $payload
     */
    private function finish(object $jobRow, array $payload): void
    {
        try {
            $this->release_next_in_chain($payload);
        } catch (Throwable $e) {
            $this->keep_rest_of_chain($jobRow, $payload, $e);
            $this->record_on_batch($payload, true);

            return;
        }

        try {
            $this->driver->delete($jobRow);
        } catch (Throwable $e) {
            log::error('O job terminou, mas não saiu da fila, e vai rodar de novo quando a reserva vencer: ' . $e->getMessage(), [
                'job_id' => $jobRow->id ?? null,
            ]);
        }

        $this->record_on_batch($payload, true);
    }

    /**
     * Used when the next job of the chain could not be queued. It goes to the failed jobs in place of
     * the one that has just finished, so jobs:retry continues the chain from there.
     *
     * @param array<string, mixed> $payload
     */
    private function keep_rest_of_chain(object $jobRow, array $payload, Throwable $error): void
    {
        log::error('Cadeia interrompida: o próximo job não entrou na fila: ' . $error->getMessage(), [
            'job_id' => $jobRow->id ?? null,
        ]);

        $row = clone $jobRow;

        try {
            $next         = self::next_in_chain($payload);
            $row->payload = json_encode(queue::serialize_job($next), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $row->queue   = $jobRow->queue ?? 'default';
        } catch (Throwable) {
            // The class of the next job no longer exists: keep the data of this one, which has the chain.
        }

        $this->driver->fail($row, (string) $error);
    }

    /** If the database or Redis connection was lost during the job, closes it: the next job opens a new one. */
    private function drop_lost_connections(Throwable $e): void
    {
        if (!connection::lost_connection($e)) {
            return;
        }

        foreach (array_keys(connection::transaction_levels()) as $name) {
            connection::forget($name);
        }
    }
    /**
     * Records the metrics queue_jobs_total{queue, job, status} and queue_job_duration_ms{queue, job}.
     * They are saved after every job, because the worker runs for hours.
     */
    private function record_job_metrics(string $queue, string $job, string $status, int|float $start): void
    {
        if (!metrics::enabled()) {
            return;
        }

        try {
            $labels = ['queue' => $queue !== '' ? $queue : 'default', 'job' => $job];

            metrics::increment('queue_jobs_total', $labels + ['status' => $status]);
            metrics::timing('queue_job_duration_ms', (hrtime(true) - $start) / 1_000_000, $labels);
            metrics::flush();
        } catch (Throwable $e) {
            log::warning('Métricas do job não gravadas: ' . $e->getMessage());
        }
    }

    /**
     * Queues the next job of the chain and counts the success on the batch.
     *
     * @param array<string, mixed> $payload
     */
    private function after_success(array $payload): void
    {
        $this->release_next_in_chain($payload);
        $this->record_on_batch($payload, true);
    }

    /**
     * Queues the next job of the chain, if there is one. Only called when the current job succeeded.
     *
     * @param array<string, mixed> $payload
     * @throws \RuntimeException When it does not get on the queue.
     */
    private function release_next_in_chain(array $payload): void
    {
        $job = self::next_in_chain($payload);

        if ($job === null) {
            return;
        }

        // push() returns false for a $unique job when an equal one is already waiting: that is fine.
        if (!queue::push($job) && !$job->unique) {
            throw new \RuntimeException('O driver da fila recusou o job ' . get_class($job) . '.');
        }
    }

    /**
     * Creates the next job of the chain, with the rest of the chain inside it; null at the end.
     *
     * @param array<string, mixed> $payload
     */
    private static function next_in_chain(array $payload): ?job
    {
        $chain = $payload['chain'] ?? null;

        if (!is_array($chain) || $chain === []) {
            return null;
        }

        $next = array_shift($chain);
        $job  = queue::unpack_job(is_array($next) ? $next : []);

        $job->chain = $chain !== [] ? array_values($chain) : null;

        return $job;
    }

    /**
     * After a failure for good, counts it on the batch. The next jobs of the chain are not queued.
     *
     * @param array<string, mixed>|null $payload
     */
    private function after_final_failure(?array $payload): void
    {
        if ($payload !== null) {
            $this->record_on_batch($payload, false);
        }
    }

    /**
     * Counts the job on its batch. The count is kept in the cache: if the cache is down, the job
     * is still done and only the count is wrong.
     *
     * @param array<string, mixed> $payload
     */
    private function record_on_batch(array $payload, bool $succeeded): void
    {
        $batchId = $payload['batch_id'] ?? null;

        if (!is_string($batchId) || $batchId === '') {
            return;
        }

        try {
            $succeeded ? batch::record_finished($batchId) : batch::record_failed($batchId);
        } catch (Throwable $e) {
            log::error("O lote {$batchId} não contou um job: " . $e->getMessage());
        }
    }
    /**
     * Schedules another try or, once the tries are used up (the job's $tries), moves
     * the job to a permanent failure and calls job::failed().
     *
     * @param object    $jobRow    The job row.
     * @param Throwable $exception The error that caused the failure.
     * @param job|null  $job       The job instance; null when the failure happened before
     *                             it was created (bad payload or signature), in which case
     *                             the defaults apply.
     */
    private function handle_failure(
        object $jobRow,
        Throwable $exception,
        ?job $job = null
    ): void {
        $attempt  = (int) $jobRow->attempts;
        $maxTries = max(1, $job?->tries ?? 3);

        if ($attempt < $maxTries) {
            $delay = $this->retry_delay($job, $attempt);

            log::warning("Job {$jobRow->id} falhou (tentativa {$attempt}/{$maxTries}); nova tentativa em {$delay}s.");

            $this->driver->release($jobRow, $delay, (string) $exception);

            return;
        }

        if ($this->driver->fail($jobRow, (string) $exception)) {
            // Failed for good: report it (log with stack trace and report_to). Repeated errors are reported only once in a while.
            exception_reporter::report($exception, [
                'job_id' => $jobRow->id ?? null,
                'queue'  => (string) ($jobRow->queue ?? 'default'),
                'job'    => $job !== null ? get_class($job) : null,
            ]);

            $this->notify_failed($job, $exception);

            $payload = json_decode((string) ($jobRow->payload ?? ''), true);
            $this->after_final_failure(is_array($payload) ? $payload : null);
        }
    }

    /**
     * Runs the job's handle(). With pcntl, it throws after $timeout seconds
     * (0 = no limit). A call that waits for something outside PHP, like a long database
     * query, is only interrupted when it returns.
     */
    private function handle_with_timeout(job $job): void
    {
        $timeout = $job->timeout;

        if ($timeout <= 0 || !self::supports_timeout()) {
            $job->handle();

            return;
        }

        $asyncSignals = pcntl_async_signals(true);

        pcntl_signal(SIGALRM, static function () use ($job, $timeout): void {
            throw new \RuntimeException(
                'O job ' . get_class($job) . " excedeu o tempo limite de {$timeout}s."
            );
        });

        pcntl_alarm($timeout);

        try {
            $job->handle();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($asyncSignals);
        }
    }

    /**
     * Whether PHP has the pcntl signal functions (they don't exist on Windows).
     */
    private static function supports_timeout(): bool
    {
        return function_exists('pcntl_alarm')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_async_signals')
            && defined('SIGALRM');
    }

    /**
     * Seconds to wait before the next try: the $backoff item for the attempt that
     * failed (the last item is used for all the others). Default: [10, 30, 120].
     */
    private function retry_delay(?job $job, int $attempt): int
    {
        $backoff = array_values(array_filter(
            (array) ($job?->backoff ?? []),
            static fn ($seconds): bool => is_numeric($seconds)
        ));

        if ($backoff === []) {
            $backoff = [10, 30, 120];
        }

        return max(0, (int) ($backoff[$attempt - 1] ?? $backoff[count($backoff) - 1]));
    }

    /**
     * Calls job::failed(). If that method also throws an error, it goes to the log and
     * the worker keeps running.
     */
    private function notify_failed(?job $job, Throwable $exception): void
    {
        if ($job === null) {
            return;
        }

        try {
            $job->failed($exception);
        } catch (Throwable $e) {
            log::error('Erro em failed() do job ' . get_class($job) . ': ' . $e->getMessage());
        }
    }
}
