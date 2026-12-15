<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\foundation\maintenance;
use MUCRM\engine\support\exception_reporter;
use MUCRM\engine\support\log;
use MUCRM\engine\support\request_context;
use MUCRM\engine\support\translator;
use MUCRM\engine\telemetry\metrics;
use MUCRM\engine\telemetry\tracer;
use Throwable;

/**
 * Processes queue jobs, checking the HMAC signature and the class of each job.
 *
 * Two modes:
 *   run()   php mucrm jobs:run: up to 100 jobs, then exits when the queue is empty (cron every minute).
 *   work()  php mucrm jobs:work: stays up, sleeping when there is no job (supervisor,
 *           systemd, Kubernetes). It exits on its own at --max-time, --memory or --max-jobs so
 *           the supervisor can start a fresh process; on SIGTERM it finishes the current job first.
 *
 * Priority: with 'high,default,low', the high queue empties before default is looked at,
 * and so on; after each job the order starts over from the first.
 *
 * A job that fails goes back on the queue according to the job's $backoff and, once $tries
 * is used up, becomes a permanent failure and failed() is called. With the defaults (3 tries,
 * [10, 30, 120]), it waits 10s, then 30s, and fails on the third. A job reserved for more
 * than 90 seconds is treated as abandoned and can be picked up again.
 *
 * With the pcntl extension (Linux/macOS), a job that runs past $timeout seconds is
 * interrupted and counts as a failure. Without pcntl (e.g. Windows) there is no time limit.
 */
class worker
{
    /** Engine jobs the worker accepts (outside the app namespaces). */
    private const ENGINE_JOBS = [
        \MUCRM\engine\mail\send_mail_job::class,
        \MUCRM\engine\notification\send_notification_job::class,
        \MUCRM\engine\console\run_command_job::class,
    ];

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
     * Stop request (SIGTERM, SIGINT, SIGQUIT or stop()): the current job finishes and
     * work() exits before taking the next one.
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
     * 'high, default,,low' → ['high', 'default', 'low']; empty → null (all).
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
     * Processes jobs until the queue is empty or the per-run limit is hit.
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
     * Keeps processing jobs until a limit or a stop request.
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

                // php mucrm jobs:restart (or key:rotate) after this worker came up: exit
                // so the supervisor starts another one, with the new code and config.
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

    /** Whether a stop has already been requested. */
    public function stopping(): bool
    {
        return $this->shouldQuit;
    }

    /**
     * Restart-request file (php mucrm jobs:restart): stores the moment of the
     * request. It lives in storage/framework; with several servers, run it on each one.
     */
    public static function restart_file(): string
    {
        return \MUCRM\engine\core\kernel::base_path('storage/framework/queue-restart');
    }

