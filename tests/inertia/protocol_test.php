<?php

namespace MUCRM\Tests\inertia;

use MUCRM\engine\core\kernel;
use MUCRM\engine\eloquent\container;
use MUCRM\engine\inertia\{manager, middleware};
use MUCRM\engine\router\router;
use MUCRM\engine\support\request;

class protocol_test extends inertia_case
{
    public function test_redirect_status_outside_inertia_is_untouched(): void
    {
        $this->request([], 'PUT');

        $this->assertSame(302, manager::redirect_status('/users'));
    }

    public function test_redirect_after_put_patch_delete_becomes_303(): void
    {
        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $this->request(['X-Inertia' => 'true'], $method);
            $this->assertSame(303, manager::redirect_status('http://127.0.0.1/app/users'), $method);
        }

        $this->request(['X-Inertia' => 'true'], 'POST');
        $this->assertSame(302, manager::redirect_status('/users'));
        $this->assertSame(301, manager::redirect_status('/users', 301));
    }

    public function test_inertia_visit_does_not_expect_json(): void
    {
        $this->request(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml']);
        $this->assertTrue((new request())->expects_json());

        $this->request(['X-Inertia' => 'true']);
        $this->assertFalse((new request())->expects_json());
    }

    public function test_middleware_shares_errors_root_view_and_version(): void
    {
        $_SESSION['__flash_errors'] = ['email' => ['O e-mail é obrigatório.', 'Outro'], 'name' => 'Nome curto.'];

        $middleware = new class () extends middleware {
            protected string $root_view = 'painel';

            public function version(): ?string
            {
                return 'v1';
            }

            public function share(): array
            {
                return array_merge(parent::share(), ['app' => ['name' => 'Teste']]);
            }
        };

        $this->request(['X-Inertia' => 'true', 'X-Inertia-Version' => 'v1']);

        $this->assertTrue($middleware->handle());
        $this->assertSame('inertia', $middleware->get_alias());
        $this->assertSame('painel', inertia()->get_root_view());
        $this->assertSame('v1', inertia()->get_version());

        $page = inertia('Home')->to_page();

        $this->assertSame(['email' => 'O e-mail é obrigatório.', 'name' => 'Nome curto.'], $page['props']['errors']);
        $this->assertSame(['name' => 'Teste'], $page['props']['app']);
        $this->assertArrayNotHasKey('__flash_errors', $_SESSION);

        $empty = inertia('Home')->to_page();
        $this->assertEquals(new \stdClass(), $empty['props']['errors']);
    }

    public function test_global_middleware_runs_before_route_and_handler_response_is_sent(): void
    {
        kernel::middleware([inertia_test_middleware::class, inertia_test_middleware::class]);
        $this->assertSame([inertia_test_middleware::class], kernel::global_middleware());

        $this->request(['X-Inertia' => 'true', 'X-Inertia-Version' => '']);

        $router = new router('http://127.0.0.1/app');
        $router->get('/', fn () => inertia('Home', ['ok' => true]))->name('home');
        container::set('router', $router);

        ob_start();
        $dispatched = $router->dispatch();
        $json = (string) ob_get_clean();

        $this->assertTrue($dispatched);

        $page = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('Home', $page['component']);
        $this->assertTrue($page['props']['ok']);
        $this->assertSame('global', $page['props']['from']);
    }
}

class inertia_test_middleware extends middleware
{
    public function version(): ?string
    {
        return '';
    }

    public function share(): array
    {
        return ['from' => 'global'];
    }
}
