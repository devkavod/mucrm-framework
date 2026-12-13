<?php

namespace MUCRM\Tests\cache;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\file_cache;
use MUCRM\engine\cache\redis_cache;
use MUCRM\engine\cache\store;
use MUCRM\engine\core\config;
use MUCRM\engine\core\kernel;
use MUCRM\engine\queue\batch;
use MUCRM\engine\support\redis_connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Concorrência de verdade no cache: vários processos PHP batendo na mesma chave
 * no mesmo instante, no driver de arquivo e no Redis.
 *
 *  - add_seconds é a trava da idempotência, do agendador e das métricas: só um
 *    processo pode ganhar.
 *  - increment_seconds é o contador do rate_limiter (login, throttle): nenhuma
 *    tentativa pode se perder.
 *  - batch::record_finished é a contagem do lote: com vários workers, nenhum job
 *    pode sumir da conta.
 *
 * Redis com MUCRM_TEST_REDIS_HOST (e _PORT).
 */
class cache_concurrency_test extends TestCase
{
    private const PROCESSES = 8;

    private string $root = '';

    private string $basePathBefore = '';

    private mixed $cacheConfig = null;

    private mixed $redisConfig = null;

    protected function setUp(): void
    {
        $this->root           = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mucrm_conc_' . bin2hex(random_bytes(4));
        $this->basePathBefore = kernel::base_path();
        $this->cacheConfig    = config::get('system.cache');
        $this->redisConfig    = config::get('system.redis');

        mkdir($this->root . '/storage/framework/cache', 0777, true);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(kernel::class, 'base_path'))->setValue(null, $this->basePathBefore);
        config::set('system.cache', $this->cacheConfig);
        config::set('system.redis', $this->redisConfig);
        cache_manager::use_array_stores(false);
        batch::set_store(null);

        if (extension_loaded('redis')) {
            redis_connection::flush_for_test();
        }

        $this->remove_dir($this->root);
    }

    /** @return array<string, array{0: string}> */
    public static function drivers(): array
    {
        return ['file' => ['file'], 'redis' => ['redis']];
    }

    #[DataProvider('drivers')]
    public function test_only_one_process_gets_the_lock(string $driver): void
    {
        $store = $this->use_driver($driver);

        // Várias travas seguidas (a corrida aparece só às vezes). Toda trava tem ao menos
        // um ganhador, então o total de vitórias só bate com o número de travas se
        // nenhuma delas teve dois donos.
        $rounds  = 30;
        $key     = 'trava-' . bin2hex(random_bytes(3));
        $results = $this->hammer($driver, 'add', $key, $rounds);
        $wins    = array_sum(array_column($results, 'wins'));

        $this->assertSame($rounds, $wins, "{$wins} vitórias em {$rounds} travas: alguma trava teve mais de um dono.");

        for ($i = 0; $i < $rounds; $i++) {
            $store->forget("{$key}-{$i}");
        }
    }

    #[DataProvider('drivers')]
    public function test_counter_does_not_lose_increments(string $driver): void
    {
        $store   = $this->use_driver($driver);
        $key     = 'login:' . bin2hex(random_bytes(3));
        $results = $this->hammer($driver, 'increment', $key, 150);

        $this->assertSame(self::PROCESSES * 150, (int) $store->get($key));
        $this->assertSame(self::PROCESSES * 150, max(array_column($results, 'last')));
    }

    #[DataProvider('drivers')]
    public function test_batch_counts_every_finished_job(string $driver): void
    {
        $this->use_driver($driver);
        batch::set_store(cache_manager::store('queue_batch'));

        $id = 'lote-' . bin2hex(random_bytes(3));
        batch::create($id, 'Notas fiscais', self::PROCESSES * 25);

        $this->hammer($driver, 'batch', $id, 25);

        $found = batch::find($id);

        $this->assertNotNull($found);
        $this->assertSame(self::PROCESSES * 25, $found->finished(), 'Algum job terminado sumiu da conta do lote.');
        $this->assertSame(0, $found->pending());
        $this->assertSame(0, $found->failed());
    }

    private function use_driver(string $driver): store
    {
        (new \ReflectionProperty(kernel::class, 'base_path'))->setValue(null, str_replace('\\', '/', $this->root));
        cache_manager::use_array_stores(false);

        if ($driver === 'redis') {
            if (!extension_loaded('redis')) {
                $this->markTestSkipped('A extensão redis não está carregada.');
            }

            if (!getenv('MUCRM_TEST_REDIS_HOST')) {
                $this->markTestSkipped('Defina MUCRM_TEST_REDIS_HOST (e _PORT) para testar contra um Redis real.');
            }

            config::set('system.redis.default', ['host' => getenv('MUCRM_TEST_REDIS_HOST'), 'port' => (int) (getenv('MUCRM_TEST_REDIS_PORT') ?: 6379), 'timeout' => 5]);
            redis_connection::flush_for_test();
        }

        config::set('system.cache.default', $driver);

        $store = cache_manager::store('hammer');
        $this->assertInstanceOf($driver === 'redis' ? redis_cache::class : file_cache::class, $store);

        return $store;
    }

    /**
     * Sobe os processos, todos começando no mesmo instante, e junta o que cada um disse.
     *
     * @return list<array{wins: int, last: int}>
     */
    private function hammer(string $driver, string $operation, string $key, int $times): array
    {
        $startAt = microtime(true) + 1.5;
        $script  = __DIR__ . '/fixtures/cache_hammer.php';
        $procs   = [];

        for ($i = 0; $i < self::PROCESSES; $i++) {
            $command = [PHP_BINARY, $script, $driver, $operation, $key, (string) $times, sprintf('%.6f', $startAt), $this->root,
                (string) (getenv('MUCRM_TEST_REDIS_HOST') ?: '127.0.0.1'), (string) (getenv('MUCRM_TEST_REDIS_PORT') ?: '6379')];

            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            $procs[] = [$process, $pipes];
        }

        $results = [];

        foreach ($procs as [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            $decoded = json_decode((string) $out, true);
            $this->assertIsArray($decoded, "Processo sem resposta: {$out} {$err}");
            $results[] = $decoded;
        }

        return $results;
    }

    private function remove_dir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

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
