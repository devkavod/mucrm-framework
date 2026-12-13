<?php

namespace MUCRM\Tests\queue;

use MUCRM\engine\core\config;
use MUCRM\engine\queue\failed_jobs;
use MUCRM\engine\queue\queue;
use MUCRM\engine\queue\redis_queue;
use MUCRM\engine\queue\worker;
use MUCRM\engine\support\redis_connection;
use MUCRM\shared\jobs\worker_fixture\recorded_job;
use MUCRM\shared\jobs\worker_fixture\worker_probe;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/worker_jobs.php';

/**
 * Fila Redis contra um Redis de verdade (os outros testes usam o fake_redis):
 * worker, job único, agendado, falha e retry, job abandonado e vários workers
 * pegando jobs da mesma fila ao mesmo tempo.
 *
 * Precisa de MUCRM_TEST_REDIS_HOST (e _PORT). Usa o banco 15 do Redis e apaga as
 * chaves mucrm:queue:* desse banco: aponte para um Redis de teste.
 */
class redis_queue_live_test extends TestCase
{
    private const DATABASE = 15;

    private const WORKERS = 8;

    private mixed $redisConfig = null;

    private mixed $appKey = null;

    private \Redis $redis;

    protected function setUp(): void
    {
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('A extensão redis não está carregada.');
        }

        if (!getenv('MUCRM_TEST_REDIS_HOST')) {
            $this->markTestSkipped('Defina MUCRM_TEST_REDIS_HOST (e _PORT) para testar contra um Redis real.');
        }

        $this->redisConfig = config::get('system.redis');
        $this->appKey      = config::get('system.app_key');

        if (!$this->appKey) {
            config::set('system.app_key', 'test-key-redis-queue-live');
        }

        config::set('system.redis.default', [
            'host'     => getenv('MUCRM_TEST_REDIS_HOST'),
            'port'     => $this->port(),
            'timeout'  => 5,
            'database' => self::DATABASE,
        ]);
        redis_connection::flush_for_test();

        $this->redis = redis_connection::client();
        $this->clear_queue_keys();

