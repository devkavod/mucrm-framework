<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\publish_view_command;
use MUCRM\engine\core\config;
use MUCRM\engine\template\view;

class publish_view_test extends console_case
{
    /** @return array{0: int, 1: string} */
    private function publish(string ...$args): array
    {
        return $this->run_command(publish_view_command::class, 'publish:view', ...$args);
    }

    public function test_module_view_goes_to_theme_and_wins(): void
    {
        config::set('system.stack', 'php');
        $this->put('app/modules/pv_blog/views/posts/show.mucrm.php', 'original');
        $this->put('themes/default/.keep', '');

        [$code, $output] = $this->publish('pv_blog.posts.show');

        $this->assertSame(0, $code, $output);
        $this->assertSame('original', $this->read('themes/default/modules/pv_blog/posts/show.mucrm.php'));
        $this->assertStringContainsString('Para:    themes/default/modules/pv_blog/posts/show.mucrm.php', $output);

        file_put_contents(base_path('themes/default/modules/pv_blog/posts/show.mucrm.php'), 'personalizada');
        $this->assertSame('personalizada', view::render('pv_blog.posts.show'));
    }

    public function test_copy_keeps_line_endings_as_they_are(): void
    {
        config::set('system.stack', 'php');
        $this->put('app/modules/pv_crlf/views/home.mucrm.php', "<h1>\r\nOi\r\n</h1>\r\n");
        $this->put('themes/default/.keep', '');

        $this->assertSame(0, $this->publish('pv_crlf.home')[0]);
        $this->assertSame("<h1>\r\nOi\r\n</h1>\r\n", $this->read('themes/default/modules/pv_crlf/home.mucrm.php'));
    }

    public function test_legacy_theme_without_php_folder_uses_theme_root(): void
    {
        config::set('system.theme', 'pv_castle');
        $this->put('themes/pv_castle/home.mucrm.php', '');
        $this->put('app/modules/pv_donate/views/home.mucrm.php', 'original');

        $this->assertSame(0, $this->publish('pv_donate.home')[0]);
        $this->assertSame('original', $this->read('themes/pv_castle/modules/pv_donate/home.mucrm.php'));
    }

    public function test_engine_view_and_theme_error_page_wins(): void
    {
        $this->put('themes/default/.keep', '');

        [$code, $output] = $this->publish('errors.404');

        $this->assertSame(0, $code, $output);
        $copy = $this->read('themes/default/errors/404.mucrm.php');
        $this->assertSame((string) file_get_contents(dirname(__DIR__, 2) . '/engine/interval/views/errors/404.mucrm.php'), $copy);

        file_put_contents(base_path('themes/default/errors/404.mucrm.php'), 'meu 404');
        $this->assertSame('meu 404', view::render_error(404));
    }

    public function test_broken_theme_error_page_falls_back_to_engine(): void
    {
        $this->put('themes/default/errors/403.mucrm.php', '<?php throw new RuntimeException("layout quebrado");');

        $level = ob_get_level();
        $html  = view::render_error(403);

        $this->assertSame($level, ob_get_level(), 'Nenhum buffer fica aberto.');
        $this->assertStringContainsString('403', $html);
        $this->assertStringNotContainsString('layout quebrado', $html);
    }

    public function test_default_theme_view_to_active_theme(): void
    {
        config::set('system.theme', 'pv_dark');
        $this->put('themes/default/pv_about.mucrm.php', 'default');

        $this->assertSame(0, $this->publish('pv_about')[0]);
        $this->assertSame('default', $this->read('themes/pv_dark/pv_about.mucrm.php'));
    }

    public function test_module_inertia_page(): void
    {
        config::set('system.stack', 'vue');
        $this->put('themes/default/vue/app.js', '');
        $this->put('app/modules/pv_shop/views/vue/admin/Index.vue', '<template />');

        [$code, $output] = $this->publish('pv_shop::admin/Index');

        $this->assertSame(0, $code, $output);
        $this->assertSame('<template />', $this->read('themes/default/vue/modules/pv_shop/admin/Index.vue'));
    }

    public function test_never_overwrites_and_errors(): void
    {
        config::set('system.stack', 'php');
        $this->put('app/modules/pv_news/views/home.mucrm.php', 'original');
        $this->put('themes/default/modules/pv_news/home.mucrm.php', 'minha');

        [$code, $output] = $this->publish('pv_news.home');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('- themes/default/modules/pv_news/home.mucrm.php', $output);
        $this->assertSame('minha', $this->read('themes/default/modules/pv_news/home.mucrm.php'));

        // Projeto 2.3 a 2.5: a cópia já está em themes/default/php/modules/; não cria outra na raiz.
        $this->put('app/modules/pv_news/views/list.mucrm.php', 'original');
        $this->put('themes/default/php/modules/pv_news/list.mucrm.php', 'antiga');

        [$code, $output] = $this->publish('pv_news.list');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('- themes/default/php/modules/pv_news/list.mucrm.php', $output);
        $this->assertFileDoesNotExist(base_path('themes/default/modules/pv_news/list.mucrm.php'));

        $this->assertSame(1, $this->publish('pv_news.nao_existe')[0]);
        $this->assertSame(1, $this->publish('nada.em.lugar.nenhum')[0]);
        $this->assertSame(1, $this->publish('pv_news::Home')[0], 'Stack php: página Inertia não existe.');
        $this->assertSame(1, $this->publish()[0]);
        $this->assertSame(1, $this->publish('../x')[0]);
    }
}