    /**
     * Asks the workers that are up (jobs:work) to exit after the current job.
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
     * Next job by queue priority: it only moves to the second queue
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
     * Reason to leave work(), or null to keep going.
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
            // A signal interrupts sleep; the loop checks the stop request right after.
            sleep($seconds);
        }
    }

    /** The worker's clock (overridden in tests). */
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
     * With pcntl, SIGTERM/SIGINT/SIGQUIT become a stop request instead of killing
     * the process in the middle of a job. Returns the previous async-signal state
     * (null without pcntl).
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
     * Runs one job.
     */
    private function process(object $jobRow): void
    {
        $start = microtime(true);
        $job   = null;

        $payload_preview = json_decode((string) ($jobRow->payload ?? ''), true);
        $request_id      = is_array($payload_preview) ? ($payload_preview['request_id'] ?? null) : null;

        if (is_string($request_id) && $request_id !== '') {
            request_context::start($request_id);
            translator::boot_from_config();
        }

        // Job metrics: the name is included only after it is validated (a tampered
        // payload must not create a new series from a made-up value).
        $metricStart  = hrtime(true);
        $metricJob    = 'invalido';
        $metricStatus = 'error';

        try {
            $payload = json_decode(
                $jobRow->payload,
                true
            );

            if (!$payload || !is_array($payload)) {
                throw new \Exception('Payload inválido');
            }

            $jobClass = $payload['job'] ?? null;
            $data     = $payload['data'] ?? [];
            $mac      = $payload['mac'] ?? null;

            if (!is_string($jobClass) || $jobClass === '') {
                throw new \Exception('Classe do job ausente');
            }

            // Allowlist: application jobs (legacy Jobs\ + shared\jobs + modules) and the
            // few engine jobs, by exact name.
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

            // Checks against the current app_key and the previous ones (key:rotate).
            if (!queue::verify_payload($payload, $mac)) {
                throw new \Exception('Assinatura HMAC inválida — possível adulteração da fila');
            }

            if (!class_exists($jobClass)) {
                throw new \Exception("Classe de job não encontrada: {$jobClass}");
            }

            if (!is_subclass_of($jobClass, job::class)) {
                throw new \Exception("A classe {$jobClass} deve estender " . job::class);
            }

            $metricJob = $jobClass;

            $job = new $jobClass(is_array($data) ? $data : []);

            if (!method_exists($job, 'handle')) {
                throw new \Exception('Método handle inexistente');
            }

            if (config('system.debug')) {
                log::info("Processando job {$jobClass}.");
            }

            $jobSpan = tracer::start('queue.job', [
                'messaging.system'        => 'mucrm.queue',
                'messaging.destination'   => (string) ($jobRow->queue ?? 'default'),
                'code.function'           => $jobClass,
                'messaging.message_id'    => (string) ($jobRow->id ?? ''),
            ]);

            try {
                $this->handle_with_timeout($job);

                $this->driver->delete($jobRow);

                $this->after_success($payload);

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

            request_context::end();
        }
    }

    /**
     * queue_jobs_total{queue, job, status} and queue_job_duration_ms{queue, job}, written
     * to the store after every job (the worker runs for hours: we can't wait until the end).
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
     * Releases the next job in the chain and records success on the batch.
     *
     * @param array<string, mixed> $payload
     */
    private function after_success(array $payload): void
    {
        $this->release_next_in_chain($payload);

        $batchId = $payload['batch_id'] ?? null;

        if (is_string($batchId) && $batchId !== '') {
            batch::record_finished($batchId);
        }
    }

    /**
     * Queues the next job in the chain (if there is one). A failure in the middle never gets here.
     *
     * @param array<string, mixed> $payload
     */
    private function release_next_in_chain(array $payload): void
    {
        $chain = $payload['chain'] ?? null;

        if (!is_array($chain) || $chain === []) {
            return;
        }

        $next = array_shift($chain);

        if (!is_array($next)) {
            return;
        }

        $class = $next['job'] ?? null;
        $data  = $next['data'] ?? [];

        if (!is_string($class) || $class === '' || !class_exists($class)) {
            log::error("Cadeia: classe do próximo job inválida: {$class}");

            return;
        }

        if (!is_subclass_of($class, job::class)) {
            log::error("Cadeia: {$class} não estende " . job::class);

            return;
        }

        /** @var job $job */
        $job = new $class(is_array($data) ? $data : []);
        $job->chain = $chain !== [] ? array_values($chain) : null;

        queue::push($job);
    }

    /**
     * On a permanent failure: records it on the batch. The chain stops (later jobs are not released).
     *
     * @param array<string, mixed>|null $payload
     */
    private function after_final_failure(?array $payload): void
    {
        if ($payload === null) {
            return;
        }

        $batchId = $payload['batch_id'] ?? null;

        if (is_string($batchId) && $batchId !== '') {
            batch::record_failed($batchId);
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
            // Permanent failure: report it (log with stack trace and report_to), once per window.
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
     * (0 turns the limit off). Blocking calls, like a long database query,
     * are only interrupted when they return.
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
     * Seconds until the next try: the $backoff item for the attempt that
     * failed (the last item applies to the ones after it). Default: [10, 30, 120].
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
     * Calls job::failed(). An error in that method itself is logged without
     * stopping the worker.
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
