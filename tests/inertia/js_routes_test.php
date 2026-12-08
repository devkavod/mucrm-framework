<?php

namespace MUCRM\Tests\inertia;

use MUCRM\engine\core\config;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\router\router;
use MUCRM\engine\support\js_routes;

class js_routes_test extends inertia_case
{
    protected function setUp(): void
    {
        parent::setUp();

        $router = new router('http://127.0.0.1/app');
        $router->get('/', fn () => '')->name('home');
        $router->get('/servidores/{slug:string}', fn () => '')->name('servers.show');
        $router->group(['prefix' => 'admin'], function () use ($router) {
            $router->get('/servidores', fn () => '')->name('admin.servers.index');
            $router->post('/servidores', fn () => '')->name('admin.servers.store');
        });
        $router->get('/sem-nome', fn () => '');

        container::set('router', $router);
    }

    public function test_payload_lists_named_routes_with_methods(): void
    {
        $payload = js_routes::payload();

        $this->assertSame('http://127.0.0.1/app', $payload['url']);
        $this->assertEquals((object) [
            'admin.servers.index' => ['uri' => '/admin/servidores', 'methods' => ['GET']],
            'admin.servers.store' => ['uri' => '/admin/servidores', 'methods' => ['POST']],
            'home'                => ['uri' => '/', 'methods' => ['GET']],
            'servers.show'        => ['uri' => '/servidores/{slug:string}', 'methods' => ['GET']],
        ], $payload['routes']);
        $this->assertSame([
            'public'   => 'http://127.0.0.1/app',
            'resource' => 'http://127.0.0.1/app/assets',
            'theme'    => 'http://127.0.0.1/app/themes/default/assets',
            'modules'  => 'http://127.0.0.1/app/modules',
            'storage'  => 'http://127.0.0.1/app/uploads',
        ], $payload['assets']);
    }

    public function test_only_and_except_filters(): void
    {
        config::set('inertia.routes.except', ['admin.*']);
        $this->assertSame(['home', 'servers.show'], array_keys(js_routes::routes()));

        config::set('inertia.routes.except', []);
        config::set('inertia.routes.only', ['admin.servers.*']);
        $this->assertSame(['admin.servers.index', 'admin.servers.store'], array_keys(js_routes::routes()));
    }

    public function test_except_hides_routes_only_outside_their_area(): void
    {
        config::set('inertia.routes.except', ['admin.*']);

        try {
            // Na loja (rota home), sem as rotas do painel.
            $this->visit('home');
            $this->assertSame(['home', 'servers.show'], array_keys(js_routes::routes()));
            $store = js_routes::version_key();

            // Numa página do painel, as rotas admin.* vêm junto (to('admin...') funciona).
            $this->visit('admin.servers.index');
            $this->assertSame(['admin.servers.index', 'admin.servers.store', 'home', 'servers.show'], array_keys(js_routes::routes()));
            $admin = js_routes::version_key();

            // Listas diferentes, chaves diferentes: cruzar de área recarrega a página.
            $this->assertNotSame($store, $admin);
            $this->assertSame($admin, js_routes::version_key(), 'Na mesma área a chave não muda.');
            $this->assertStringEndsWith('-' . $admin, inertia()->get_version());

            // Sem rota (ex.: 404), o except vale inteiro.
            $this->visit(null);
            $this->assertSame(['home', 'servers.show'], array_keys(js_routes::routes()));
        } finally {
            config::set('inertia.routes.except', []);
        }

        // Sem except, a versão é só a dos assets.
        $this->assertSame('', js_routes::version_key());
        $this->assertStringNotContainsString('-', inertia()->get_version());
    }

    /** Simula a rota que atende a requisição (o dispatch grava o nome dela). */
    private function visit(?string $route): void
    {
        (new \ReflectionProperty(router::class, 'currentRouteName'))->setValue(container::get('router'), $route);
    }

    public function test_to_url_is_a_string_in_json_and_props(): void
    {
        $url = 'http://127.0.0.1/app/servidores/flame';

        $this->assertSame(json_encode(['url' => $url]), json_encode(['url' => to('servers.show', ['slug' => 'flame'])]));

        $page = inertia('Home', ['link' => to('servers.show', ['slug' => 'flame'])])->to_page();
        $this->assertSame($url, json_decode(json_encode($page), true)['props']['link']);
    }

    public function test_script_is_safe_inside_html(): void
    {
        $script = js_routes();

        $this->assertStringStartsWith('<script>window.MUCRM={', $script);
        $this->assertStringEndsWith('};</script>', $script);
        $this->assertSame(1, substr_count($script, '<'.'/script>'));
    }
}
