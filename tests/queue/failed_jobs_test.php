<?php

namespace MUCRM\Tests\queue;

use InvalidArgumentException;
use MUCRM\engine\console\jobs_failed_command;
use MUCRM\engine\console\output;
use MUCRM\engine\core\config;
use MUCRM\engine\database\connection;
use MUCRM\engine\queue\database_queue;
use MUCRM\engine\queue\failed_jobs;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\redis_queue;
use MUCRM\engine\queue\worker;
use MUCRM\shared\jobs\worker_fixture\recorded_job;
use MUCRM\shared\jobs\worker_fixture\worker_probe;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/fixtures/worker_jobs.php';

/**
 * Jobs que falharam de vez: failed_jobs (listar, reprocessar, apagar) nos dois drivers,
 * e os comandos jobs:failed, jobs:retry, jobs:forget e jobs:flush.
 *
 * O driver database roda num SQLite em memória com as tabelas do skeleton; o redis,
 * num cliente falso em memória (fake_redis).
 */
#[RequiresPhpExtension('redis')]
class failed_jobs_test extends TestCase
{
    private PDO $pdo;

    private ?fake_redis $redis = null;

    private string $store = 'database';

    protected function setUp(): void
    {
        parent::setUp();

        if (!config('system.app_key')) {
            config::set('system.app_key', 'test-key-failed-jobs');
        }

        worker_probe::reset();
        connection::flush();

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE queue_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            queue VARCHAR(100) NOT NULL DEFAULT \'default\',
            signature VARCHAR(255) NULL UNIQUE,
            payload TEXT NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            reserved_at TEXT NULL,
            available_at TEXT NOT NULL,
            created_at TEXT NOT NULL,
            last_error TEXT NULL
        )');
        $this->pdo->exec('CREATE TABLE queue_failed_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            queue VARCHAR(100) NOT NULL,
            payload TEXT NOT NULL,
            exception TEXT NOT NULL,
            failed_at TEXT NOT NULL
        )');

        connection::swap_for_test($this->pdo);

