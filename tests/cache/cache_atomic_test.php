<?php

namespace MUCRM\Tests\cache;

use MUCRM\engine\cache\array_cache;
use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\file_cache;
use MUCRM\engine\cache\redis_cache;
use MUCRM\engine\cache\releases_locks;
use MUCRM\engine\cache\store;
use MUCRM\engine\console\cache_prune_command;
use MUCRM\engine\console\output;
use MUCRM\engine\core\config;
use MUCRM\engine\core\kernel;
use MUCRM\engine\support\redis_connection;
use MUCRM\engine\telemetry\metrics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * O que o cache garante com vários processos (trava solta só pelo dono, contador, métricas,
 * limpeza dos vencidos), o que ele faz com um valor que não vira JSON, e os valores
 * gravados pela 3.49.
 *
 * Redis com MUCRM_TEST_REDIS_HOST (e _PORT): usa o banco 10 e apaga só as chaves de
 * mucrm:cache:atomic:* e mucrm:cache:metrics:*.
 */
class cache_atomic_test extends TestCase
{
    private const PROCESSES = 6;

    private string $root = '';

    private string $basePathBefore = '';

    private string $driver = '';

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->root           = str_replace('\\', '/', sys_get_temp_dir()) . '/mucrm_atomic_' . bin2hex(random_bytes(4));
        $this->basePathBefore = kernel::base_path();

        foreach (['system.cache', 'system.redis'] as $key) {
            $this->saved[$key] = config::get($key);
        }

