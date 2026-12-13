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
 * Processa os jobs da fila, verificando a assinatura HMAC e a classe de cada job.
 *
 * Dois modos:
 *   run()   php mucrm jobs:run: até 100 jobs e sai quando a fila esvazia (cron a cada minuto).
 *   work()  php mucrm jobs:work: fica de pé, dormindo quando não há job (supervisor,
 *           systemd, Kubernetes). Sai sozinho em --max-time, --memory ou --max-jobs para
 *           o supervisor subir um processo novo; no SIGTERM termina o job atual antes.
 *
 * Prioridade: com 'high,default,low', a fila high esvazia antes de a default ser olhada,
 * e assim por diante; a cada job a ordem recomeça da primeira.
 *
 * Um job que falha volta para a fila conforme $backoff do job e, esgotado $tries, vai
 * para falha definitiva e tem failed() chamado. Com os padrões (3 tentativas,
 * [10, 30, 120]), espera 10 s, depois 30 s, e falha na terceira. Um job reservado há
 * mais de 90 segundos é considerado abandonado e pode ser pego de novo.
 *
 * Com a extensão pcntl (Linux/macOS), um job que passa de $timeout segundos é
 * interrompido e conta como falha. Sem pcntl (ex.: Windows) não há limite de tempo.
 */
class worker
{
    /** Jobs do motor que o worker aceita (fora dos namespaces do app). */
    private const ENGINE_JOBS = [
        \MUCRM\engine\mail\send_mail_job::class,
        \MUCRM\engine\notification\send_notification_job::class,
        \MUCRM\engine\console\run_command_job::class,
    ];

    /**
     * Máximo de jobs por execução de run().
     */
    private int $maxJobs = 100;

    /**
     * Filas em ordem de prioridade (null = todas, sem ordem).
     *
     * @var list<string>|null
     */
    private ?array $queues = null;

    private queue_driver $driver;

    /**
     * Pedido de parada (SIGTERM, SIGINT, SIGQUIT ou stop()): o job atual termina e o
     * work() sai antes de pegar o próximo.
     */
    private bool $shouldQuit = false;

    /**
     * @param string|null $queue Fila a processar (coluna queue), ou várias em ordem de
     *                           prioridade separadas por vírgula ('high,default'); null
     *                           processa todas.
     */
    public function __construct(?string $queue = null, ?queue_driver $driver = null)
    {
        $this->queues = self::parse_queues($queue);
        $this->driver = $driver ?? queue::driver();
    }

    /**
     * 'high, default,,low' → ['high', 'default', 'low']; vazio → null (todas).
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
     * Filas que este worker processa, em ordem (null = todas).
     *
     * @return list<string>|null
     */
    public function queues(): ?array
    {
        return $this->queues;
    }

    /**
     * Processa jobs até a fila esvaziar ou atingir o limite por execução.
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
     * Fica processando jobs até um limite ou um pedido de parada.
     *
     * Opções:
     *   sleep           segundos de espera quando não há job (padrão 3)
     *   max_time        sai depois de N segundos (0 = sem limite)
     *   memory          sai quando o processo passa de N MB (padrão 128; 0 = sem limite)
     *   max_jobs        sai depois de N jobs (0 = sem limite)
     *   stop_when_empty sai quando a fila esvaziar (útil em deploy e testes)
     *
     * Em manutenção (php mucrm down), não pega jobs: dorme e confere de novo.
     *
     * @param array{sleep?: int, max_time?: int, memory?: int, max_jobs?: int, stop_when_empty?: bool} $options
     * @return string Motivo da saída: stopped, max_time, memory, max_jobs, empty ou restart.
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

                // php mucrm jobs:restart (ou key:rotate) depois que este worker subiu: sai
                // para o supervisor subir outro, com o código e a configuração novos.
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
     * Pede a parada: o job em execução termina e work() sai antes do próximo.
     * É o que o SIGTERM chama.
     */
    public function stop(): void
    {
        $this->shouldQuit = true;
    }

