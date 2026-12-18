<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{application, make_module_command};
use MUCRM\engine\core\config;

class make_module_test extends console_case
{
    /** @return array{0: int, 1: string} */
    private function make(string ...$args): array
    {
        return $this->run_command(make_module_command::class, 'make:module', ...$args);
    }

    public function test_php_module_with_route_handler_and_view(): void
    {
        config::set('system.stack', 'php');

        [$code, $output] = $this->make('Blog');

        $this->assertSame(0, $code, $output);

        $routes  = $this->read('app/modules/blog/routes.php');
        $handler = $this->read('app/modules/blog/handlers/home_handler.php');
        $this->read('app/modules/blog/views/home.mucrm.php');

        $this->assertStringContainsString("use MUCRM\\engine\\support\\facades\\uri;\nuse MUCRM\\modules\\blog\\handlers\\home_handler;", $routes);
        $this->assertStringContainsString("uri::get('/blog', home_handler::class)->name('blog.home');", $routes);
        $this->assertStringContainsString("namespace MUCRM\\modules\\blog\\handlers;", $handler);
        $this->assertStringContainsString("return \$this->view('blog.home', [])->title('Home');", $handler);
        $this->assertStringContainsString("Route: /blog (to('blog.home'))", $output);
        $this->assertStringContainsString('  created  app/modules/blog/permissions.php', $output);
        $this->assertStringContainsString("'post.edit' here is 'blog.post.edit'", $this->read('app/modules/blog/permissions.php'));
        $this->assertSame([], require base_path('app/modules/blog/permissions.php'), 'só exemplos comentados.');

        foreach (['routes.php', 'handlers/home_handler.php', 'views/home.mucrm.php', 'permissions.php'] as $file) {
            exec('php -l ' . escapeshellarg(base_path('app/modules/blog/' . $file)), $lint, $status);
            $this->assertSame(0, $status, $file);
        }
    }

    public function test_vue_module_and_dashed_url(): void
    {
        config::set('system.stack', 'vue');
        $this->put('themes/default/vue/app.js', '');

        [$code, $output] = $this->make('hall_fame');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("uri::get('/hall-fame', home_handler::class)->name('hall_fame.home');", $this->read('app/modules/hall_fame/routes.php'));
        $this->assertStringContainsString("return inertia('hall_fame::Home', []);", $this->read('app/modules/hall_fame/handlers/home_handler.php'));
        $this->read('app/modules/hall_fame/views/vue/Home.vue');
    }

    public function test_existing_module_file_blocks_everything(): void
    {
        config::set('system.stack', 'php');
        $this->put('app/modules/shop/routes.php', '<?php // minhas rotas');

        [$code, $output] = $this->make('shop');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('- app/modules/shop/routes.php', $output);
        $this->assertFileDoesNotExist(base_path('app/modules/shop/handlers/home_handler.php'));
        $this->assertSame('<?php // minhas rotas', $this->read('app/modules/shop/routes.php'));
    }

    public function test_invalid_input(): void
    {
        $this->assertSame(1, $this->make()[0]);
        $this->assertSame(1, $this->make('a', 'b')[0]);
        $this->assertSame(1, $this->make('9blog')[0]);
        $this->assertSame(1, $this->make('blog/x')[0]);
        $this->assertFalse((new application())->requires_boot('make:module'));
    }
}