        worker_probe::reset();
        queue::set_driver(new redis_queue());
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            $this->clear_queue_keys();
            queue::set_driver(null);
            redis_connection::flush_for_test();
            config::set('system.redis', $this->redisConfig);
            config::set('system.app_key', $this->appKey);
            worker_probe::reset();
        }

        parent::tearDown();
    }

    public function test_worker_runs_every_pushed_job_and_leaves_nothing_behind(): void
    {
        foreach (['nota-1', 'nota-2', 'nota-3'] as $name) {
            $this->assertTrue(queue::push(new recorded_job(['name' => $name])));
        }

        $this->assertSame(3, queue::driver()->stats()['default']['size']);

        (new worker(null, queue::driver()))->run();

        $this->assertSame(['nota-1', 'nota-2', 'nota-3'], worker_probe::$finished);
        $this->assertSame([], queue::driver()->stats());
        $this->assertSame([], $this->redis->keys('mucrm:queue:*'));
    }

    public function test_unique_job_is_not_queued_twice_until_it_finishes(): void
    {
        $first         = new recorded_job(['name' => 'fechamento-mensal']);
        $first->unique = true;
        $again         = new recorded_job(['name' => 'fechamento-mensal']);
        $again->unique = true;

        $this->assertTrue(queue::push($first));
        $this->assertFalse(queue::push($again), 'O job único entrou duas vezes na fila.');

        (new worker(null, queue::driver()))->run();
        $this->assertSame(['fechamento-mensal'], worker_probe::$finished);

        // Terminou: a marca de único sai e o job pode entrar de novo.
        $this->assertTrue(queue::push($again));
    }

    public function test_delayed_job_waits_its_time(): void
    {
        $this->assertTrue(queue::push(new recorded_job(['name' => 'lembrete']), 2));

        $stats = queue::driver()->stats();
        $this->assertSame(0, $stats['default']['size']);
        $this->assertSame(1, $stats['default']['delayed']);
        $this->assertNull(queue::driver()->reserve('default'));

        sleep(3);

        $row = queue::driver()->reserve('default');
        $this->assertNotNull($row);
        $this->assertSame(1, $row->attempts);
    }

    public function test_released_job_comes_back_with_its_attempts(): void
    {
        queue::push(new recorded_job(['name' => 'cobranca']));

        $driver = queue::driver();
        $row    = $driver->reserve('default');
        $this->assertSame(1, $row->attempts);
        $this->assertSame(1, $driver->stats()['default']['reserved']);

        $driver->release($row, 0, 'gateway fora do ar');

        $again = $driver->reserve('default');
        $this->assertSame($row->id, $again->id);
        $this->assertSame(2, $again->attempts);
    }

    public function test_failed_job_goes_to_the_failed_list_and_runs_after_retry(): void
    {
        worker_probe::$broken = true;
        queue::push(new recorded_job(['name' => 'nfe-123', 'fail_while_broken' => true]));

        (new worker(null, queue::driver()))->run();

        $this->assertSame(['nfe-123'], worker_probe::$ran);
        $this->assertSame([], worker_probe::$finished);
        $this->assertSame(1, failed_jobs::count());

        // Defeito corrigido: o retry devolve o job à fila e o worker termina.
        worker_probe::$broken = false;
        $this->assertTrue(failed_jobs::retry(failed_jobs::all()[0]['id']));

        (new worker(null, queue::driver()))->run();

        $this->assertSame(['nfe-123'], worker_probe::$finished);
        $this->assertSame(0, failed_jobs::count());
    }

    public function test_abandoned_job_is_picked_up_again(): void
    {
        queue::push(new recorded_job(['name' => 'relatorio']));

        $driver = queue::driver();
        $row    = $driver->reserve('default');
        $this->assertNull($driver->reserve('default'));

        // Worker morreu há 2 minutos sem terminar o job.
        $this->redis->zAdd('mucrm:queue:default:reserved_at', (float) (time() - 120), (string) $row->id);

        $again = $driver->reserve('default');
        $this->assertNotNull($again);
        $this->assertSame($row->id, $again->id);
    }

    public function test_parallel_workers_take_each_job_once(): void
    {
        for ($i = 0; $i < 200; $i++) {
            queue::push(new recorded_job(['name' => "pedido-{$i}"]));
        }

        $pushed = $this->ids_in_ready_list();
        $taken  = $this->run_workers();

        sort($pushed);
        sort($taken);

        $this->assertCount(200, $pushed);
        $this->assertSame($pushed, $taken, 'Algum job foi pego duas vezes ou se perdeu.');
        $this->assertSame([], queue::driver()->stats());
    }

    public function test_parallel_workers_recover_each_abandoned_job_once(): void
    {
        for ($i = 0; $i < 60; $i++) {
            queue::push(new recorded_job(['name' => "fatura-{$i}"]));
        }

        $pushed = $this->ids_in_ready_list();
        $driver = queue::driver();

        // Um worker pegou tudo e morreu: todos os jobs ficaram reservados há 2 minutos.
        // (Primeiro reserva tudo; atrasar no meio faria o próprio reserve devolvê-los.)
        $reserved = [];

        while (($row = $driver->reserve('default')) !== null) {
            $reserved[] = (string) $row->id;
        }

        $this->assertCount(60, $reserved);

        foreach ($reserved as $id) {
            $this->redis->zAdd('mucrm:queue:default:reserved_at', (float) (time() - 120), $id);
        }

        $taken = $this->run_workers();

        sort($pushed);
        sort($taken);

        $this->assertSame($pushed, $taken, 'Um job abandonado voltou para a fila mais de uma vez.');
        $this->assertSame([], queue::driver()->stats());
    }

    /**
     * Sobe os workers em processos separados, todos começando juntos, e junta os
     * ids que cada um pegou.
     *
     * @return list<string>
     */
    private function run_workers(): array
    {
        $startAt = microtime(true) + 1.5;
        $script  = __DIR__ . '/fixtures/redis_queue_hammer.php';
        $procs   = [];

        for ($i = 0; $i < self::WORKERS; $i++) {
            $command = [PHP_BINARY, $script, 'default', sprintf('%.6f', $startAt),
                (string) getenv('MUCRM_TEST_REDIS_HOST'), (string) $this->port(), (string) self::DATABASE];

            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            $procs[] = [$process, $pipes];
        }

        $taken = [];

        foreach ($procs as [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            $ids = json_decode((string) $out, true);
            $this->assertIsArray($ids, "Worker sem resposta: {$out} {$err}");
            array_push($taken, ...$ids);
        }

        return $taken;
    }

    /** @return list<string> */
    private function ids_in_ready_list(): array
    {
        $ids = [];

        foreach ($this->redis->lRange('mucrm:queue:default', 0, -1) as $raw) {
            $ids[] = (string) json_decode($raw, true)['id'];
        }

        return $ids;
    }

    private function clear_queue_keys(): void
    {
        $keys = $this->redis->keys('mucrm:queue:*');

        if (is_array($keys) && $keys !== []) {
            $this->redis->del($keys);
        }
    }

    private function port(): int
    {
        return (int) (getenv('MUCRM_TEST_REDIS_PORT') ?: 6379);
    }
}