    /** Se já houve pedido de parada. */
    public function stopping(): bool
    {
        return $this->shouldQuit;
    }

    /**
     * Arquivo do pedido de reinício (php mucrm jobs:restart): guarda o instante do
     * pedido. Fica em storage/framework; com vários servidores, rode em cada um.
     */
    public static function restart_file(): string
    {
        return \MUCRM\engine\core\kernel::base_path('storage/framework/queue-restart');
    }

    /**
     * Pede que os workers de pé (jobs:work) saiam depois do job atual.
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
     * Houve pedido de reinício depois de $since (microtime)?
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
     * Próximo job pela ordem de prioridade das filas: só passa para a segunda
     * quando a primeira não tem job disponível.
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
     * Motivo para sair do work(), ou null para continuar.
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

    /** Espera quando não há job (sobrescrito nos testes). */
    protected function pause(int $seconds): void
    {
        if ($seconds > 0) {
            // Um sinal interrompe o sleep; o laço confere o pedido de parada logo em seguida.
            sleep($seconds);
        }
    }

    /** Relógio do worker (sobrescrito nos testes). */
    protected function now(): float
    {
        return microtime(true);
    }

    /** Memória em uso pelo processo, em MB (sobrescrito nos testes). */
    protected function memory_mb(): float
    {
        return memory_get_usage(true) / 1048576;
    }

    /**
     * Com pcntl, SIGTERM/SIGINT/SIGQUIT viram pedido de parada em vez de matar o
     * processo no meio do job. Devolve o estado anterior dos sinais assíncronos
     * (null sem pcntl).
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
     * Indica se o PHP tem pcntl com os sinais de parada (não existem no Windows).
     */
    public static function supports_signals(): bool
    {
        return function_exists('pcntl_signal')
            && function_exists('pcntl_async_signals')
            && defined('SIGTERM')
            && defined('SIGQUIT');
    }

    /**
     * Executa job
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

        // Métricas do job: o nome só entra depois de validado (payload adulterado não
        // cria uma série nova por valor inventado).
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

            // Allowlist: jobs da aplicação (legado Jobs\ + shared\jobs + modules) e os
            // poucos jobs do motor, pelo nome exato.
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

            // Confere com a app_key atual e com as anteriores (key:rotate).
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
     * queue_jobs_total{queue, job, status} e queue_job_duration_ms{queue, job}, gravados
     * no store a cada job (o worker roda por horas: não dá para esperar o fim).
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
     * Libera o próximo da cadeia e registra sucesso no lote.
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
     * Enfileira o próximo job da cadeia (se houver). Falha no meio não chega aqui.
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
     * Em falha definitiva: registra no lote. A cadeia para (próximos não são liberados).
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
     * Agenda uma nova tentativa ou, esgotadas as tentativas ($tries do job), move o job
     * para falha definitiva e chama job::failed().
     *
     * @param object    $jobRow    Linha do job.
     * @param Throwable $exception Erro que causou a falha.
     * @param job|null  $job       Instância do job; null quando a falha ocorreu antes de
     *                             criá-la (payload ou assinatura inválidos), caso em que
     *                             valem os padrões.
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
            // Falha definitiva: relata (log com stack trace e report_to), uma vez por janela.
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
     * Executa handle() do job. Com pcntl, lança uma exceção após $timeout segundos
     * (0 desativa o limite). Chamadas bloqueantes, como uma consulta longa no banco,
     * só são interrompidas quando retornam.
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
     * Indica se o PHP tem as funções de sinal da extensão pcntl (não existem no Windows).
     */
    private static function supports_timeout(): bool
    {
        return function_exists('pcntl_alarm')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_async_signals')
            && defined('SIGALRM');
    }

    /**
     * Segundos até a próxima tentativa: o item de $backoff correspondente à tentativa
     * que falhou (o último item vale para as seguintes). Padrão: [10, 30, 120].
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
     * Chama job::failed(). Um erro no próprio método é registrado no log sem
     * interromper o worker.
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
