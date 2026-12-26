<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\template\view;

/**
 * Resolução de views da stack php: a raiz do tema e views/ do módulo vêm primeiro; as pastas
 * php/ (themes/{tema}/php/, app/modules/{modulo}/views/php/, projetos 2.3 a 2.5) continuam valendo.
 */
class view_stack_test extends console_case
{
    public function test_theme_root_comes_first(): void
    {
        $this->put('themes/default/php/vs_home.mucrm.php', 'php folder');
        $this->put('themes/default/vs_home.mucrm.php', 'theme root');

        $this->assertSame('theme root', view::render('vs_home'));
    }

    public function test_php_folder_still_works(): void
    {
        $this->put('themes/default/php/vs_old.mucrm.php', 'php folder');

        $this->assertSame('php folder', view::render('vs_old'));
    }

    public function test_theme_root_still_works(): void
    {
        $this->put('themes/default/vs_legacy/index.mucrm.php', 'theme root');

        $this->assertSame('theme root', view::render('vs_legacy.index'));
    }

    public function test_active_theme_php_folder_before_default(): void
    {
        \MUCRM\engine\core\config::set('system.theme', 'vs_dark');
        $this->put('themes/default/php/vs_page.mucrm.php', 'default');
        $this->put('themes/vs_dark/php/vs_page.mucrm.php', 'dark');

        $this->assertSame('dark', view::render('vs_page'));
    }

    public function test_layout_by_its_name_only(): void
    {
        $this->put('themes/default/_layouts/vs_dashboard.mucrm.php', '[painel <?= $content ?>]');
        // Uma página com o mesmo nome não é confundida com o layout.
        $this->put('themes/default/vs_dashboard.mucrm.php', 'pedidos');

        $this->assertSame('[painel pedidos]', view::render('vs_dashboard', [], 'vs_dashboard'));
        $this->assertSame('[painel pedidos]', view::render('vs_dashboard', [], '_layouts.vs_dashboard'));
    }

    public function test_layout_in_php_folder(): void
    {
        $this->put('themes/default/php/_layouts/vs_app.mucrm.php', '[<?= $content ?>]');
        $this->put('themes/default/php/vs_body.mucrm.php', 'corpo');

        $this->assertSame('[corpo]', view::render('vs_body', [], '_layouts.vs_app'));
    }

    public function test_module_views_root_first_php_folder_still_works(): void
    {
        $this->put('app/modules/vs_blog/views/php/home.mucrm.php', 'module php');
        $this->put('app/modules/vs_blog/views/home.mucrm.php', 'module root');
        $this->put('app/modules/vs_blog/views/php/list.mucrm.php', 'module php');

        $this->assertSame('module root', view::render('vs_blog.home'));
        $this->assertSame('module php', view::render('vs_blog.list'));
    }

    public function test_theme_override_wins_over_module(): void
    {
        $this->put('app/modules/vs_shop/views/php/index.mucrm.php', 'module');
        $this->put('app/modules/vs_shop/views/php/show.mucrm.php', 'module');
        $this->put('app/modules/vs_shop/views/php/cart.mucrm.php', 'module');

        // themes/{tema}/modules/{modulo}/ (como no Core V5) e themes/{tema}/php/modules/{modulo}/
        $this->put('themes/default/modules/vs_shop/index.mucrm.php', 'theme modules');
        $this->put('themes/default/php/modules/vs_shop/show.mucrm.php', 'theme php/modules');

        $this->assertSame('theme modules', view::render('vs_shop.index'));
        $this->assertSame('theme php/modules', view::render('vs_shop.show'));
        $this->assertSame('module', view::render('vs_shop.cart'), 'Sem override no tema, vale a do módulo.');
    }

    public function test_active_theme_override_before_default(): void
    {
        \MUCRM\engine\core\config::set('system.theme', 'vs_dark');
        $this->put('app/modules/vs_billing/views/home.mucrm.php', 'module');
        $this->put('themes/default/modules/vs_billing/home.mucrm.php', 'default');
        $this->put('themes/vs_dark/modules/vs_billing/home.mucrm.php', 'dark');

        $this->assertSame('dark', view::render('vs_billing.home'));
    }
}
