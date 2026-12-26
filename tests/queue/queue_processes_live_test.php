<?php

namespace MUCRM\Tests\queue;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\core\config;
use MUCRM\engine\core\kernel;
use MUCRM\engine\database\connection;
use MUCRM\engine\queue\batch;
use MUCRM\engine\queue\failed_jobs;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\worker;
use MUCRM\engine\schema\blueprint;
use MUCRM\engine\schema\schema;
use MUCRM\engine\support\redis_connection;
use MUCRM\shared\jobs\worker_fixture\logged_job;
use MUCRM\Tests\support\live_database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/live_setup.php';

/**
 * A fila com vários processos PHP de verdade, no Redis e em cada banco: workers ao mesmo
 * tempo, worker morto no meio do job, job único, agendador em vários servidores e conexão
 * que cai.
 *
 * Redis com MUCRM_TEST_REDIS_HOST (usa o banco 11 e apaga só as chaves mucrm:queue* e
 * mucrm:cache:* que não existiam antes do teste); bancos com MUCRM_TEST_{MYSQL,PGSQL,SQLSRV}_DSN
 * (cria mucrm_t_audq_* e apaga no fim).
 */
class queue_processes_live_test extends TestCase
{
    use live_database {
        live_drivers as databases;
    }

    private const WORKERS = 5;

    private const CONFIG = ['system.app_key', 'system.debug', 'system.redis', 'system.queue', 'system.cache', 'system.database'];

    private string $store = '';

    private string $root = '';

