<?php

namespace MUCRM\Tests\helpers;

use MUCRM\engine\core\config;
use MUCRM\engine\core\container;
use MUCRM\engine\support\url_manager;
use PHPUnit\Framework\TestCase;

class app_url_helpers_test extends TestCase
{
    private array $server = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        url_manager::reset_cache();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET = [];
        config::set('system.environment', null);
        config::set('system.debug', null);
        url_manager::reset_cache();
    }

    public function test_app_returns_container_and_services(): void
    {
        container::set('phpunit.service', 'ok');

        $this->assertInstanceOf(container::class, app());
        $this->assertTrue(app()->has('phpunit.service'));
        $this->assertSame('ok', app('phpunit.service'));

        $this->expectException(\RuntimeException::class);
        app('servico.inexistente');
    }

    public function test_paths(): void
    {
        $base = base_path();

        $this->assertSame($base . '/storage', storage_path());
        $this->assertSame($base . '/storage/logs/mucrm.log', storage_path('logs/mucrm.log'));
        $this->assertSame($base . '/storage/logs', storage_path('\\logs'));
        $this->assertSame($base . '/resources/views/emails', resource_path('views/emails'));
        $this->assertDirectoryExists(storage_path());
    }

    public function test_environment_flags(): void
    {
        config::set('system.environment', 'production');
        config::set('system.debug', false);
        $this->assertTrue(is_production());
        $this->assertFalse(is_local());
        $this->assertFalse(is_debug());

        config::set('system.environment', 'LOCAL');
        config::set('system.debug', true);
        $this->assertTrue(is_local());
        $this->assertFalse(is_production());
        $this->assertTrue(is_debug());
    }

    public function test_current_url(): void
    {
        $_SERVER['REQUEST_URI'] = '/relatorios/company?page=2';

        $this->assertSame('http://127.0.0.1/relatorios/company', current_url());

        unset($_SERVER['REQUEST_URI']);
        $this->assertSame(url_manager::get_base_url(), current_url());
    }

    public function test_previous_url_only_accepts_same_host(): void
    {
        $_SERVER['HTTP_REFERER'] = 'http://127.0.0.1/noticias';
        $this->assertSame('http://127.0.0.1/noticias', previous_url());

        $_SERVER['HTTP_REFERER'] = 'https://site-malicioso.com/phishing';
        $this->assertSame(url_manager::get_base_url(), previous_url());
        $this->assertSame('/inicio', previous_url('/inicio'));

        $_SERVER['HTTP_REFERER'] = 'javascript:alert(1)';
        $this->assertSame('/inicio', previous_url('/inicio'));

        unset($_SERVER['HTTP_REFERER']);
        $this->assertSame('/inicio', previous_url('/inicio'));
    }

    public function test_intended_url_prefers_safe_redirect_query(): void
    {
        $_GET = ['redirect' => '/empresa?tab=sobre'];
        unset($_SERVER['HTTP_REFERER']);
        $this->assertSame('/empresa?tab=sobre', intended_url('/inicio'));

        $_GET = ['redirect' => 'http://127.0.0.1/doar'];
        $this->assertSame('http://127.0.0.1/doar', intended_url('/inicio'));

        $_GET = ['redirect' => 'https://site-malicioso.com/x'];
        $_SERVER['HTTP_REFERER'] = 'http://127.0.0.1/noticias';
        $this->assertSame('http://127.0.0.1/noticias', intended_url('/inicio'));

        $_GET = ['redirect' => '//evil.com'];
        unset($_SERVER['HTTP_REFERER']);
        $this->assertSame('/inicio', intended_url('/inicio'));

        $_GET = ['redirect' => 'javascript:alert(1)'];
        $this->assertSame('/inicio', intended_url('/inicio'));

        $_GET = [];
        unset($_SERVER['HTTP_REFERER']);
        $this->assertSame('/inicio', intended_url('/inicio'));
    }

    public function test_query_string(): void
    {
        $_SERVER['QUERY_STRING'] = 'page=2&search=maria x&order=desc';

        $this->assertSame('page=2&search=maria%20x&order=desc', query_string());
        $this->assertSame('page=3&search=maria%20x', query_string(['page' => 3, 'order' => null]));

        $_SERVER['QUERY_STRING'] = '';
        $this->assertSame('', query_string());
        $this->assertSame('tab=vip', query_string(['tab' => 'vip']));
    }
}
