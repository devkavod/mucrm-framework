<?php

namespace MUCRM\Tests\inertia;

use MUCRM\engine\core\{config, kernel};
use MUCRM\engine\foundation\f_controller;
use MUCRM\engine\http\{headers, response_finished};
use MUCRM\engine\router\router;
use MUCRM\engine\support\{request, url_manager, vite};

/** O $layout do handler escolhe o tema da página: 'dashboard._layouts.app' abre themes/dashboard. */
class handler_theme_test extends inertia_case
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['default', 'empresa01', 'dashboard'] as $theme) {
            $this->project_file("themes/{$theme}/vue/app.js", '');
            $this->project_file("themes/{$theme}/app.mucrm.php", "root-{$theme} <?= \\MUCRM\\engine\\support\\vite::theme_entry() ?>");
        }

        $this->project_file('themes/dashboard/_layouts/app.mucrm.php', 'layout-dashboard <?= $content ?>');
        $this->project_file('themes/dashboard/home.mucrm.php', 'home-dashboard');
        config::set('system.theme', 'empresa01');
        config::set('system.stack', 'vue');
        config::set('system.url', 'http://127.0.0.1');
        url_manager::reset_cache();

        headers::capture();
        ob_start();
        kernel::in_process(true, ob_get_level());
    }

    protected function tearDown(): void
    {
        kernel::in_process(false);
        headers::release();
        ob_end_clean();
        request::forget_current();
        parent::tearDown();
    }

    private function open(object $handler, string $method = 'page', array $headers = []): string
    {
        $this->request($headers, 'GET', '/painel');
        $_SERVER['SCRIPT_NAME'] = '/index.php';

        $router = new router('http://127.0.0.1');
        $router->get('/painel', [$handler::class, $method]);

        ob_start();

        try {
            $router->dispatch();
        } catch (response_finished) {
            // A resposta 409 encerra o pedido.
        }

        return (string) ob_get_clean();
    }

    public function test_php_view_uses_the_layout_of_another_theme(): void
    {
        $this->assertSame('layout-dashboard home-dashboard', $this->open(new dashboard_theme_handler(), 'php'));
    }

    public function test_page_opens_with_the_javascript_of_the_layout_theme(): void
    {
        $this->assertSame('root-dashboard themes/dashboard/vue/app.js', $this->open(new dashboard_theme_handler()));
        $this->assertSame('themes/empresa01/vue/app.js', vite::theme_entry(), 'O tema vale só para aquela página.');
    }

    public function test_the_panel_may_use_another_stack(): void
    {
        $this->project_file('themes/painel_react/react/app.jsx', '');
        $this->project_file('themes/painel_react/app.mucrm.php', 'root-react <?= \MUCRM\engine\support\vite::theme_entry() ?>');

        $this->assertSame('root-react themes/painel_react/react/app.jsx', $this->open(new react_theme_handler()));
    }

    public function test_layout_without_a_theme_keeps_the_active_theme(): void
    {
        $this->assertSame('root-empresa01 themes/empresa01/vue/app.js', $this->open(new site_theme_handler()));
    }

    public function test_layout_theme_without_javascript_keeps_the_active_theme(): void
    {
        $this->project_file('themes/so_php/_layouts/app.mucrm.php', '');

        $this->assertSame('root-empresa01 themes/empresa01/vue/app.js', $this->open(new php_only_theme_handler()));
    }

    public function test_the_active_theme_written_in_the_layout_changes_nothing(): void
    {
        config::set('system.theme', 'dashboard');

        $this->open(new dashboard_theme_handler(), 'page', ['X-Inertia' => 'true', 'X-Inertia-Version' => '']);

        $this->assertSame(200, headers::status_code());
    }

    public function test_link_from_the_site_to_the_panel_reloads_the_page(): void
    {
        $this->open(new dashboard_theme_handler(), 'page', ['X-Inertia' => 'true', 'X-Inertia-Version' => '']);

        $this->assertSame(409, headers::status_code());
    }

    public function test_link_from_the_panel_to_the_site_reloads_the_page(): void
    {
        $this->open(new site_theme_handler(), 'page', ['X-Inertia' => 'true', 'X-Inertia-Version' => '-dashboard']);

        $this->assertSame(409, headers::status_code());
    }

    public function test_link_inside_the_panel_does_not_reload(): void
    {
        $json = $this->open(new dashboard_theme_handler(), 'page', ['X-Inertia' => 'true', 'X-Inertia-Version' => '-dashboard']);

        $this->assertSame(200, headers::status_code());
        $this->assertSame('-dashboard', json_decode($json, true)['version']);
    }
}

class dashboard_theme_handler extends f_controller
{
    protected string $layout = 'dashboard._layouts.app';

    public function page(): mixed
    {
        return inertia('Home');
    }

    public function php(): mixed
    {
        return $this->view('dashboard.home');
    }
}

class site_theme_handler extends f_controller
{
    public function page(): mixed
    {
        return inertia('Home');
    }
}

class react_theme_handler extends f_controller
{
    protected string $layout = 'painel_react._layouts.app';

    public function page(): mixed
    {
        return inertia('Home');
    }
}

class php_only_theme_handler extends f_controller
{
    protected string $layout = 'so_php._layouts.app';

    public function page(): mixed
    {
        return inertia('Home');
    }
}