        $this->use_store('database');
    }

    protected function tearDown(): void
    {
        queue::set_driver(null);
        connection::flush();
        worker_probe::reset();

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return [
            'database' => ['database'],
            'redis'    => ['redis'],
        ];
    }

    private function use_store(string $store): void
    {
        $this->store = $store;

        if ($store === 'redis') {
            $this->redis = new fake_redis();
            queue::set_driver(new redis_queue('default', $this->redis));

            return;
        }

        queue::set_driver(new database_queue());
    }

    /**
     * Faz um job falhar de vez pelo caminho real do driver (fail()).
     */
    private function fail_job(string $name, string $queue = 'default', string $message = 'Cliente sem e-mail'): void
    {
        $job        = new recorded_job(['name' => $name]);
        $job->queue = $queue;

        $row = (object) [
            'id'        => bin2hex(random_bytes(4)),
            'queue'     => $queue,
            'payload'   => json_encode(queue::serialize_job($job), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'attempts'  => 1,
            'signature' => null,
        ];

        $this->assertTrue(queue::driver()->fail($row, (string) new RuntimeException($message)));
    }

    /** Muda a data de falha do último job falho para $days dias atrás. */
    private function age_last_failure(int $days): void
    {
        $date = date('Y-m-d\TH:i:s', time() - $days * 86400);

        if ($this->store === 'redis') {
            $list = &$this->redis->lists['mucrm:queue:failed'];
            $last = json_decode($list[count($list) - 1], true);
            $last['failed_at'] = $date;
            $list[count($list) - 1] = json_encode($last);

            return;
        }

        $this->pdo->exec("UPDATE queue_failed_jobs SET failed_at = '{$date}' WHERE id = (SELECT MAX(id) FROM queue_failed_jobs)");
    }

    /** Payloads que estão na fila para rodar (não nos falhos). */
    private function pending_payloads(): array
    {
        if ($this->store === 'redis') {
            return array_map(
                static fn (string $raw): string => json_decode($raw, true)['payload'],
                $this->redis->lists['mucrm:queue:default'] ?? []
            );
        }

        return $this->pdo->query('SELECT payload FROM queue_jobs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    }

    private function names(array $jobs): array
    {
        return array_map(static fn (array $job): string => json_decode($job['payload'], true)['data']['name'], $jobs);
    }

    // ─── failed_jobs ─────────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_empty(string $store): void
    {
        $this->use_store($store);

        $this->assertSame([], failed_jobs::all());
        $this->assertSame(0, failed_jobs::count());
        $this->assertNull(failed_jobs::find('1'));
    }

    #[DataProvider('stores')]
    public function test_lists_newest_first_with_class_and_error(string $store): void
    {
        $this->use_store($store);

        $this->fail_job('fatura-1', 'default', 'Cliente sem e-mail');
        $this->fail_job('fatura-2', 'email', "Servidor SMTP recusou\nlinha 2 do erro");

        $jobs = failed_jobs::all();

        $this->assertCount(2, $jobs);
        $this->assertSame(['fatura-2', 'fatura-1'], $this->names($jobs));
        $this->assertSame(recorded_job::class, $jobs[0]['job']);
        $this->assertSame('email', $jobs[0]['queue']);
        $this->assertStringStartsWith('RuntimeException: Servidor SMTP recusou', $jobs[0]['error']);
        $this->assertStringNotContainsString("\n", $jobs[0]['error']);
        $this->assertStringContainsString('Stack trace', $jobs[0]['exception']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $jobs[0]['failed_at']);
        $this->assertSame(2, failed_jobs::count());
    }

    #[DataProvider('stores')]
    public function test_limit(string $store): void
    {
        $this->use_store($store);

        foreach (['a', 'b', 'c'] as $name) {
            $this->fail_job($name);
        }

        $this->assertSame(['c', 'b'], $this->names(failed_jobs::all(2)));
        $this->assertCount(3, failed_jobs::all(0));
    }

    #[DataProvider('stores')]
    public function test_find(string $store): void
    {
        $this->use_store($store);

        $this->fail_job('pedido-9');
        $id = failed_jobs::all()[0]['id'];

        $this->assertSame('pedido-9', $this->names([failed_jobs::find($id)])[0]);
        $this->assertNull(failed_jobs::find('nao-existe'));
    }

    #[DataProvider('stores')]
    public function test_retry_puts_job_back_with_same_payload(string $store): void
    {
        $this->use_store($store);

        $this->fail_job('nota-fiscal');
        $failed = failed_jobs::all()[0];

        $this->assertTrue(failed_jobs::retry($failed['id']));

        $this->assertSame(0, failed_jobs::count());
        $this->assertSame([$failed['payload']], $this->pending_payloads());

        // O mesmo id não volta duas vezes.
        $this->assertFalse(failed_jobs::retry($failed['id']));
        $this->assertCount(1, $this->pending_payloads());
    }

    public function test_retried_row_starts_from_zero_attempts_in_database(): void
    {
        $this->fail_job('nota-fiscal', 'email');
        failed_jobs::retry(failed_jobs::all()[0]['id']);

        $row = $this->pdo->query('SELECT queue, attempts, signature, reserved_at, available_at FROM queue_jobs')->fetch(PDO::FETCH_ASSOC);

        $this->assertSame('email', $row['queue']);
        $this->assertSame(0, (int) $row['attempts']);
        $this->assertNull($row['signature']);
        $this->assertNull($row['reserved_at']);
        $this->assertLessThanOrEqual(date('Y-m-d\TH:i:s'), $row['available_at']);
    }

    public function test_retried_job_runs_again_in_the_worker(): void
    {
        // Redis falso: reserve() funciona sem servidor, então o ciclo inteiro roda.
        $this->use_store('redis');

        $this->fail_job('relatorio-mensal');
        $this->assertTrue(failed_jobs::retry(failed_jobs::all()[0]['id']));

        (new worker(null, queue::driver()))->run();

        // A assinatura HMAC do payload original continua válida.
        $this->assertSame(['relatorio-mensal'], worker_probe::$finished);
        $this->assertSame(0, failed_jobs::count());
    }

    #[DataProvider('stores')]
    public function test_retry_all(string $store): void
    {
        $this->use_store($store);

        foreach (['a', 'b', 'c'] as $name) {
            $this->fail_job($name);
        }

        $this->assertSame(3, failed_jobs::retry_all());
        $this->assertSame(0, failed_jobs::count());
        $this->assertCount(3, $this->pending_payloads());
        $this->assertSame(0, failed_jobs::retry_all());
    }

    #[DataProvider('stores')]
    public function test_forget(string $store): void
    {
        $this->use_store($store);

        $this->fail_job('fica');
        $this->fail_job('sai');

        $id = failed_jobs::all()[0]['id'];

        $this->assertTrue(failed_jobs::forget($id));
        $this->assertFalse(failed_jobs::forget($id));
        $this->assertSame(['fica'], $this->names(failed_jobs::all()));
        $this->assertSame([], $this->pending_payloads());
    }

    #[DataProvider('stores')]
    public function test_flush_all(string $store): void
    {
        $this->use_store($store);

        $this->fail_job('a');
        $this->fail_job('b');

        $this->assertSame(2, failed_jobs::flush());
        $this->assertSame(0, failed_jobs::count());
        $this->assertSame(0, failed_jobs::flush());
    }

    #[DataProvider('stores')]
    public function test_flush_older_than(string $store): void
    {
        $this->use_store($store);

        $this->fail_job('antigo');
        $this->age_last_failure(10);
        $this->fail_job('recente');
        $this->age_last_failure(2);
        $this->fail_job('agora');

        $this->assertSame(1, failed_jobs::flush('7d'));
        $this->assertSame(['agora', 'recente'], $this->names(failed_jobs::all()));

        $this->assertSame(1, failed_jobs::flush('1d'));
        $this->assertSame(['agora'], $this->names(failed_jobs::all()));
    }

    public function test_non_numeric_id_is_not_found_in_database(): void
    {
        $this->fail_job('a');

        $this->assertNull(failed_jobs::find('1 OR 1=1'));
        $this->assertFalse(failed_jobs::forget('1 OR 1=1'));
        $this->assertFalse(failed_jobs::retry('abc'));
        $this->assertSame(1, failed_jobs::count());
    }

    /** @return array<string, array{string|int, int}> */
    public static function durations(): array
    {
        return [
            'dias'          => ['7d', 604800],
            'horas'         => ['12h', 43200],
            'minutos'       => ['30m', 1800],
            'segundos'      => ['45s', 45],
            'sem unidade'   => ['90', 90],
            'maiúscula'     => ['2D', 172800],
            'com espaço'    => [' 3 h ', 10800],
            'inteiro'       => [120, 120],
        ];
    }

    #[DataProvider('durations')]
    public function test_seconds(string|int $duration, int $expected): void
    {
        $this->assertSame($expected, failed_jobs::seconds($duration));
    }

    public function test_invalid_duration(): void
    {
        $this->expectException(InvalidArgumentException::class);

        failed_jobs::seconds('uma semana');
    }

    public function test_driver_without_failed_store_explains(): void
    {
        queue::set_driver(new priority_queue_driver());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não implementa');

        failed_jobs::all();
    }

    public function test_redis_worker_does_not_consume_the_failed_list(): void
    {
        // Antes, keys('mucrm:queue:*') achava mucrm:queue:failed e o worker o tratava como fila.
        $this->use_store('redis');

        $this->fail_job('nao-pode-rodar');

        $this->assertNull(queue::driver()->reserve(null));
        $this->assertSame(1, failed_jobs::count());
    }

    // ─── Comandos ────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: string} */
    private function command(string ...$argv): array
    {
        $out  = output::buffer();
        $code = (new jobs_failed_command())->handle(['mucrm', ...$argv], $out);

        return [$code, implode("\n", array_column($out->lines(), 'text'))];
    }

    public function test_failed_command_empty(): void
    {
        [$code, $text] = $this->command('jobs:failed');

        $this->assertSame(0, $code);
        $this->assertSame('Nenhum job falho.', $text);
    }

    public function test_failed_command_lists(): void
    {
        $this->fail_job('fatura-1', 'email', 'Cliente sem e-mail');

        [$code, $text] = $this->command('jobs:failed');
        $lines         = explode("\n", $text);

        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/^ID\s+FALHOU EM\s+FILA\s+JOB$/', $lines[0]);
        $this->assertMatchesRegularExpression('/^1\s+\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\s+email\s+' . preg_quote(recorded_job::class, '/') . '$/', $lines[1]);
        $this->assertStringContainsString('RuntimeException: Cliente sem e-mail', $lines[2]);
    }

    public function test_failed_command_limit(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $this->fail_job($name);
        }

        [, $text] = $this->command('jobs:failed', '--limit=1');

        $this->assertStringContainsString('Mostrando 1 de 3 (use --limit=0 para ver todos).', $text);
    }

    public function test_retry_command(): void
    {
        $this->fail_job('a');
        $this->fail_job('b');

        [$code, $text] = $this->command('jobs:retry', '1', '9');

        $this->assertSame(1, $code); // o 9 não existe
        $this->assertStringContainsString('Job 1 devolvido à fila.', $text);
        $this->assertStringContainsString('Job falho 9 não encontrado.', $text);
        $this->assertSame(1, failed_jobs::count());

        [$code, $text] = $this->command('jobs:retry', 'all');

        $this->assertSame(0, $code);
        $this->assertSame('1 job(s) devolvido(s) à fila.', $text);
        $this->assertCount(2, $this->pending_payloads());
    }

    public function test_retry_command_needs_an_id(): void
    {
        [$code, $text] = $this->command('jobs:retry');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Uso: php mucrm jobs:retry {id|all}', $text);
    }

    public function test_forget_command(): void
    {
        $this->fail_job('a');

        [$code, $text] = $this->command('jobs:forget', '1');
        $this->assertSame(0, $code);
        $this->assertSame('Job falho 1 apagado.', $text);

        [$code] = $this->command('jobs:forget', '1');
        $this->assertSame(1, $code);
    }

    public function test_forget_command_refuses_all(): void
    {
        $this->fail_job('a');

        [$code, $text] = $this->command('jobs:forget', 'all');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('jobs:flush', $text);
        $this->assertSame(1, failed_jobs::count());
    }

    public function test_flush_command(): void
    {
        $this->fail_job('antigo');
        $this->age_last_failure(30);
        $this->fail_job('novo');

        [$code, $text] = $this->command('jobs:flush', '--older=7d');

        $this->assertSame(0, $code);
        $this->assertSame('1 job(s) falho(s) apagado(s) (falharam há mais de 7d).', $text);

        [, $text] = $this->command('jobs:flush');
        $this->assertSame('1 job(s) falho(s) apagado(s).', $text);
    }
}

/**
 * Redis em memória com só o que o redis_queue usa: listas, hashes e zsets.
 */
class fake_redis extends \Redis
{
    /** @var array<string, list<string>> */
    public array $lists = [];

    /** @var array<string, array<string, string>> */
    public array $hashes = [];

    /** @var array<string, array<string, float>> */
    public array $zsets = [];

    public function rPush(string $key, mixed ...$elements): \Redis|int|false
    {
        foreach ($elements as $element) {
            $this->lists[$key][] = (string) $element;
        }

        return count($this->lists[$key]);
    }

    public function lPop(string $key, int $count = 0): \Redis|array|string|bool
    {
        if (empty($this->lists[$key])) {
            return false;
        }

        return array_shift($this->lists[$key]);
    }

    public function lRange(string $key, int $start, int $end): \Redis|array|false
    {
        $list = $this->lists[$key] ?? [];

        return array_slice($list, $start, $end < 0 ? null : $end - $start + 1);
    }

    public function lRem(string $key, mixed $value, int $count = 0): \Redis|int|false
    {
        $removed = 0;

        foreach ($this->lists[$key] ?? [] as $index => $item) {
            if ($item === (string) $value && ($count === 0 || $removed < abs($count))) {
                unset($this->lists[$key][$index]);
                $removed++;
            }
        }

        if (isset($this->lists[$key])) {
            $this->lists[$key] = array_values($this->lists[$key]);
        }

        return $removed;
    }

    public function lLen(string $key): \Redis|int|false
    {
        return count($this->lists[$key] ?? []);
    }

    public function del(array|string $key, string ...$other_keys): \Redis|int|false
    {
        $count = 0;

        foreach (array_merge((array) $key, $other_keys) as $name) {
            if (isset($this->lists[$name]) || isset($this->hashes[$name]) || isset($this->zsets[$name])) {
                $count++;
            }

            unset($this->lists[$name], $this->hashes[$name], $this->zsets[$name]);
        }

        return $count;
    }

    public function keys(string $pattern)
    {
        $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';

        return array_values(array_filter(
            array_keys($this->lists + $this->hashes + $this->zsets),
            static fn (string $key): bool => (bool) preg_match($regex, $key)
        ));
    }

    public function hSet(string $key, mixed ...$fields_and_vals): \Redis|int|false
    {
        $this->hashes[$key][(string) $fields_and_vals[0]] = (string) $fields_and_vals[1];

        return 1;
    }

    public function hGet(string $key, string $member): mixed
    {
        return $this->hashes[$key][$member] ?? false;
    }

    public function hDel(string $key, string $field, string ...$other_fields): \Redis|int|false
    {
        $count = 0;

        foreach ([$field, ...$other_fields] as $name) {
            if (isset($this->hashes[$key][$name])) {
                unset($this->hashes[$key][$name]);
                $count++;
            }
        }

        return $count;
    }

    public function zAdd(string $key, array|float $score_or_options, mixed ...$more_scores_and_mems): \Redis|int|float|false
    {
        $this->zsets[$key][(string) $more_scores_and_mems[0]] = (float) $score_or_options;

        return 1;
    }

    public function zRem(mixed $key, mixed $member, mixed ...$other_members): \Redis|int|false
    {
        $count = 0;

        foreach ([$member, ...$other_members] as $name) {
            if (isset($this->zsets[$key][(string) $name])) {
                unset($this->zsets[$key][(string) $name]);
                $count++;
            }
        }

        return $count;
    }

    public function zCard(string $key): \Redis|int|false
    {
        return count($this->zsets[$key] ?? []);
    }

    public function zCount(string $key, int|string $start, int|string $end): \Redis|int|false
    {
        return count($this->zRangeByScore($key, (string) $start, (string) $end));
    }

    public function hLen(string $key): \Redis|int|false
    {
        return count($this->hashes[$key] ?? []);
    }

    public function zRangeByScore(string $key, string $start, string $end, array $options = []): \Redis|array|false
    {
        $max = $end === '+inf' ? INF : (float) $end;
        $min = $start === '-inf' ? -INF : (float) $start;

        $members = array_filter($this->zsets[$key] ?? [], static fn (float $score): bool => $score >= $min && $score <= $max);
        asort($members);

        return array_map('strval', array_keys($members));
    }

    public function set(string $key, mixed $value, mixed $options = null): \Redis|string|bool
    {
        return true;
    }
}
