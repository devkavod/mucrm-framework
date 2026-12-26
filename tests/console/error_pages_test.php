<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\publish_view_command;
use MUCRM\engine\core\config;
use MUCRM\engine\template\view;

/**
 * layout() dentro da view (como o @extends do Blade) e as páginas de erro, que usam o layout
 * errors.minimal como no Laravel.
 */
class error_pages_test extends console_case
{
    protected function tearDown(): void
    {
        config::set('system.debug', null);
        parent::tearDown();
    }

    // ─── layout() dentro da view ────────────────────────────────────────────

    public function test_layout_called_inside_view_wraps_it(): void
    {
        $this->put('themes/default/_layouts/ep_app.mucrm.php', '[<?= $title ?>|<?= $name ?>|<?= $content ?>]');
        $this->put('themes/default/ep_page.mucrm.php', "<?php layout('_layouts.ep_app', ['title' => 'Oi']); ?>corpo");

        $this->assertSame('[Oi|Ana|corpo]', view::render('ep_page', ['name' => 'Ana']));
    }

    public function test_layout_data_wins_over_view_data(): void
    {
        $this->put('themes/default/_layouts/ep_app.mucrm.php', '[<?= $message ?>]');
        $this->put('themes/default/ep_page.mucrm.php', "<?php layout('_layouts.ep_app', ['message' => 'da view']);");

        $this->assertSame('[da view]', view::render('ep_page', ['message' => 'recebida']));
    }

    public function test_layout_inside_view_replaces_handler_layout(): void
    {
        $this->put('themes/default/_layouts/ep_app.mucrm.php', 'app:<?= $content ?>');
        $this->put('themes/default/_layouts/ep_admin.mucrm.php', 'admin:<?= $content ?>');
        $this->put('themes/default/ep_page.mucrm.php', "<?php layout('_layouts.ep_admin'); ?>corpo");

        $this->assertSame('admin:corpo', view::render('ep_page', [], '_layouts.ep_app'));
    }

    public function test_component_inside_view_does_not_take_the_view_layout(): void
    {
        $this->put('themes/default/_layouts/ep_app.mucrm.php', '[<?= $content ?>]');
        $this->put('themes/default/_components/ep_menu.mucrm.php', 'menu');
        $this->put('themes/default/ep_page.mucrm.php', "<?php layout('_layouts.ep_app'); ?><?= view('_components.ep_menu') ?>+corpo");

        $this->assertSame('[menu+corpo]', view::render('ep_page'));
    }

    public function test_layout_can_have_its_own_layout(): void
    {
        $this->put('themes/default/_layouts/ep_base.mucrm.php', '<html><?= $content ?></html>');
        $this->put('themes/default/_layouts/ep_app.mucrm.php', "<?php layout('_layouts.ep_base'); ?><main><?= \$content ?></main>");
        $this->put('themes/default/ep_page.mucrm.php', "<?php layout('_layouts.ep_app'); ?>corpo");

        $this->assertSame('<html><main>corpo</main></html>', view::render('ep_page'));
    }

    public function test_layout_of_a_broken_view_does_not_leak(): void
    {
        $this->put('themes/default/_layouts/ep_app.mucrm.php', '[<?= $content ?>]');
        $this->put('themes/default/ep_broken.mucrm.php', "<?php layout('_layouts.ep_app'); throw new RuntimeException('quebrou');");
        $this->put('themes/default/ep_plain.mucrm.php', 'simples');

        $level = ob_get_level();

        try {
            view::render('ep_broken');
            $this->fail('A view deveria lançar a exceção.');
        } catch (\RuntimeException) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        $this->assertSame('simples', view::render('ep_plain'));
    }

    // ─── Páginas de erro ────────────────────────────────────────────────────

    public function test_engine_pages_use_minimal_layout(): void
    {
        $html = view::render_error(404);

        $this->assertStringContainsString('<title>404 | Página não encontrada</title>', $html);
        $this->assertStringContainsString('MUCRM Framework', $html);
    }

    public function test_theme_minimal_layout_restyles_every_engine_page(): void
    {
        $this->put('themes/default/errors/minimal.mucrm.php', '[<?= $code ?>|<?= $title ?>]');

        $this->assertSame('[404|Página não encontrada]', view::render_error(404));
        $this->assertSame('[503|Em manutenção]', view::render_error(503));
    }

    public function test_theme_page_with_its_own_content(): void
    {
        $this->put('themes/default/errors/404.mucrm.php', "<?php layout('errors.minimal', ['title' => 'Sumiu', 'code' => 404]); ?><p>produtos</p>");

        $html = view::render_error(404);

        $this->assertStringContainsString('<title>404 | Sumiu</title>', $html);
        $this->assertStringContainsString('<div class="content"><p>produtos</p></div>', $html);
    }

