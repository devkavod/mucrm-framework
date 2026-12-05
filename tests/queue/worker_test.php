<?php

namespace MUCRM\Tests\queue;

use DateTimeImmutable;
use LogicException;
use MUCRM\engine\queue\job;
use MUCRM\engine\queue\worker;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * Política de falha do worker: $tries, $backoff, failed() e $timeout do job.
 * Usa um banco falso que só registra os comandos executados.
 */
class worker_test extends TestCase
{
    private worker $worker;

    private fake_queue_database $db;

    protected function setUp(): void
    {
        recording_job::$failures = [];

        $this->db     = new fake_queue_database();
        $this->worker = (new ReflectionClass(worker::class))->newInstanceWithoutConstructor();

        (new ReflectionClass(worker::class))->getProperty('db')->setValue($this->worker, $this->db);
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

        $this->assertCount(1, $this->db->statements);
        [$sql, $params] = $this->db->statements[0];

        $this->assertStringStartsWith('UPDATE mucrm_jobs', $sql);
        $this->assertSame(7, $params['id']);

        $availableAt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $params['availableAt']);
        $this->assertEqualsWithDelta(time() + 10, $availableAt->getTimestamp(), 2);

        $this->assertSame([], recording_job::$failures);
    }

    public function test_last_try_moves_job_to_failed_and_calls_failed(): void
    {
        $job = new recording_job();

        $this->call('handle_failure', $this->row(3), new RuntimeException('erro final'), $job);

        $this->assertSame(['INSERT', 'DELETE'], $this->db->verbs());
        $this->assertSame(['begin', 'commit'], $this->db->transactions);
        $this->assertSame(['erro final'], recording_job::$failures);
    }

    public function test_job_tries_is_respected(): void
    {
        $job        = new recording_job();
        $job->tries = 1;

        $this->call('handle_failure', $this->row(1), new RuntimeException('sem nova tentativa'), $job);

        $this->assertSame(['INSERT', 'DELETE'], $this->db->verbs());
        $this->assertSame(['sem nova tentativa'], recording_job::$failures);
    }

    public function test_failure_without_job_instance_uses_defaults(): void
    {
        $this->call('handle_failure', $this->row(2), new RuntimeException('payload inválido'), null);
        $this->assertSame(['UPDATE'], $this->db->verbs());

        $this->call('handle_failure', $this->row(3), new RuntimeException('payload inválido'), null);
        $this->assertSame(['UPDATE', 'INSERT', 'DELETE'], $this->db->verbs());
    }

    public function test_error_inside_failed_does_not_stop_worker(): void
    {
        $job                = new recording_job();
        $job->throwInFailed = true;

        $this->call('handle_failure', $this->row(3), new RuntimeException('erro'), $job);

        $this->assertSame(['begin', 'commit'], $this->db->transactions);
    }

    public function test_failed_is_not_called_when_move_to_failed_fails(): void
    {
        $this->db->failOn = 'INSERT';

        $this->call('handle_failure', $this->row(3), new RuntimeException('erro'), new recording_job());

        $this->assertSame(['begin', 'rollback'], $this->db->transactions);
        $this->assertSame([], recording_job::$failures);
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
 * Banco falso: registra transações e comandos (SQL normalizado e parâmetros).
 */
class fake_queue_database
{
    /** @var list<array{string, array<string, mixed>}> */
    public array $statements = [];

    /** @var list<string> */
    public array $transactions = [];

    /** Verbo SQL (ex.: INSERT) cuja execução deve lançar exceção. */
    public ?string $failOn = null;

    public function beginTransaction(): bool
    {
        $this->transactions[] = 'begin';

        return true;
    }

    public function commit(): bool
    {
        $this->transactions[] = 'commit';

        return true;
    }

    public function rollBack(): bool
    {
        $this->transactions[] = 'rollback';

        return true;
    }

    public function prepare(string $sql): fake_queue_statement
    {
        return new fake_queue_statement($this, trim((string) preg_replace('/\s+/', ' ', $sql)));
    }

    /** @return list<string> */
    public function verbs(): array
    {
        return array_map(static fn (array $statement): string => strtok($statement[0], ' '), $this->statements);
    }
}

/**
 * Statement falso devolvido por fake_queue_database::prepare().
 */
class fake_queue_statement
{
    public function __construct(private fake_queue_database $db, private string $sql)
    {
    }

    /** @param array<string, mixed> $params */
    public function execute(array $params = []): bool
    {
        if ($this->db->failOn !== null && str_starts_with($this->sql, $this->db->failOn)) {
            throw new RuntimeException("falha simulada em {$this->db->failOn}");
        }

        $this->db->statements[] = [$this->sql, $params];

        return true;
    }
}
