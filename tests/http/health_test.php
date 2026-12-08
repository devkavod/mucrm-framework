<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\core\config;
use MUCRM\engine\foundation\health;
use PHPUnit\Framework\TestCase;

/**
 * GET /up: a rota de saúde do engine.
 */
class health_test extends TestCase
{
    private mixed $driver = null;

    protected function setUp(): void
    {
        $this->driver = config::get('system.database.default');
    }

    protected function tearDown(): void
    {
        config::set('system.database.default', $this->driver);
    }

    public function test_answers_get_and_head_on_up(): void
    {
        $this->assertTrue(health::handles('GET', '/up', []));
        $this->assertTrue(health::handles('HEAD', '/up', []));
        $this->assertFalse(health::handles('POST', '/up', []));
        $this->assertFalse(health::handles('GET', '/', []));
        $this->assertFalse(health::handles('GET', '/up/x', []));
    }

    public function test_project_route_for_up_wins(): void
    {
        $routes = ['GET' => ['^/up$' => ['uri' => '/up']]];

        $this->assertFalse(health::handles('GET', '/up', $routes));
    }

    public function test_catch_all_route_does_not_hide_up(): void
    {
        $routes = ['GET' => ['^/([^/]+)$' => ['uri' => '/{slug}']]];

        $this->assertTrue(health::handles('GET', '/up', $routes));
    }

    public function test_without_database_only_says_ok(): void
    {
        config::set('system.database.default', '');

        $this->assertNull(health::database());
        $this->assertSame([200, ['status' => 'ok']], health::response());
    }
}
