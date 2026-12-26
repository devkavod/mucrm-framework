<?php

namespace MUCRM\Tests\queue;

use DateTimeImmutable;
use InvalidArgumentException;
use MUCRM\engine\cache\array_cache;
use MUCRM\engine\console\run_command_job;
use MUCRM\engine\queue\job;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\queue_driver;
use MUCRM\engine\queue\scheduler;
use MUCRM\engine\queue\scheduler_lock;
use MUCRM\engine\support\cron;
use MUCRM\engine\testing\clock_fake;
use MUCRM\Tests\console\console_case;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Expressões cron e o cron:run: uma tarefa com problema não impede as outras.
 */
class scheduler_test extends console_case
{
    protected function tearDown(): void
    {
        clock_fake::clear();
        queue::set_driver(null);
        parent::tearDown();
    }

    // ─── Expressões ──────────────────────────────────────────────────────────

    /** @return array<string, array{string, string, bool}> */
    public static function expressions(): array
    {
        // 2026-03-15 é um domingo; 2026-03-16, uma segunda.
        return [
            'lista'                  => ['1,15,30 * * * *', '2026-03-16 10:15', true],
            'fora da lista'          => ['1,15,30 * * * *', '2026-03-16 10:16', false],
            'segundo item da lista'  => ['0 8,18 * * *', '2026-03-16 18:00', true],
            'faixa'                  => ['0 9 * * 1-5', '2026-03-16 09:00', true],
            'fora da faixa'          => ['0 9 * * 1-5', '2026-03-15 09:00', false],
            'passo na faixa'         => ['0 9-18/3 * * *', '2026-03-16 12:00', true],
            'fora do passo na faixa' => ['0 9-18/3 * * *', '2026-03-16 13:00', false],
            'faixa e lista'          => ['0-5,30 * * * *', '2026-03-16 10:30', true],
            'passo'                  => ['*/5 * * * *', '2026-03-16 10:10', true],
            'fora do passo'          => ['*/5 * * * *', '2026-03-16 10:11', false],
            'dia par'                => ['0 0 */2 * *', '2026-03-16 00:00', true],
            'domingo como 7'         => ['0 0 * * 7', '2026-03-15 00:00', true],
            'domingo como 0'         => ['0 0 * * 0', '2026-03-15 00:00', true],
            'sexta a domingo'        => ['0 0 * * 5-7', '2026-03-15 00:00', true],
            'espaços a mais'         => ["  0   3\t* * *  ", '2026-03-16 03:00', true],
            'zero à esquerda'        => ['05 03 * * *', '2026-03-16 03:05', true],
            'dia e dia da semana'    => ['0 9 16 * 0', '2026-03-16 09:00', false],
            'apelido'                => ['@daily', '2026-03-16 00:00', true],
        ];
    }

    #[DataProvider('expressions')]
    public function test_expression(string $expression, string $now, bool $matches): void
    {
        clock_fake::freeze(new DateTimeImmutable($now));

        $this->assertSame($matches, cron::matches($expression));
    }

    /** @return array<string, array{string}> */
    public static function invalid_expressions(): array
    {
        return array_map(static fn (string $expression): array => [$expression], [
            'apelido com erro' => '@everyfiveminutes',
            'quatro campos'    => '0 3 * *',
            'texto'            => '0 3 * * seg',
            'minuto 60'        => '60 * * * *',
            'mês 13'           => '0 0 1 13 *',
            'dia 0'            => '0 0 0 * *',
            'passo zero'       => '*/0 * * * *',
            'faixa invertida'  => '0 18-9 * * *',
            'passo sem faixa'  => '5/10 * * * *',
            'vírgula sobrando' => '1, * * * *',
            'vazia'            => '',
        ]);
    }

    #[DataProvider('invalid_expressions')]
    public function test_invalid_expression_is_an_error(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expressão cron inválida');

        cron::matches($expression);
    }

    // ─── cron:run ────────────────────────────────────────────────────────────

    private function scheduler(): scheduler
    {
        return new scheduler(new scheduler_lock(new array_cache('scheduler_test')));
    }

    private function job(string $class, string $schedule): void
    {
        $this->put("app/shared/jobs/{$class}.php", "<?php\nnamespace MUCRM\\shared\\jobs;\nclass {$class} extends \\MUCRM\\engine\\queue\\job\n{\n    public function schedule(): ?string { {$schedule} }\n    public function handle(): void {}\n}\n");
        require_once base_path("app/shared/jobs/{$class}.php");
    }

    public function test_task_with_a_problem_does_not_stop_the_others(): void
    {
        $this->job('sch_a_typo_job', "return '@everyfiveminutes';");
        $this->job('sch_b_throws_job', "throw new \\RuntimeException('config ausente');");
        $this->job('sch_c_good_job', "return '* * * * *';");

        $driver = new flaky_driver();
        queue::set_driver($driver);
        $this->scheduler()->run();

        $this->assertSame(['MUCRM\shared\jobs\sch_c_good_job'], $driver->pushed);
    }

    public function test_task_that_did_not_get_on_the_queue_is_tried_again_in_the_same_minute(): void
    {
        $this->job('sch_d_good_job', "return '* * * * *';");

        $driver       = new flaky_driver();
        $driver->down = true;
        queue::set_driver($driver);

        clock_fake::freeze(new DateTimeImmutable('2026-03-16 10:00:05'));
        $scheduler = $this->scheduler();
        $scheduler->run();
        $this->assertSame([], $driver->pushed);

        $driver->down = false;
        $scheduler->run();
        $scheduler->run();
        $this->assertSame(['MUCRM\shared\jobs\sch_d_good_job'], $driver->pushed);
    }

    public function test_scheduled_command_has_no_time_limit_unless_it_asks(): void
    {
        $this->assertSame(0, (new run_command_job(['command' => 'x', 'arguments' => []]))->timeout);
        $this->assertSame(900, (new run_command_job(['command' => 'x', 'arguments' => [], 'timeout' => 900]))->timeout);
    }
}

/** Guarda o que entrou na fila; com $down, a fila está fora. */
class flaky_driver implements queue_driver
{
    public bool $down = false;

    /** @var list<class-string> */
    public array $pushed = [];

    public function push(job $job, int $delay = 0): bool
    {
        if ($this->down) {
            throw new RuntimeException('fila fora do ar');
        }

        $this->pushed[] = get_class($job);

        return true;
    }

    public function reserve(?string $queueName): ?object
    {
        return null;
    }

    public function delete(object $jobRow): void
    {
    }

    public function release(object $jobRow, int $delaySeconds, string $error): void
    {
    }

    public function fail(object $jobRow, string $error): bool
    {
        return true;
    }
}
