<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\route_list_command;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\router\router;

class route_list_test extends console_case
{
    protected function setUp(): void
    {
        parent::setUp();

        $router = new router('http://127.0.0.1/app');
        $router->get('/', fn () => '')->name('home');
        $router->get('/servers/{slug:string}', ['MUCRM\\http\\web\\handlers\\server_handler', 'show'])->name('servers.show');
        $router->group(['prefix' => 'admin', 'middleware' => ['admin']], function () use ($router) {
            $router->get('/servers', 'MUCRM\\http\\admin\\servers_handler')->name('admin.servers.index');
            $router->post('/servers', 'MUCRM\\http\\admin\\servers_handler:store')->name('admin.servers.store');
        });
        $router->post('/webhook', fn () => '')->without_csrf();

        container::set('router', $router);
    }

    /** @return array{0: int, 1: string} */
    private function list(string ...$args): array
    {
        return $this->run_command(route_list_command::class, 'route:list', ...$args);
    }

    public function test_lists_every_route(): void
    {
        [$code, $output] = $this->list();
        $lines           = explode("\n", $output);

        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/^METHOD\s+URI\s+NAME\s+HANDLER\s+MIDDLEWARE$/', $lines[0]);
        $this->assertMatchesRegularExpression('/^GET\s+\/\s+home\s+Closure$/', $lines[1]);
        $this->assertMatchesRegularExpression('/^GET\s+\/admin\/servers\s+admin\.servers\.index\s+http\\\\admin\\\\servers_handler\s+admin$/', $lines[2]);
        $this->assertMatchesRegularExpression('/^POST\s+\/admin\/servers\s+admin\.servers\.store\s+http\\\\admin\\\\servers_handler@store\s+admin$/', $lines[3]);
        $this->assertMatchesRegularExpression('/^GET\s+\/servers\/\{slug:string\}\s+servers\.show\s+http\\\\web\\\\handlers\\\\server_handler@show$/', $lines[4]);
        $this->assertMatchesRegularExpression('/^POST\s+\/webhook\s+Closure\s+no CSRF$/', $lines[5]);
        $this->assertSame('5 routes.', end($lines));
    }

    public function test_filters(): void
    {
        [, $output] = $this->list('--name=admin.*');
        $this->assertStringContainsString('admin.servers.index', $output);
        $this->assertStringNotContainsString('servers.show', $output);
        $this->assertStringEndsWith('2 routes.', $output);

        [, $output] = $this->list('--method=post');
        $this->assertStringEndsWith('2 routes.', $output);

        [, $output] = $this->list('--path=/servers*');
        $this->assertStringEndsWith('1 route.', $output);

        [, $output] = $this->list('--name=nada');
        $this->assertSame('No route found.', $output);

        $this->assertSame(1, $this->list('--force')[0]);
    }
}
