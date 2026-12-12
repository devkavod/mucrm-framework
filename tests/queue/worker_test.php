<?php

namespace MUCRM\Tests\queue;

use DateTimeImmutable;
use LogicException;
use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue_driver;
use MUCRM\engine\queue\worker;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * Política de falha do worker: $tries, $backoff, failed() e $timeout do job.
 * Usa um driver falso que registra release/fail/reserve.
 */
class worker_test extends TestCase
{
    private worker $worker;

    private fake_queue_driver $driver;

    protected function setUp(): void
    {
        recording_job::$failures = [];

        $this->driver = new fake_queue_driver();
        $this->worker = new worker(null, $this->driver);
    }

    private function call(string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod(worker::class, $method))->invoke($this->worker, ...$arguments);
    }

    private function row(int $attempts): object
    {
        return (object) [
            'id'       => 7,
            'queue'    => 'default',
            'payload'  => '{}',
            'attempts' => $attempts,
        ];
    }

    // ─── Espera entre tentativas ─────────────────────────────────────────────

    public function test_default_backoff(): void
    {
        $delays = array_map(fn (int $attempt): int => $this->call('retry_delay', null, $attempt), [1, 2, 3, 4]);

        $this->assertSame([10, 30, 120, 120], $delays);
    }

    public function test_job_backoff_repeats_last_item(): void
    {
        $job          = new recording_job();
        $job->backoff = [5, 15];

        $delays = array_map(fn (int $attempt): int => $this->call('retry_delay', $job, $attempt), [1, 2, 3]);

        $this->assertSame([5, 15, 15], $delays);
    }

    public function test_empty_backoff_uses_default(): void
    {
        $job          = new recording_job();
        $job->backoff = [];

        $this->assertSame(10, $this->call('retry_delay', $job, 1));
    }

    // ─── Falhas ──────────────────────────────────────────────────────────────

    public function test_failure_before_last_try_reschedules_job(): void
    {
        $job = new recording_job();

        $this->call('handle_failure', $this->row(1), new RuntimeException('erro'), $job);

        $this->assertCount(1, $this->driver->releases);
        [$row, $delay] = $this->driver->releases[0];

        $this->assertSame(7, $row->id);
        $this->assertEqualsWithDelta(10, $delay, 0);

        $this->assertSame([], recording_job::$failures);
    }

    public function test_last_try_moves_job_to_failed_and_calls_failed(): void
    {
        $job = new recording_job();

        $this->call('handle_failure', $this->row(3), new RuntimeException('erro final'), $job);

        $this->assertCount(1, $this->driver->fails);
        $this->assertSame(['erro final'], recording_job::$failures);
    }

    public function test_job_tries_is_respected(): void
    {
        $job        = new recording_job();
        $job->tries = 1;

        $this->call('handle_failure', $this->row(1), new RuntimeException('sem nova tentativa'), $job);

        $this->assertCount(1, $this->driver->fails);
        $this->assertSame(['sem nova tentativa'], recording_job::$failures);
    }

    public function test_failure_without_job_instance_uses_defaults(): void
    {
        $this->call('handle_failure', $this->row(2), new RuntimeException('payload inválido'), null);
        $this->assertCount(1, $this->driver->releases);

        $this->call('handle_failure', $this->row(3), new RuntimeException('payload inválido'), null);
        $this->assertCount(1, $this->driver->fails);
    }

    public function test_error_inside_failed_does_not_stop_worker(): void
    {
        $job                = new recording_job();
        $job->throwInFailed = true;

        $this->call('handle_failure', $this->row(3), new RuntimeException('erro'), $job);

        $this->assertCount(1, $this->driver->fails);
    }

    public function test_failed_is_not_called_when_move_to_failed_fails(): void
    {
        $this->driver->failReturns = false;

        $this->call('handle_failure', $this->row(3), new RuntimeException('erro'), new recording_job());

        $this->assertCount(1, $this->driver->fails);
        $this->assertSame([], recording_job::$failures);
    }

    // ─── Ciclo completo (reserva → falha → espera → nova tentativa) ─────────

    /**
     * @return array{int, list<int>}
     */
    private function run_until_done(job $job): array
    {
        $this->driver->jobs = [1 => (object) [
            'id'           => 1,
            'queue'        => 'default',
            'payload'      => '{}',
            'attempts'     => 0,
            'reserved_at'  => null,
            'available_at' => time() - 60,
        ]];

        $executions = 0;
        $delays     = [];

        while ($this->driver->jobs !== [] && $executions < 10) {
            $row = $this->driver->reserve(null);

            if ($row === null) {
                $waiting  = $this->driver->jobs[1];
                $delays[] = $waiting->available_at - time();
                $waiting->available_at = time() - 1;

                continue;
            }

            $executions++;
            $this->call('handle_failure', $row, new RuntimeException("falha {$executions}"), $job);
        }

        return [$executions, $delays];
    }

    public function test_reserved_row_carries_the_attempt_being_run(): void
    {
        $this->driver->jobs = [1 => (object) [
            'id' => 1, 'queue' => 'default', 'payload' => '{}', 'attempts' => 0,
            'reserved_at' => null, 'available_at' => time() - 60,
        ]];

        $row = $this->driver->reserve(null);

        $this->assertSame(1, $row->attempts);
        $this->assertSame(1, $this->driver->jobs[1]->attempts);
    }

    public function test_default_job_runs_three_times_waiting_10_and_30_seconds(): void
    {
        [$executions, $delays] = $this->run_until_done(new recording_job());

        $this->assertSame(3, $executions);
        $this->assertEqualsWithDelta(10, $delays[0], 2);
        $this->assertEqualsWithDelta(30, $delays[1], 2);
        $this->assertCount(2, $delays);
        $this->assertSame(['falha 3'], recording_job::$failures);
        $this->assertSame([], $this->driver->jobs);
    }

    public function test_job_with_one_try_runs_once(): void
    {
        $job        = new recording_job();
        $job->tries = 1;

        [$executions, $delays] = $this->run_until_done($job);

        $this->assertSame(1, $executions);
        $this->assertSame([], $delays);
        $this->assertSame(['falha 1'], recording_job::$failures);
    }

    // ─── Timeout ─────────────────────────────────────────────────────────────

    public function test_job_without_timeout_runs_normally(): void
    {
        $job          = new recording_job();
        $job->timeout = 0;

        $this->call('handle_with_timeout', $job);

        $this->assertTrue($job->handled);
    }

    public function test_job_runs_when_timeout_is_not_reached(): void
    {
        $job = new recording_job();

        $this->call('handle_with_timeout', $job);

        $this->assertTrue($job->handled);
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_job_is_interrupted_after_timeout(): void
    {
        $job          = new recording_job();
        $job->timeout = 1;
        $job->sleep   = 5;

        $start = microtime(true);

        try {
            $this->call('handle_with_timeout', $job);
            $this->fail('O job deveria ter sido interrompido.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('excedeu o tempo limite de 1s', $e->getMessage());
        }

        $this->assertLessThan(4, microtime(true) - $start);
        $this->assertFalse($job->handled);
    }
}

/**
 * Job de teste: registra as chamadas de failed() e pode demorar ($sleep).
 */
class recording_job extends job
{
    /** @var list<string> Mensagens recebidas por failed(). */
    public static array $failures = [];

    public bool $throwInFailed = false;

    public bool $handled = false;

    public int $sleep = 0;

    public function handle(): void
    {
        if ($this->sleep > 0) {
            sleep($this->sleep);
        }

        $this->handled = true;
    }

    public function failed(Throwable $e): void
    {
        if ($this->throwInFailed) {
            throw new LogicException('falha dentro de failed()');
        }

        self::$failures[] = $e->getMessage();
    }
}

/**
 * Driver falso: reserva/release/fail sobre uma tabela em memória.
 */
class fake_queue_driver implements queue_driver
{
    /** @var array<int|string, object> */
    public array $jobs = [];

    /** @var list<array{0: object, 1: int}> */
    public array $releases = [];

    /** @var list<object> */
    public array $fails = [];

    public bool $failReturns = true;

    public function push(job $job, int $delay = 0): bool
    {
        return true;
    }

    public function reserve(?string $queueName): ?object
    {
        foreach ($this->jobs as $row) {
            if (($row->reserved_at ?? null) === null && ($row->available_at ?? 0) <= time()) {
                $row->attempts = (int) ($row->attempts ?? 0) + 1;
                $row->reserved_at = time();

                return clone $row;
            }
        }

        return null;
    }

    public function delete(object $jobRow): void
    {
        unset($this->jobs[$jobRow->id]);
    }

    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
        $this->releases[] = [$jobRow, $delaySeconds];

        if (isset($this->jobs[$jobRow->id])) {
            $this->jobs[$jobRow->id]->reserved_at = null;
            $this->jobs[$jobRow->id]->available_at = time() + $delaySeconds;
            $this->jobs[$jobRow->id]->attempts = (int) $jobRow->attempts;
        }
    }

    public function fail(object $jobRow, string $error): bool
    {
        $this->fails[] = $jobRow;

        if (!$this->failReturns) {
            return false;
        }

        unset($this->jobs[$jobRow->id]);

        return true;
    }
}
