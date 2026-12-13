<?php

namespace MUCRM\Tests\cache;

use MUCRM\engine\cache\file_cache;
use MUCRM\engine\cache\redis_cache;
use MUCRM\engine\cache\store;
use MUCRM\engine\core\config;
use MUCRM\engine\core\kernel;
use MUCRM\engine\support\rate_limiter;
use MUCRM\engine\support\redis_connection;
use MUCRM\engine\support\redis_session_handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Cache, rate_limiter, sessão e conexão contra um Redis de verdade. O contrato do
 * store roda nos dois drivers (arquivo e Redis): o mesmo código da aplicação tem que
 * se comportar igual trocando só o system.cache.default.
 *
 * Precisa de MUCRM_TEST_REDIS_HOST (e _PORT). Usa o banco 14 do Redis e apaga só as
 * chaves que o próprio teste criou.
 */
class redis_live_test extends TestCase
{
    private const DATABASE = 14;

    private string $root = '';

    private string $basePathBefore = '';

    private mixed $redisConfig = null;

    private string $namespace = '';

    protected function setUp(): void
    {
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('A extensão redis não está carregada.');
        }

        if (!getenv('MUCRM_TEST_REDIS_HOST')) {
            $this->markTestSkipped('Defina MUCRM_TEST_REDIS_HOST (e _PORT) para testar contra um Redis real.');
        }

        $this->redisConfig    = config::get('system.redis');
        $this->basePathBefore = kernel::base_path();
        $this->namespace      = 'live_' . bin2hex(random_bytes(4));
        $this->root           = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mucrm_redis_live_' . bin2hex(random_bytes(4));

        mkdir($this->root . '/storage/framework/cache', 0777, true);
        (new \ReflectionProperty(kernel::class, 'base_path'))->setValue(null, str_replace('\\', '/', $this->root));

