<?php

namespace MUCRM\engine\queue;

use MUCRM\engine\support\log;
use MUCRM\engine\support\request_context;
use MUCRM\engine\support\translator;
use Throwable;

/**
 * Processa os jobs da fila (php mucrm jobs:run): até 100 por execução, verificando a
 * assinatura HMAC e a classe de cada job.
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
    /**
     * Máximo de jobs por execução.
     */
    private int $maxJobs = 100;

    /**
     * Fila a processar (null = todas).
     */
    private ?string $queue = null;

    private queue_driver $driver;

    /**
     * @param string|null $queue Fila a processar (coluna queue); null processa todas.
     */
    public function __construct(?string $queue = null, ?queue_driver $driver = null)
    {
        $this->queue  = $queue;
        $this->driver = $driver ?? queue::driver();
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
            $job = $this->driver->reserve($this->queue);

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

            // Allowlist: jobs da aplicação (legado Jobs\ + shared\jobs + modules)
            $allowed = str_starts_with($jobClass, 'MUCRM\\Jobs\\')
                || str_starts_with($jobClass, 'MUCRM\\shared\\jobs\\')
                || str_starts_with($jobClass, 'MUCRM\\modules\\');

            if (!$allowed) {
                throw new \Exception("Classe de job não permitida: {$jobClass}");
            }

            if (!is_string($mac) || $mac === '') {
                throw new \Exception('Assinatura HMAC ausente no payload');
            }

            $expectedMac = queue::sign_payload($payload);

            if (!hash_equals($expectedMac, $mac)) {
                throw new \Exception('Assinatura HMAC inválida — possível adulteração da fila');
            }

            if (!class_exists($jobClass)) {
                throw new \Exception("Classe de job não encontrada: {$jobClass}");
            }

            if (!is_subclass_of($jobClass, job::class)) {
                throw new \Exception("A classe {$jobClass} deve estender " . job::class);
            }

            $job = new $jobClass(is_array($data) ? $data : []);

            if (!method_exists($job, 'handle')) {
                throw new \Exception('Método handle inexistente');
            }

            if (config('system.debug')) {
                log::info("Processando job {$jobClass}.");
            }

            $this->handle_with_timeout($job);

            $this->driver->delete($jobRow);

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
            request_context::end();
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
            $this->notify_failed($job, $exception);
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
