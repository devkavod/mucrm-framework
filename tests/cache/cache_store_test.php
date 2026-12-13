<?php

namespace MUCRM\Tests\cache;

use MUCRM\engine\cache\cache_manager;
use MUCRM\engine\cache\file_cache;
use MUCRM\engine\cache\store;
use MUCRM\engine\support\rate_limiter;
use PHPUnit\Framework\TestCase;

/**
 * Store de cache (file) e rate_limiter injetável — contrato do 3.11.0.
 */
class cache_store_test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        cache_manager::flush_for_test();
    }

    protected function tearDown(): void
    {
        cache_manager::flush_for_test();
        parent::tearDown();
    }

    public function test_file_cache_implements_store(): void
    {
        $store = cache_manager::store('phpunit_store');
        $this->assertInstanceOf(store::class, $store);
        $this->assertInstanceOf(file_cache::class, $store);

        $store->set_seconds('k', 'v', 30);
        $this->assertSame('v', $store->get('k'));
        $store->forget('k');
        $this->assertNull($store->get('k'));
    }

    public function test_helper_cache_returns_store(): void
    {
        $this->assertInstanceOf(store::class, cache());
    }

    public function test_rate_limiter_uses_injected_store(): void
    {
        $store = new file_cache('phpunit_limiter');
        $store->forget('login:1');
        $store->forget('login:1:timer');

        $limiter = new rate_limiter($store);

        $this->assertFalse($limiter->too_many_attempts('login:1', 2));
        $this->assertSame(1, $limiter->hit('login:1', 60));
        $this->assertSame(2, $limiter->hit('login:1', 60));
        $this->assertTrue($limiter->too_many_attempts('login:1', 2));

        $limiter->clear('login:1');
        $this->assertFalse($limiter->too_many_attempts('login:1', 2));
    }

    public function test_redis_connection_fails_without_extension_or_server(): void
    {
        $this->expectException(\RuntimeException::class);

        if (!extension_loaded('redis')) {
            $this->expectExceptionMessage('ext-redis');

            \MUCRM\engine\support\redis_connection::client();

            return;
        }

        // Com a extensão: porta fechada. A mensagem diz qual servidor falhou.
        $before = \MUCRM\engine\core\config::get('system.redis');
        \MUCRM\engine\core\config::set('system.redis.porta_fechada', ['host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]);
        $this->expectExceptionMessage('Não foi possível conectar ao Redis em 127.0.0.1:1');

        try {
            \MUCRM\engine\support\redis_connection::client('porta_fechada');
        } finally {
            \MUCRM\engine\core\config::set('system.redis', $before);
        }
    }
}