        config::set('system.redis.default', $this->connection(['database' => self::DATABASE]));
        redis_connection::flush_for_test();
    }

    protected function tearDown(): void
    {
        if ($this->root === '') {
            parent::tearDown();

            return;
        }

        $redis = redis_connection::client();
        $keys  = $redis->keys("mucrm:cache:{$this->namespace}*");
        $keys  = array_merge(is_array($keys) ? $keys : [], (array) $redis->keys("mucrm:session:{$this->namespace}*"));

        if ($keys !== []) {
            $redis->del($keys);
        }

        redis_connection::flush_for_test();
        config::set('system.redis', $this->redisConfig);
        (new \ReflectionProperty(kernel::class, 'base_path'))->setValue(null, $this->basePathBefore);
        $this->remove_dir($this->root);

        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function drivers(): array
    {
        return ['file' => ['file'], 'redis' => ['redis']];
    }

    // ─── Contrato do store nos dois drivers ──────────────────────────────────

    #[DataProvider('drivers')]
    public function test_values_come_back_the_same(string $driver): void
    {
        $store  = $this->store($driver);
        $values = [
            'texto'   => 'Pedido nº 1.234 — São Paulo',
            'inteiro' => 42,
            'decimal' => 19.9,
            'falso'   => false,
            'zero'    => 0,
            'lista'   => [1, 2, 3],
            'cliente' => ['nome' => 'Ana', 'limite' => 5000.5, 'tags' => ['vip'], 'ativo' => true],
        ];

        foreach ($values as $key => $value) {
            $store->set_seconds($key, $value, 60);
        }

        foreach ($values as $key => $value) {
            $this->assertSame($value, $store->get($key), "Valor de {$key} voltou diferente no driver {$driver}.");
        }

        $this->assertNull($store->get('nunca-gravada'));
    }

    #[DataProvider('drivers')]
    public function test_forget_remember_and_add(string $driver): void
    {
        $store = $this->store($driver);

        $store->set_seconds('relatorio', 'v1', 60);
        $store->forget('relatorio');
        $this->assertNull($store->get('relatorio'));

        $calls  = 0;
        $loader = function () use (&$calls): string {
            $calls++;

            return 'calculado';
        };

        $this->assertSame('calculado', $store->remember('total', 1, $loader));
        $this->assertSame('calculado', $store->remember('total', 1, $loader));
        $this->assertSame(1, $calls, 'remember() rodou o callback com o valor já no cache.');

        $this->assertTrue($store->add_seconds('trava', 'a', 60));
        $this->assertFalse($store->add_seconds('trava', 'b', 60));
        $this->assertSame('a', $store->get('trava'), 'add_seconds() sobrescreveu a chave existente.');

        $store->forget('trava');
        $this->assertTrue($store->add_seconds('trava', 'c', 60));
    }

    #[DataProvider('drivers')]
    public function test_keys_expire_and_counter_restarts(string $driver): void
    {
        $store = $this->store($driver);

        $store->set_seconds('curta', 'some', 1);
        $this->assertTrue($store->add_seconds('trava-curta', 'x', 1));
        $this->assertSame(1, $store->increment_seconds('tentativas', 1));
        $this->assertSame(2, $store->increment_seconds('tentativas', 1));

        sleep(2);

        $this->assertNull($store->get('curta'));
        $this->assertTrue($store->add_seconds('trava-curta', 'y', 60), 'A trava vencida não liberou.');
        $this->assertSame(1, $store->increment_seconds('tentativas', 60), 'O contador vencido não recomeçou.');
    }

    #[DataProvider('drivers')]
    public function test_namespaces_do_not_mix(string $driver): void
    {
        $sales   = $this->store($driver, '_vendas');
        $billing = $this->store($driver, '_faturas');

        $sales->set_seconds('total', 100, 60);
        $billing->set_seconds('total', 200, 60);

        $this->assertSame(100, $sales->get('total'));
        $this->assertSame(200, $billing->get('total'));
    }

    #[DataProvider('drivers')]
    public function test_rate_limiter_blocks_and_releases(string $driver): void
    {
        $limiter = new rate_limiter($this->store($driver));
        $key     = 'login:ana@empresa.com.br';

        for ($i = 1; $i <= 5; $i++) {
            $this->assertFalse($limiter->too_many_attempts($key, 5));
            $this->assertSame($i, $limiter->hit($key, 60));
        }

        $this->assertTrue($limiter->too_many_attempts($key, 5));
        $this->assertGreaterThan(55, $limiter->available_in($key));

        $limiter->clear($key);
        $this->assertFalse($limiter->too_many_attempts($key, 5));
        $this->assertSame(0, $limiter->available_in($key));
    }

    // ─── Só Redis ────────────────────────────────────────────────────────────

    public function test_redis_keys_carry_the_ttl(): void
    {
        $this->store('redis')->set_seconds('sessao-api', 'x', 300);

        $ttl = redis_connection::client()->ttl("mucrm:cache:{$this->namespace}:sessao-api");

        $this->assertGreaterThan(290, $ttl, 'A chave ficou sem TTL no Redis e nunca sairia da memória.');
        $this->assertLessThanOrEqual(300, $ttl);
    }

    public function test_session_handler_round_trip(): void
    {
        $handler = new redis_session_handler('default', 600);
        $id      = $this->namespace . 'sess';

        $this->assertTrue($handler->open('', 'MUCRMSESSID'));
        $this->assertSame('', $handler->read($id));

        $this->assertTrue($handler->write($id, 'user_id|i:7;carrinho|a:1:{i:0;s:3:"NF1";}'));
        $this->assertSame('user_id|i:7;carrinho|a:1:{i:0;s:3:"NF1";}', $handler->read($id));

        $ttl = redis_connection::client()->ttl("mucrm:session:{$id}");
        $this->assertGreaterThan(590, $ttl);

        $this->assertTrue($handler->destroy($id));
        $this->assertSame('', $handler->read($id));
        $this->assertTrue($handler->close());
    }

    public function test_database_option_keeps_data_apart(): void
    {
        config::set('system.redis.outro_banco', $this->connection(['database' => self::DATABASE - 1]));

        $here  = redis_connection::client();
        $other = redis_connection::client('outro_banco');
        $key   = "mucrm:cache:{$this->namespace}:isolado";

        $here->set($key, 'banco-14');

        try {
            $this->assertFalse($other->get($key), 'O mesmo dado apareceu em dois bancos do Redis.');
        } finally {
            $here->del($key);
        }
    }

    public function test_missing_database_fails_instead_of_writing_to_database_zero(): void
    {
        config::set('system.redis.banco_inexistente', $this->connection(['database' => 9999]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('não tem o banco 9999');

        redis_connection::client('banco_inexistente');
    }

    public function test_wrong_password_fails_with_the_server_name(): void
    {
        // O Redis de teste não tem senha: qualquer AUTH é recusado.
        config::set('system.redis.senha_errada', $this->connection(['password' => 'senha-errada']));

        try {
            redis_connection::client('senha_errada');
            $this->fail('A conexão com senha recusada não falhou.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('recusou a senha', $e->getMessage());
            $this->assertStringContainsString((string) getenv('MUCRM_TEST_REDIS_HOST'), $e->getMessage());
            $this->assertStringNotContainsString('senha-errada', $e->getMessage(), 'A senha vazou na mensagem.');
        }
    }

    // ─── Apoio ───────────────────────────────────────────────────────────────

    private function store(string $driver, string $suffix = ''): store
    {
        $namespace = $this->namespace . $suffix;

        return $driver === 'redis' ? new redis_cache($namespace) : new file_cache($namespace);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function connection(array $extra = []): array
    {
        return [
            'host'    => getenv('MUCRM_TEST_REDIS_HOST'),
            'port'    => (int) (getenv('MUCRM_TEST_REDIS_PORT') ?: 6379),
            'timeout' => 5,
        ] + $extra;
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
