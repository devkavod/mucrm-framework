<?php

namespace MUCRM\Tests\queue;

use InvalidArgumentException;
use MUCRM\engine\console\jobs_run_command;
use MUCRM\engine\console\jobs_work_command;
use MUCRM\engine\console\output;
use MUCRM\engine\core\config;
use MUCRM\engine\foundation\maintenance;
use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\queue_driver;
use MUCRM\engine\queue\worker;
use MUCRM\engine\support\exception_reporter;
use MUCRM\engine\support\log;
use MUCRM\engine\testing\http_fake;
use MUCRM\shared\jobs\worker_fixture\recorded_job;
use MUCRM\shared\jobs\worker_fixture\worker_probe;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/worker_jobs.php';

/**
 * jobs:work: worker que fica de pé. Prioridade entre filas, espera quando a fila está
 * vazia, limites (--max-time, --memory, --max-jobs), parada que espera o job atual
 * e manutenção. O relógio, a memória e a espera são simulados (testing_worker).
 */
class worker_daemon_test extends TestCase
{
    private priority_queue_driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        if (!config('system.app_key')) {
            config::set('system.app_key', 'test-key-worker-daemon');
        }

        worker_probe::reset();

        $this->driver = new priority_queue_driver();
        queue::set_driver($this->driver);
    }

    protected function tearDown(): void
    {
        queue::set_driver(null);
        worker_probe::reset();
        maintenance::disable();

        parent::tearDown();
    }

    private function push(string $name, string $queue = 'default', array $data = []): void
    {
        $job        = new recorded_job(['name' => $name] + $data);
        $job->queue = $queue;

        queue::push($job);
    }

    private function worker(?string $queue = null): testing_worker
    {
        $worker = new testing_worker($queue, $this->driver);

        worker_probe::$worker = $worker;

        return $worker;
    }

    // ─── Filas e prioridade ──────────────────────────────────────────────────

    public function test_parse_queues(): void
    {
        $this->assertSame(['high', 'default', 'low'], worker::parse_queues(' high, default,,low '));
        $this->assertSame(['high', 'default'], worker::parse_queues('high,default,high'));
        $this->assertSame(['email'], worker::parse_queues('email'));
        $this->assertNull(worker::parse_queues(''));
        $this->assertNull(worker::parse_queues(' , '));
        $this->assertNull(worker::parse_queues(null));
    }

    public function test_high_queue_empties_before_default_and_low(): void
    {
        // Enfileirados fora de ordem: o worker segue a prioridade, não a ordem de chegada.
        $this->push('low-1', 'low');
        $this->push('default-1', 'default');
        $this->push('high-1', 'high');
        $this->push('default-2', 'default');
        $this->push('high-2', 'high');

        $reason = $this->worker('high,default,low')->work(['stop_when_empty' => true]);

        $this->assertSame('empty', $reason);
        $this->assertSame(['high-1', 'high-2', 'default-1', 'default-2', 'low-1'], worker_probe::$ran);
    }

    public function test_priority_restarts_from_the_first_queue_after_each_job(): void
    {
        // default-1 enfileira um job high: ele roda antes de default-2.
        $this->push('default-1', 'default', ['dispatch' => ['high-novo', 'high']]);
        $this->push('default-2', 'default');

        $this->worker('high,default')->work(['stop_when_empty' => true]);

        $this->assertSame(['default-1', 'high-novo', 'default-2'], worker_probe::$ran);
    }

    public function test_queues_not_listed_are_ignored(): void
    {
        $this->push('email-1', 'email');
        $this->push('high-1', 'high');

        $this->worker('high')->work(['stop_when_empty' => true]);

        $this->assertSame(['high-1'], worker_probe::$ran);
        $this->assertSame(1, $this->driver->pending('email'));
    }

    public function test_without_queue_processes_all(): void
    {
        $this->push('a', 'email');
        $this->push('b', 'high');

        $this->worker()->work(['stop_when_empty' => true]);

        $this->assertSame(['a', 'b'], worker_probe::$ran);
    }

    public function test_run_also_follows_priority(): void
    {
        $this->push('default-1', 'default');
        $this->push('high-1', 'high');

        $this->worker('high,default')->run();

        $this->assertSame(['high-1', 'default-1'], worker_probe::$ran);
    }

    // ─── Fica de pé ──────────────────────────────────────────────────────────

    public function test_sleeps_when_empty_and_picks_up_jobs_that_arrive(): void
    {
        $worker = $this->worker();

        // Na 2ª espera chega um job; na 4ª, pede parada.
        $worker->onPause = function (int $pauses): void {
            if ($pauses === 2) {
                $this->push('chegou-depois');
            }

            if ($pauses === 4) {
                worker_probe::$worker->stop();
            }
        };

        $reason = $worker->work(['sleep' => 3]);

        $this->assertSame('stopped', $reason);
        $this->assertSame([3, 3, 3, 3], $worker->pauses);
        $this->assertSame(['chegou-depois'], worker_probe::$ran);
    }

    public function test_sleep_zero_does_not_wait(): void
    {
        $worker          = $this->worker();
        $worker->onPause = static function (int $pauses): void {
            if ($pauses === 3) {
                worker_probe::$worker->stop();
            }
        };

        $worker->work(['sleep' => 0]);

        $this->assertSame([0, 0, 0], $worker->pauses);
    }

    public function test_stop_waits_for_current_job(): void
    {
        // O primeiro job pede parada no meio (como um SIGTERM): ele termina, o segundo fica na fila.
        $this->push('primeiro', 'default', ['stop' => true]);
        $this->push('segundo');

        $reason = $this->worker()->work();

        $this->assertSame('stopped', $reason);
        $this->assertSame(['primeiro'], worker_probe::$finished);
        $this->assertSame(1, $this->driver->deleted);
        $this->assertSame(1, $this->driver->pending('default'));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function test_sigterm_finishes_current_job_before_leaving(): void
    {
        $this->push('com-sigterm', 'default', ['sigterm' => true]);
        $this->push('depois');

        $worker = $this->worker();
        $reason = $worker->work();

        // O processo do PHPUnit continua vivo: o sinal virou pedido de parada.
        $this->assertSame('stopped', $reason);
        $this->assertSame(['com-sigterm'], worker_probe::$finished);
        $this->assertSame(1, $this->driver->pending('default'));
        $this->assertSame(SIG_DFL, pcntl_signal_get_handler(SIGTERM));
    }

    // ─── Limites para reciclar o processo ────────────────────────────────────

    public function test_max_jobs(): void
    {
        foreach (range(1, 5) as $i) {
            $this->push("job-{$i}");
        }

        $reason = $this->worker()->work(['max_jobs' => 2]);

        $this->assertSame('max_jobs', $reason);
        $this->assertSame(['job-1', 'job-2'], worker_probe::$ran);
        $this->assertSame(3, $this->driver->pending('default'));
    }

    public function test_max_time(): void
    {
        $worker = $this->worker();

        // Cada espera avança o relógio simulado: 0 → 3 → 6 → 9 → 12 (passou de 10).
        $reason = $worker->work(['sleep' => 3, 'max_time' => 10]);

        $this->assertSame('max_time', $reason);
        $this->assertSame([3, 3, 3, 3], $worker->pauses);
    }

    public function test_memory_limit(): void
    {
        $this->push('nao-roda');

        $worker         = $this->worker();
        $worker->memory = 200.0;

        $this->assertSame('memory', $worker->work(['memory' => 128]));
        $this->assertSame([], worker_probe::$ran);
    }

    public function test_memory_zero_means_no_limit(): void
    {
        $this->push('roda');

        $worker         = $this->worker();
        $worker->memory = 4096.0;

        $this->assertSame('empty', $worker->work(['memory' => 0, 'stop_when_empty' => true]));
        $this->assertSame(['roda'], worker_probe::$ran);
    }

    public function test_memory_checked_between_jobs(): void
    {
        $this->push('a');
        $this->push('b');

        $worker          = $this->worker();
        $worker->onJob   = static function () use ($worker): void {
            $worker->memory = 300.0; // o primeiro job "vazou" memória
        };

        $this->assertSame('memory', $worker->work(['memory' => 128]));
        $this->assertSame(['a'], worker_probe::$ran);
    }

    public function test_failed_job_does_not_stop_the_worker(): void
    {
        $this->push('quebra', 'default', ['fail' => true]);
        $this->push('segue');

        $reason = $this->worker()->work(['stop_when_empty' => true]);

        $this->assertSame('empty', $reason);
        $this->assertSame(['quebra', 'segue'], worker_probe::$ran);
        $this->assertCount(1, $this->driver->failed);
    }

    public function test_definitive_failure_is_reported_with_job_context(): void
    {
        $previous = config('system.log');

        config::set('system.log', ['driver' => 'stderr', 'report_to' => 'https://alertas.empresa.com/erros']);
        log::use_stderr_for_test(fopen('php://memory', 'w+b'));
        http_fake::fake(['*' => ['status' => 200]]);
        exception_reporter::flush_for_test();

        try {
            $this->push('nota-fiscal', 'email', ['fail' => true]);

            $this->worker()->work(['stop_when_empty' => true]);

            $sent = http_fake::recorded();

            $this->assertCount(1, $sent);
            $this->assertSame('falha proposital em nota-fiscal', $sent[0]['data']['exception']['message']);
            $this->assertSame(['job_id' => 1, 'queue' => 'email', 'job' => recorded_job::class], $sent[0]['data']['context']);
        } finally {
            config::set('system.log', $previous);
            log::use_stderr_for_test(null);
            http_fake::clear();
            exception_reporter::flush_for_test();
        }
    }

    // ─── Manutenção ──────────────────────────────────────────────────────────

    public function test_waits_during_maintenance(): void
    {
        $this->push('depois-do-up');

        maintenance::enable();

        $worker          = $this->worker();
        $worker->onPause = static function (int $pauses): void {
            if ($pauses === 2) {
                maintenance::disable();
            }
        };

        $reason = $worker->work(['sleep' => 0, 'stop_when_empty' => true]);

        $this->assertSame('empty', $reason);
        // Mesmo com --sleep=0, em manutenção espera 1 s entre as conferências.
        $this->assertSame([1, 1], $worker->pauses);
        $this->assertSame(0, $this->driver->reservesDuringMaintenance);
        $this->assertSame(['depois-do-up'], worker_probe::$ran);
    }

    // ─── Comandos ────────────────────────────────────────────────────────────

    public function test_work_command_options(): void
    {
        [$queue, $options] = jobs_work_command::parse([
            '--queue=high,default',
            '--sleep=5',
            '--max-time=3600',
            '--memory=256',
            '--max-jobs=1000',
            '--stop-when-empty',
        ]);

        $this->assertSame('high,default', $queue);
        $this->assertSame([
            'sleep'           => 5,
            'max_time'        => 3600,
            'memory'          => 256,
            'max_jobs'        => 1000,
            'stop_when_empty' => true,
        ], $options);
    }

    public function test_work_command_rejects_bad_numbers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('--sleep precisa ser um número inteiro');

        jobs_work_command::parse(['--sleep=três']);
    }

    public function test_work_command_rejects_unknown_option(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Opção desconhecida: --tries');

        jobs_work_command::parse(['--tries=3']);
    }

    public function test_work_command_runs_until_empty(): void
    {
        $this->push('d', 'default');
        $this->push('h', 'high');

        $out  = output::buffer();
        $code = (new jobs_work_command())->handle(
            ['mucrm', 'jobs:work', '--queue=high,default', '--stop-when-empty', '--memory=0'],
            $out
        );

        $text = implode("\n", array_column($out->lines(), 'text'));

        $this->assertSame(0, $code);
        $this->assertStringContainsString('jobs:work de pé (filas high > default)', $text);
        $this->assertStringContainsString('jobs:work saiu: fila vazia', $text);
        $this->assertSame(['h', 'd'], worker_probe::$ran);
    }

    public function test_run_command_accepts_priority_list(): void
    {
        $this->push('d', 'default');
        $this->push('h', 'high');

        $code = (new jobs_run_command())->handle(['mucrm', 'jobs:run', '--queue=high,default'], output::buffer());

        $this->assertSame(0, $code);
        $this->assertSame(['h', 'd'], worker_probe::$ran);
    }
}