    private string $basePathBefore = '';

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::CONFIG as $key) {
            $this->saved[$key] = config::get($key);
        }

        $this->basePathBefore = kernel::base_path();
        $this->root           = str_replace('\\', '/', sys_get_temp_dir()) . '/mucrm_queue_' . bin2hex(random_bytes(4));

        mkdir($this->root . '/storage/logs', 0777, true);
        mkdir($this->root . '/app/shared/jobs', 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->store === 'redis') {
            $keys = $this->redis_keys();

            if ($keys !== []) {
                redis_connection::client()->del($keys);
            }
        }

        queue::set_driver(null);
        batch::set_store(null);
        $this->live_drop();

        foreach ($this->saved as $key => $value) {
            config::set($key, $value);
        }

        cache_manager::use_array_stores(false);

        if (extension_loaded('redis')) {
            redis_connection::flush_for_test();
        }

        (new \ReflectionProperty(kernel::class, 'base_path'))->setValue(null, $this->basePathBefore);
        $this->remove_dir($this->root);
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['redis' => ['redis']] + self::databases();
    }

    private function use_store(string $store): void
    {
        if ($store === 'redis') {
            if (!extension_loaded('redis') || !getenv('MUCRM_TEST_REDIS_HOST')) {
                $this->markTestSkipped('Defina MUCRM_TEST_REDIS_HOST (e _PORT), com a extensão redis, para testar contra um Redis real.');
            }
        } else {
            $this->live_connect($store, 'audq');
        }

        live_setup($store, $this->database, $this->root);

        cache_manager::use_array_stores(false);
        batch::set_store(null);
        queue::set_driver(null);

        if ($store === 'redis') {
            // Com chaves de outra pessoa ali, o tearDown as apagaria: melhor não rodar.
            $this->assertSame([], $this->redis_keys(), 'O banco 11 do Redis de teste já está em uso.');
            $this->store = $store;

            return;
        }

        $this->store = $store;

        // As mesmas colunas das migrations da fila do skeleton.
        schema::create('queue_jobs', function (blueprint $table) {
            $table->id();
            $table->string('queue', 100)->default('default');
            $table->string('signature')->nullable()->unique();
            $table->long_text('payload');
            $table->integer('attempts')->default(0);
            $table->date_time('reserved_at')->nullable();
            $table->date_time('available_at');
            $table->date_time('created_at')->use_current();
            $table->long_text('last_error')->nullable();
            $table->index(['reserved_at', 'available_at']);
        });

        schema::create('queue_failed_jobs', function (blueprint $table) {
            $table->id();
            $table->string('queue', 100);
            $table->long_text('payload');
            $table->long_text('exception');
            $table->date_time('failed_at');
        });
    }

    /** @return list<string> */
    private function redis_keys(): array
    {
        $redis = redis_connection::client();

        return array_merge($redis->keys('mucrm:queue*') ?: [], $redis->keys('mucrm:cache:*') ?: []);
    }

    // ─── Vários workers ──────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_parallel_workers_run_every_job_once(string $store): void
    {
        $this->use_store($store);

        for ($i = 0; $i < 60; $i++) {
            queue::push(new logged_job(['name' => "pedido-{$i}"]));
        }

        $batch = queue::batch(array_map(static fn (int $i): logged_job => new logged_job(['name' => "nota-{$i}"]), range(0, 29)))
            ->then(new logged_job(['name' => 'publicar']))
            ->dispatch();

        for ($i = 0; $i < 5; $i++) {
            queue::chain([new logged_job(['name' => "cadeia-{$i}-a"]), new logged_job(['name' => "cadeia-{$i}-b"]), new logged_job(['name' => "cadeia-{$i}-c"])])->dispatch();
        }

        $this->run_processes('work', self::WORKERS);

        // Um worker sai quando não vê job livre; o último da cadeia pode ter entrado depois.
        $this->run_processes('work', 1);

        $names = $this->ran();

        $this->assertCount(60 + 30 + 1 + 15, $names);
        $this->assertSame($names, array_values(array_unique($names)), 'algum job rodou duas vezes');

        for ($i = 0; $i < 5; $i++) {
            $chain = array_filter($names, static fn (string $name): bool => str_starts_with($name, "cadeia-{$i}-"));

            $this->assertSame(["cadeia-{$i}-a", "cadeia-{$i}-b", "cadeia-{$i}-c"], array_values($chain));
        }

        $this->assertSame([30, 0, 0], [$batch->refresh()->finished(), $batch->pending(), $batch->failed()]);
        $this->assertGreaterThan(29, array_search('publicar', $names, true));
        $this->assertSame([], queue::driver()->stats());
        $this->assertSame(0, failed_jobs::count());
    }

    public function test_parallel_workers_on_a_redis_without_lmove(): void
    {
        $this->use_store('redis');

        for ($i = 0; $i < 100; $i++) {
            queue::push(new logged_job(['name' => "pedido-{$i}"]));
        }

        $this->run_processes('work_old', self::WORKERS);

        $names = $this->ran();
        $this->assertCount(100, $names);
        $this->assertCount(100, array_unique($names), 'algum job rodou duas vezes');
        $this->assertSame([], queue::driver()->stats());
    }

    // ─── Worker que morre ────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_job_that_crashes_the_worker_fails_after_its_tries(string $store): void
    {
        $this->use_store($store);
        queue::push(new logged_job(['name' => 'estoura', 'crash' => true]));

        for ($i = 0; $i < 2; $i++) {
            [$code, , $text] = $this->run_process('work');
            $this->assertSame(9, $code, $text);
            $this->expire_reservations();
        }

        [$code, , $text] = $this->run_process('work');

        $this->assertSame(0, $code, $text);
        $this->assertSame(['estoura', 'estoura'], $this->ran(), 'tries = 2');
        $this->assertSame(1, failed_jobs::count());
        $this->assertSame([], queue::driver()->stats());
    }

    #[DataProvider('stores')]
    public function test_job_of_a_killed_worker_runs_again(string $store): void
    {
        $this->use_store($store);
        queue::push(new logged_job(['name' => 'relatorio', 'first_sleep' => 30]));

        $process  = $this->start('work');
        $deadline = microtime(true) + 15;

        while ($this->ran() === [] && microtime(true) < $deadline) {
            usleep(50000);
        }

        $this->assertSame(['relatorio'], $this->ran());

        // SIGKILL no processo deste teste (no Windows, TerminateProcess): ele não avisa ninguém.
        proc_terminate($process[0], 9);
        $this->finish($process);

        $this->run_process('work');
        $this->assertSame(['relatorio'], $this->ran(), 'a reserva ainda vale');

        $this->expire_reservations();
        $this->run_process('work');

        $this->assertSame(['relatorio', 'relatorio'], $this->ran());
        $this->assertSame(0, failed_jobs::count());
        $this->assertSame([], queue::driver()->stats());
    }

    private function expire_reservations(): void
    {
        if ($this->store !== 'redis') {
            connection::get_instance()->exec("UPDATE queue_jobs SET reserved_at = '2020-01-01T00:00:00' WHERE reserved_at IS NOT NULL");

            return;
        }

        $redis = redis_connection::client();

        foreach ($redis->zRange('mucrm:queue:default:reserved_at', 0, -1) as $id) {
            $redis->zAdd('mucrm:queue:default:reserved_at', 1, $id);
        }
    }

    // ─── Só um ganha ─────────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_unique_job_pushed_by_many_processes_is_queued_once(string $store): void
    {
        $this->use_store($store);

        $pushed = array_sum(array_map(static fn (array $result): int => (int) $result[1], $this->run_processes('unique', 8)));

        $this->assertSame(20, $pushed);
        $this->assertSame(20, queue::driver()->stats()['default']['size']);
    }

    #[DataProvider('stores')]
    public function test_scheduler_on_many_servers_queues_the_task_once(string $store): void
    {
        $this->use_store($store);

        file_put_contents($this->root . '/app/shared/jobs/live_minute_job.php', <<<'PHP'
<?php
namespace MUCRM\shared\jobs;

class live_minute_job extends \MUCRM\engine\queue\job
{
    public function schedule(): ?string
    {
        return '* * * * *';
    }

    public function handle(): void
    {
    }
}
PHP);

        // Os oito precisam cair no mesmo minuto.
        if ((int) date('s') > 50) {
            sleep(61 - (int) date('s'));
        }

        $this->run_processes('schedule', 8);

        $this->assertSame(1, queue::driver()->stats()['default']['size']);
    }

    // ─── Conexão que cai ─────────────────────────────────────────────────────

    #[DataProvider('stores')]
    public function test_worker_goes_on_after_the_server_drops_the_connection(string $store): void
    {
        $this->use_store($store);
        $this->reopen();

        queue::push(new logged_job(['name' => 'antes']));
        queue::push(new logged_job(['name' => 'depois']));

        // Entre um job e outro: o worker abre outra conexão e segue.
        $this->kill_own_connection();
        (new worker(null, queue::driver()))->run();
        $this->assertSame(['antes', 'depois'], $this->ran());

        // Com o job já reservado: a devolução também abre outra.
        queue::push(new logged_job(['name' => 'terceiro']));
        $row = queue::driver()->reserve(null);
        $this->kill_own_connection();
        queue::driver()->release($row, 0, 'servidor reiniciou');
        (new worker(null, queue::driver()))->run();

        $this->assertSame(['antes', 'depois', 'terceiro'], $this->ran());
        $this->assertSame([], queue::driver()->stats());
        $this->assertSame(0, failed_jobs::count());
    }

    #[DataProvider('databases')]
    public function test_worker_stops_with_an_error_when_the_database_does_not_come_back(string $store): void
    {
        $this->use_store($store);
        $this->reopen();
        $this->kill_own_connection();

        // O ODBC do SQL Server refaz sozinho a conexão que caiu, com o servidor antigo.
        if ($store === 'sqlsrv') {
            connection::forget();
        }

        // O servidor não volta: a conexão nova aponta para uma porta onde não há ninguém.
        config::set("system.database.{$store}.connection.host", '127.0.0.1');
        config::set("system.database.{$store}.connection.port", '1');

        $this->expectException(\RuntimeException::class);

        (new worker(null, queue::driver()))->run();
    }

    /** Troca a conexão do teste pela que o framework abre sozinho, com a configuração. */
    private function reopen(): void
    {
        if ($this->store !== 'redis') {
            connection::forget();
        }
    }

    /** Derruba, pelo servidor, só a conexão que este teste abriu (pelo id dela). */
    private function kill_own_connection(): void
    {
        if ($this->store === 'redis') {
            $id    = (string) redis_connection::client()->rawCommand('CLIENT', 'ID');
            $other = new \Redis();
            $other->connect((string) getenv('MUCRM_TEST_REDIS_HOST'), (int) (getenv('MUCRM_TEST_REDIS_PORT') ?: 6379));
            $this->assertSame(1, $other->rawCommand('CLIENT', 'KILL', 'ID', $id));

            return;
        }

        $id = (int) connection::get_instance()->query(match ($this->store) {
            'mysql'  => 'SELECT CONNECTION_ID()',
            'pgsql'  => 'SELECT pg_backend_pid()',
            'sqlsrv' => 'SELECT @@SPID',
        })->fetchColumn();

        $this->liveAdmin->exec($this->store === 'pgsql' ? "SELECT pg_terminate_backend({$id})" : "KILL {$id}");
        usleep(200000);
    }

    // ─── Processos ───────────────────────────────────────────────────────────

    /** @return list<string> Nome de cada execução, na ordem em que aconteceram. */
    private function ran(): array
    {
        $lines = @file($this->root . '/ran.log', FILE_IGNORE_NEW_LINES) ?: [];

        return array_map(static fn (string $line): string => explode(' ', $line)[0], $lines);
    }

    /** @return array{0: resource, 1: array<int, resource>} */
    private function start(string $operation, float $startAt = 0): array
    {
        $command = [PHP_BINARY];

        // Extensão ligada só na linha de comando do PHPUnit (php -d extension=pdo_pgsql).
        if ($this->store === 'pgsql' && PHP_OS_FAMILY === 'Windows') {
            array_push($command, '-d', 'extension=pdo_pgsql', '-d', 'display_startup_errors=0');
        }

        array_push(
            $command,
            __DIR__ . '/fixtures/queue_process.php',
            $operation,
            $this->store,
            $this->database !== '' ? $this->database : '-',
            $this->root,
            sprintf('%.6f', $startAt)
        );

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * @param array{0: resource, 1: array<int, resource>} $started
     * @return array{0: int, 1: mixed, 2: string} [código de saída, resultado, texto da saída]
     */
    private function finish(array $started): array
    {
        [$process, $pipes] = $started;

        $text = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        array_map('fclose', $pipes);

        return [proc_close($process), json_decode($text, true), $text];
    }

    /** @return array{0: int, 1: mixed, 2: string} */
    private function run_process(string $operation): array
    {
        return $this->finish($this->start($operation));
    }

    /** @return list<array{0: int, 1: mixed, 2: string}> */
    private function run_processes(string $operation, int $count): array
    {
        $startAt = microtime(true) + 1;
        $started = array_map(fn (): array => $this->start($operation, $startAt), range(1, $count));
        $results = array_map($this->finish(...), $started);

        foreach ($results as [$code, , $text]) {
            $this->assertSame(0, $code, $text);
        }

        return $results;
    }

    private function remove_dir(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}
