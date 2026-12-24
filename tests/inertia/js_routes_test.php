<?php

namespace MUCRM\Tests\inertia;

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
        $router->get('/clientes/{slug:string}', fn () => '')->name('customers.show');
        $router->group(['prefix' => 'admin'], function () use ($router) {
            $router->get('/clientes', fn () => '')->name('admin.customers.index');
            $router->post('/clientes', fn () => '')->name('admin.customers.store');
        });
        $router->get('/sem-nome', fn () => '');

        container::set('router', $router);
    }

    public function test_payload_lists_named_routes_with_methods(): void
    {
        $payload = js_routes::payload();

        $this->assertSame('http://127.0.0.1/app', $payload['url']);
        $this->assertEquals((object) [
            'admin.customers.index' => ['uri' => '/admin/clientes', 'methods' => ['GET']],
            'admin.customers.store' => ['uri' => '/admin/clientes', 'methods' => ['POST']],
            'home'                => ['uri' => '/', 'methods' => ['GET']],
            'customers.show'        => ['uri' => '/clientes/{slug:string}', 'methods' => ['GET']],
        ], $payload['routes']);
        $this->assertSame([
            'public'   => 'http://127.0.0.1/app',
            'resource' => 'http://127.0.0.1/app/assets',
            'theme'    => 'http://127.0.0.1/app/themes/default/assets',
            'modules'  => 'http://127.0.0.1/app/modules',
            'storage'  => 'http://127.0.0.1/app/uploads',
        ], $payload['assets']);
    }

    public function test_to_url_is_a_string_in_json_and_props(): void
    {
        $url = 'http://127.0.0.1/app/clientes/acme';

        $this->assertSame(json_encode(['url' => $url]), json_encode(['url' => to('customers.show', ['slug' => 'acme'])]));

        $page = inertia('Home', ['link' => to('customers.show', ['slug' => 'acme'])])->to_page();
        $this->assertSame($url, json_decode(json_encode($page), true)['props']['link']);
    }

    public function test_html_does_not_print_routes(): void
    {
        $this->assertSame('', js_routes());
        $this->assertArrayNotHasKey('routes', js_routes::page());

        $json = json_decode(js_routes::client_json(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('/', $json['home']['uri']);
        $this->assertArrayHasKey('admin.customers.index', $json);
    }
}