/**
 * Worker com espera, relógio e memória simulados.
 */
class testing_worker extends worker
{
    /** @var list<int> Segundos de cada espera. */
    public array $pauses = [];

    public float $clock = 0.0;

    public float $memory = 10.0;

    /** Chamado a cada espera, com o número dela. */
    public ?\Closure $onPause = null;

    /** Chamado depois de cada reserva com job. */
    public ?\Closure $onJob = null;

    protected function pause(int $seconds): void
    {
        $this->pauses[] = $seconds;
        $this->clock   += $seconds;

        if ($this->onPause !== null) {
            ($this->onPause)(count($this->pauses));
        }

        // Segurança: um teste com erro não pode prender a suíte num laço infinito.
        if (count($this->pauses) > 50) {
            $this->stop();
        }
    }

    protected function now(): float
    {
        return $this->clock;
    }

    protected function memory_mb(): float
    {
        return $this->memory;
    }

    protected function next_job(): ?object
    {
        $job = parent::next_job();

        if ($job !== null && $this->onJob !== null) {
            ($this->onJob)();
        }

        return $job;
    }
}

/**
 * Driver em memória com uma lista por fila; reserve(null) pega o mais antigo de qualquer fila.
 */
class priority_queue_driver implements queue_driver
{
    /** @var list<object> */
    private array $rows = [];

    private int $nextId = 1;

    public int $deleted = 0;

    /** @var list<object> */
    public array $failed = [];

    public int $reservesDuringMaintenance = 0;

    public function push(job $job, int $delay = 0): bool
    {
        $this->rows[] = (object) [
            'id'        => $this->nextId++,
            'queue'     => $job->queue,
            'payload'   => json_encode(queue::serialize_job($job), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'attempts'  => 0,
            'signature' => null,
        ];

        return true;
    }

    public function reserve(?string $queueName): ?object
    {
        if (maintenance::active()) {
            $this->reservesDuringMaintenance++;
        }

        foreach ($this->rows as $index => $row) {
            if ($queueName === null || $row->queue === $queueName) {
                unset($this->rows[$index]);
                $this->rows = array_values($this->rows);

                $row->attempts++;

                return $row;
            }
        }

        return null;
    }

    public function delete(object $jobRow): void
    {
        $this->deleted++;
    }

    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
        $this->rows[] = $jobRow;
    }

    public function fail(object $jobRow, string $error): bool
    {
        $this->failed[] = $jobRow;

        return true;
    }

    public function pending(string $queue): int
    {
        return count(array_filter($this->rows, static fn (object $row): bool => $row->queue === $queue));
    }
}