        mkdir($this->root . '/storage/framework/cache', 0777, true);
        (new \ReflectionProperty(kernel::class, 'base_path'))->setValue(null, $this->root);
    }

    protected function tearDown(): void
    {
        if ($this->driver === 'redis') {
            $this->clear_redis();
        }

        metrics::enable(null);
        cache_manager::use_array_stores(false);
        (new \ReflectionProperty(kernel::class, 'base_path'))->setValue(null, $this->basePathBefore);

        foreach ($this->saved as $key => $value) {
            config::set($key, $value);
        }

        if (extension_loaded('redis')) {
            redis_connection::flush_for_test();
        }

        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($this->root);
    }

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['file' => ['file'], 'redis' => ['redis']];
    }

    private function use_driver(string $driver): store&releases_locks
    {
        if ($driver === 'redis') {
            if (!extension_loaded('redis') || !getenv('MUCRM_TEST_REDIS_HOST')) {
                $this->markTestSkipped('Defina MUCRM_TEST_REDIS_HOST (e _PORT), com a extensão redis, para testar contra um Redis real.');
            }

            config::set('system.redis.default', ['host' => getenv('MUCRM_TEST_REDIS_HOST'), 'port' => (int) (getenv('MUCRM_TEST_REDIS_PORT') ?: 6379), 'timeout' => 5, 'database' => 10]);
            redis_connection::flush_for_test();
            $this->driver = $driver;
            $this->clear_redis();
        }

        config::set('system.cache.default', $driver);
        cache_manager::use_array_stores(false);

        $store = cache_manager::store('atomic');
        $this->assertInstanceOf($driver === 'redis' ? redis_cache::class : file_cache::class, $store);

        return $store;
    }

    private function clear_redis(): void
    {
        $redis = redis_connection::client();
        $keys  = array_merge($redis->keys('mucrm:cache:atomic:*') ?: [], $redis->keys('mucrm:cache:metrics:*') ?: []);

        if ($keys !== []) {
            $redis->del($keys);
        }
    }

    /**
     * @param array<string, int> $operations operação => quantos processos
     */
    private function run_processes(string $driver, array $operations, int $times): void
    {
        $startAt = sprintf('%.6f', microtime(true) + 1);
        $started = [];

        foreach ($operations as $operation => $count) {
            for ($i = 0; $i < $count; $i++) {
                $process = proc_open(
                    [PHP_BINARY, __DIR__ . '/fixtures/cache_atomic_process.php', $driver, $operation, (string) $times, $startAt, $this->root],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes
                );
                $this->assertIsResource($process);
                $started[] = [$process, $pipes];
            }
        }

        foreach ($started as [$process, $pipes]) {
            $text = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            array_map('fclose', $pipes);
            $this->assertSame(0, proc_close($process), $text);
            $this->assertSame('ok', $text);
        }
    }

    // ─── Travas ──────────────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_lock_protects_a_read_and_write(string $driver): void
    {
        $store = $this->use_driver($driver);

        $this->run_processes($driver, ['lock' => self::PROCESSES], 25);

        $this->assertSame(self::PROCESSES * 25, $store->get('total'));
        $this->assertNull($store->get('lock'));
    }

    /** @return array<string, array{string}> */
    public static function all_stores(): array
    {
        return self::drivers() + ['array' => ['array']];
    }

    #[DataProvider('all_stores')]
    public function test_only_the_owner_releases_the_lock(string $driver): void
    {
        $store = $driver === 'array' ? new array_cache('atomic') : $this->use_driver($driver);

        $this->assertFalse($store->forget_if('lock', 'ana'), 'não havia trava');

        $this->assertTrue($store->add_seconds('lock', 'ana', 30));
        $this->assertFalse($store->forget_if('lock', 'bia'));
        $this->assertFalse($store->add_seconds('lock', 'bia', 30), 'a trava da ana saiu pela mão de outro');

        $this->assertTrue($store->forget_if('lock', 'ana'));
        $this->assertTrue($store->add_seconds('lock', 'bia', 30));
    }

    // ─── Contador ────────────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_counter_written_by_3_49_goes_on_without_losing_a_hit(string $driver): void
    {
        $store = $this->use_driver($driver);
        $this->write_3_49($driver, 'hits', 7);

        $this->run_processes($driver, ['increment' => self::PROCESSES], 40);

        $this->assertSame(7 + self::PROCESSES * 40, $store->get('hits'));
    }

    #[DataProvider('drivers')]
    public function test_values_written_by_3_49_are_read(string $driver): void
    {
        $store = $this->use_driver($driver);

        $this->write_3_49($driver, 'customer', ['id' => 7, 'name' => 'Conceição', 'rate' => 5.5]);
        $this->write_3_49($driver, 'lock', 1);

        $this->assertSame(['id' => 7, 'name' => 'Conceição', 'rate' => 5.5], $store->get('customer'));
        $this->assertFalse($store->add_seconds('lock', 1, 30), 'trava pega antes da atualização');
    }

    /** O formato que a 3.49.1 grava. */
    private function write_3_49(string $driver, string $key, mixed $value): void
    {
        $json = json_encode(['expires' => time() + 60, 'content' => $value]);

        if ($driver === 'redis') {
            redis_connection::client()->setex('mucrm:cache:atomic:' . $key, 60, $json);

            return;
        }

        file_put_contents($this->root . '/storage/framework/cache/atomic/' . md5($key) . '.cache', $json);
    }

    #[DataProvider('drivers')]
    public function test_counter_expires(string $driver): void
    {
        $store = $this->use_driver($driver);

        $this->assertSame(1, $store->increment_seconds('hits', 1));
        $this->assertSame(2, $store->increment_seconds('hits', 1));
        sleep(3);
        $this->assertNull($store->get('hits'));
        $this->assertSame(1, $store->increment_seconds('hits', 1));
    }

    // ─── Valores ─────────────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_value_that_cannot_be_stored_is_an_error_and_keeps_the_old_one(string $driver): void
    {
        $store = $this->use_driver($driver);
        $store->set('logo', 'antigo');

        try {
            $store->set('logo', "\xFF\xD8\xFF");
            $this->fail('gravou um valor que não vira JSON');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('logo', $e->getMessage());
        }

        $this->assertSame('antigo', $store->get('logo'));
    }

    #[DataProvider('drivers')]
    public function test_remember_returns_a_value_that_cannot_be_stored(string $driver): void
    {
        $store = $this->use_driver($driver);

        $this->assertSame("\xFF\xD8", $store->remember('thumb', 5, static fn (): string => "\xFF\xD8"));
        $this->assertNull($store->get('thumb'));
    }

    #[DataProvider('drivers')]
    public function test_float_stays_a_float(string $driver): void
    {
        $store = $this->use_driver($driver);
        $store->set('rate', 5.0);

        $this->assertSame(5.0, $store->get('rate'));
    }

    // ─── Vencidos ────────────────────────────────────────────────────────────

    public function test_prune_deletes_only_what_expired(): void
    {
        $store = $this->use_driver('file');
        $dir   = $this->root . '/storage/framework/cache/atomic/';

        $store->set('current', 'fica');
        $store->set('gone', 'x');
        $store->forget('gone');
        file_put_contents($dir . md5('old') . '.cache', json_encode(['expires' => time() - 3600, 'content' => 1]));
        file_put_contents($dir . md5('just') . '.cache', json_encode(['expires' => time() - 5, 'content' => 1]));

        $out = output::buffer();
        $this->assertSame(0, (new cache_prune_command())->handle(['mucrm', 'cache:prune'], $out));

        $this->assertSame('Expired cache files deleted: 2.', $out->lines()[0]['text']);
        $this->assertSame('fica', $store->get('current'));
        $this->assertFileDoesNotExist($dir . md5('old') . '.cache');
        $this->assertFileDoesNotExist($dir . md5('gone') . '.cache');
        $this->assertFileExists($dir . md5('just') . '.cache', 'acabou de vencer: pode estar em uso');
    }

    public function test_prune_while_others_write_loses_nothing(): void
    {
        $store = $this->use_driver('file');

        // forget_if() deixa o arquivo da trava vencido: o prune o apaga no meio da disputa.
        $this->run_processes('file', ['lock' => 4, 'increment' => 2, 'prune' => 2], 40);

        $this->assertSame(160, $store->get('total'));
        $this->assertSame(80, $store->get('hits'));
    }

    public function test_many_prunes_at_once_do_not_delete_a_new_file(): void
    {
        $store = $this->use_driver('file');

        // Dois prunes abrem o mesmo arquivo vencido: o segundo não pode apagar o que nasceu no lugar.
        $this->run_processes('file', ['lock' => 4, 'prune' => 6], 150);

        $this->assertSame(600, $store->get('total'));
    }

    // ─── Métricas ────────────────────────────────────────────────────────────

    #[DataProvider('drivers')]
    public function test_metrics_of_many_processes_add_up(string $driver): void
    {
        $this->use_driver($driver);

        $this->run_processes($driver, ['metrics' => self::PROCESSES], 25);

        $data  = metrics::snapshot();
        $total = self::PROCESSES * 25;

        $this->assertSame((float) $total, (float) $data['counters']['orders_total{channel="site"}']['value']);
        $this->assertSame(['channel' => 'site'], $data['counters']['orders_total{channel="site"}']['labels']);
        $this->assertSame($total, $data['histograms']['order_ms']['count']);
        $this->assertSame($total, $data['histograms']['order_ms']['buckets']['25']);
        $this->assertSame(0, $data['histograms']['order_ms']['buckets']['10']);
        $this->assertEqualsWithDelta(20.0 * $total, $data['histograms']['order_ms']['sum'], 0.001);
        $this->assertStringContainsString("order_ms_bucket{le=\"25\"} {$total}\n", metrics::render());

        metrics::reset();
        $this->assertSame([], metrics::snapshot()['counters']);
    }

    #[DataProvider('drivers')]
    public function test_gauge_and_label_with_broken_text(string $driver): void
    {
        $this->use_driver($driver);
        metrics::enable(true);

        metrics::gauge('open_carts', 10);
        metrics::flush();
        metrics::gauge('open_carts', 7);
        metrics::increment('hits_total', ['path' => "/a|b\xFF"]);
        metrics::flush();

        $this->assertSame(7.0, (float) metrics::snapshot()['gauges']['open_carts']['value']);
        $this->assertStringContainsString('hits_total{path="/a|b?"} 1', metrics::render());
    }
}