    public function test_broken_theme_layout_falls_back_to_engine_pages(): void
    {
        $this->put('themes/default/errors/minimal.mucrm.php', '<?php throw new RuntimeException("banco caiu");');

        $level = ob_get_level();
        $html  = view::render_error(404);

        $this->assertSame($level, ob_get_level(), 'Nenhum buffer fica aberto.');
        $this->assertStringContainsString('<title>404 | Página não encontrada</title>', $html);
        $this->assertStringNotContainsString('banco caiu', $html);
    }

    public function test_code_without_page_uses_4xx_or_5xx(): void
    {
        $this->assertStringContainsString('<title>429 | Não foi possível abrir a página</title>', view::render_error(429));
        $this->assertStringContainsString('<title>502 | Erro no servidor</title>', view::render_error(502));
    }

    public function test_theme_4xx_page_wins(): void
    {
        $this->put('themes/default/errors/4xx.mucrm.php', 'erro <?= $code ?>');

        $this->assertSame('erro 401', view::render_error(401));
    }

    public function test_500_with_debug_shows_exception_page(): void
    {
        config::set('system.debug', true);

        $html = view::render_error(500, ['message' => 'Tabela sumiu', 'file' => 'x.php', 'line' => 7, 'trace' => '']);

        $this->assertStringContainsString('Tabela sumiu', $html);
        $this->assertStringContainsString('Stack Trace', $html);
    }

    public function test_500_without_debug_hides_the_error(): void
    {
        config::set('system.debug', false);

        $html = view::render_error(500, ['message' => 'Tabela sumiu', 'file' => 'x.php', 'line' => 7, 'trace' => '']);

        $this->assertStringContainsString('<title>500 | Erro no servidor</title>', $html);
        $this->assertStringNotContainsString('Tabela sumiu', $html);
    }

    public function test_debug_page_comes_before_theme_500(): void
    {
        config::set('system.debug', true);
        $this->put('themes/default/errors/500.mucrm.php', 'loja');

        // Com debug ligado, a tela de depuração do engine vem antes da página do tema.
        $this->assertStringContainsString('Stack Trace', view::render_error(500, ['message' => 'x']));

        config::set('system.debug', false);
        $this->assertSame('loja', view::render_error(500, ['message' => 'x']));
    }

    // ─── Variáveis e buffers da view ────────────────────────────────────────

    public function test_view_sees_only_its_own_variables(): void
    {
        $this->put('themes/default/ep_page.mucrm.php', "<?= implode(',', array_keys(get_defined_vars())) ?>");

        $this->assertSame('__path,__data,data,view,layout', view::render('ep_page', ['view' => 'lista', 'layout' => 'grade']));
    }

    public function test_variables_named_like_the_engine_ones_reach_the_view(): void
    {
        $this->put('themes/default/ep_page.mucrm.php', '<?= $view ?>|<?= $layout ?>|<?= $nested ?>|<?= count($data) ?>');

        $this->assertSame('lista|grade|sim|3', view::render('ep_page', ['view' => 'lista', 'layout' => 'grade', 'nested' => 'sim']));

        $this->put('themes/default/ep_data.mucrm.php', '<?= $data ?>');
        $this->assertSame('26/12/2026', view::render('ep_data', ['data' => '26/12/2026']));
    }

    public function test_data_cannot_change_the_included_file(): void
    {
        $this->put('themes/default/ep_page.mucrm.php', 'página');
        $this->put('themes/default/ep_other.mucrm.php', 'outra');

        $this->assertSame('página', view::render('ep_page', ['__path' => base_path('themes/default/ep_other.mucrm.php')]));
    }

    public function test_broken_view_closes_its_buffers(): void
    {
        $this->put('themes/default/ep_broken.mucrm.php', "antes<?php ob_start(); echo 'dentro'; throw new RuntimeException('quebrou');");
        $this->put('themes/default/ep_open.mucrm.php', "antes <?php ob_start(); echo 'dentro';");
        $level = ob_get_level();

        try {
            view::render('ep_broken');
            $this->fail('A view deveria lançar a exceção.');
        } catch (\RuntimeException) {
            $this->assertSame($level, ob_get_level());
        }

        $this->assertSame('antes dentro', view::render('ep_open'));
        $this->assertSame($level, ob_get_level());
    }

    // ─── publish:view errors ────────────────────────────────────────────────

    public function test_publish_whole_errors_folder_keeps_existing(): void
    {
        $this->put('themes/default/errors/404.mucrm.php', 'meu 404');

        [$code, $output] = $this->run_command(publish_view_command::class, 'publish:view', 'errors');

        $this->assertSame(0, $code, $output);
        $this->assertSame('meu 404', $this->read('themes/default/errors/404.mucrm.php'));
        $this->assertStringContainsString('Already exists: themes/default/errors/404.mucrm.php (kept)', $output);

        foreach (['403', '405', '419', '500', '503', '4xx', '5xx', 'minimal'] as $name) {
            $this->assertFileExists(base_path("themes/default/errors/{$name}.mucrm.php"));
        }

        [$code, $output] = $this->run_command(publish_view_command::class, 'publish:view', 'errors');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The theme already has every view in errors/.', $output);
    }
}
