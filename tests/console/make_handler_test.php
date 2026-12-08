<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\make_handler_command;
use MUCRM\engine\core\config;

class make_handler_test extends console_case
{
    /** @return array{0: int, 1: string} */
    private function make(string ...$args): array
    {
        return $this->run_command(make_handler_command::class, 'make:handler', ...$args);
    }

    public function test_generated_files_are_always_lf(): void
    {
        // Os moldes vivem no código do framework: num checkout com core.autocrlf
        // eles chegam em CRLF, e o arquivo gerado tem de sair em LF mesmo assim.
        $path = base_path('app/http/lf_probe.php');
        \MUCRM\engine\console\scaffolding::write_files([$path => "<?php\r\n\r\necho 1;\n"]);

        $this->assertSame("<?php\n\necho 1;\n", $this->read('app/http/lf_probe.php'));
    }

    public function test_php_stack_creates_handler_and_view(): void
    {
        config::set('system.stack', 'php');

        [$code, $output] = $this->make('Home');

        $this->assertSame(0, $code, $output);
        $handler = $this->read('app/http/home_handler.php');
        $view    = $this->read('themes/default/home.mucrm.php');

        $this->assertStringContainsString("namespace MUCRM\\http;\n", $handler);
        $this->assertStringContainsString('class home_handler extends handler', $handler);
        $this->assertStringContainsString("return \$this->view('home', [])->title('Home');", $handler);
        $this->assertStringNotContainsString('protected string $layout', $handler, 'O layout padrão vem do handler base.');
        $this->assertStringContainsString('<h1>Home</h1>', $view);
        $this->assertStringContainsString('Handler criado: app/http/home_handler.php', $output);
        $this->assertStringContainsString('View criada:    themes/default/home.mucrm.php', $output);

        foreach (['app/http/home_handler.php', 'themes/default/home.mucrm.php'] as $file) {
            exec('php -l ' . escapeshellarg(base_path($file)), $lint, $status);
            $this->assertSame(0, $status, $file);
        }
    }

    public function test_resource_creates_one_page_per_screen(): void
    {
        config::set('system.stack', 'vue');

        [$code, $output] = $this->make('Admin/Products', '--resource');

        $this->assertSame(0, $code, $output);
        $handler = $this->read('app/http/admin/products_handler.php');

        foreach (['index', 'create', 'store', 'edit', 'update', 'destroy'] as $method) {
            $this->assertStringContainsString("public function {$method}(", $handler);
        }

        $this->assertStringContainsString("return inertia('admin/products/Index', []);", $handler);
        $this->assertStringContainsString("return inertia('admin/products/Create', []);", $handler);
        $this->assertStringContainsString("return inertia('admin/products/Edit', ['id' => \$id]);", $handler);
        $this->assertStringContainsString("->to('admin.products.index');", $handler);

        foreach (['Index', 'Create', 'Edit'] as $page) {
            $this->assertStringContainsString("<h1>{$page}</h1>", $this->read("themes/default/vue/pages/admin/products/{$page}.vue"));
        }

        $this->assertStringContainsString("uri::get('/admin/products/{id:number}/edit', [products_handler::class, 'edit'])->name('admin.products.edit');", $output);
        $this->assertStringContainsString('use MUCRM\\http\\admin\\products_handler;', $output);

        exec('php -l ' . escapeshellarg(base_path('app/http/admin/products_handler.php')), $lint, $status);
        $this->assertSame(0, $status);
    }

    public function test_resource_in_php_stack(): void
    {
        config::set('system.stack', 'php');

        [$code, $output] = $this->make('Admin/Brands', '--resource');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("return \$this->view('admin.brands.edit', ['id' => \$id])->title('Edit');", $this->read('app/http/admin/brands_handler.php'));

        foreach (['index', 'create', 'edit'] as $view) {
            $this->assertFileExists(base_path("themes/default/admin/brands/{$view}.mucrm.php"));
        }
    }

    public function test_path_keeps_folders_in_snake_case(): void
    {
        config::set('system.stack', 'php');

        [$code, $output] = $this->make('Admin/UserProfile');

        $this->assertSame(0, $code, $output);
        $handler = $this->read('app/http/admin/user_profile_handler.php');
        $this->read('themes/default/admin/user_profile.mucrm.php');

        $this->assertStringContainsString("namespace MUCRM\\http\\admin;", $handler);
        $this->assertStringContainsString("return \$this->view('admin.user_profile', [])->title('User profile');", $handler);
    }

    public function test_suffix_is_not_duplicated(): void
    {
        config::set('system.stack', 'php');

        $this->assertSame(0, $this->make('report_handler')[0]);
        $this->read('app/http/report_handler.php');
        $this->read('themes/default/report.mucrm.php');
    }

    public function test_vue_stack_creates_inertia_page(): void
    {
        config::set('system.stack', 'vue');
        $this->put('themes/default/vue/app.js', '');

        [$code, $output] = $this->make('Admin/Dashboard');

        $this->assertSame(0, $code, $output);
        $handler = $this->read('app/http/admin/dashboard_handler.php');
        $page    = $this->read('themes/default/vue/pages/admin/Dashboard.vue');

        $this->assertStringContainsString("return inertia('admin/Dashboard', []);", $handler);
        $this->assertStringContainsString('<Head title="Dashboard" />', $page);
        $this->assertStringContainsString('Página criada:  themes/default/vue/pages/admin/Dashboard.vue', $output);
    }

    public function test_react_stack_with_typescript(): void
    {
        config::set('system.stack', 'react');
        $this->put('themes/default/react/app.tsx', '');

        [$code, $output] = $this->make('Home');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("return inertia('Home', []);", $this->read('app/http/home_handler.php'));
        $this->assertStringContainsString('export default function Home(props: Props)', $this->read('themes/default/react/pages/Home.tsx'));
    }

    public function test_stack_is_detected_without_config_key(): void
    {
        $this->put('themes/default/react/app.jsx', '');

        $this->assertSame(0, $this->make('Home')[0]);
        $this->read('themes/default/react/pages/Home.jsx');
    }

    public function test_module_handler_and_view(): void
    {
        config::set('system.stack', 'php');

        [$code, $output] = $this->make('Home', '--module=blog');

        $this->assertSame(0, $code, $output);
        $handler = $this->read('app/modules/blog/handlers/home_handler.php');
        $this->read('app/modules/blog/views/home.mucrm.php');

        $this->assertStringContainsString("namespace MUCRM\\modules\\blog\\handlers;", $handler);
        $this->assertStringContainsString("return \$this->view('blog.home', [])", $handler);
    }

    public function test_module_inertia_page(): void
    {
        config::set('system.stack', 'vue');
        $this->put('themes/default/vue/app.js', '');

        $this->assertSame(0, $this->make('Posts/Show', '--module=blog')[0]);

        $this->assertStringContainsString("return inertia('blog::posts/Show', []);", $this->read('app/modules/blog/handlers/posts/show_handler.php'));
        $this->read('app/modules/blog/views/vue/posts/Show.vue');
    }

    public function test_legacy_two_argument_forms(): void
    {
        config::set('system.stack', 'php');

        $this->assertSame(0, $this->make('web/user', 'profile')[0]);
        $this->read('app/http/web/user/profile_handler.php');

        $this->assertSame(0, $this->make('modules/finance/admin', 'entry')[0]);
        $this->assertStringContainsString(
            "namespace MUCRM\\modules\\finance\\handlers\\admin;",
            $this->read('app/modules/finance/handlers/admin/entry_handler.php')
        );
        $this->read('app/modules/finance/views/admin/entry.mucrm.php');
    }

    public function test_nothing_is_written_when_any_target_exists(): void
    {
        config::set('system.stack', 'php');
        $this->put('themes/default/contact.mucrm.php', 'minha view');

        [$code, $output] = $this->make('Contact');

        $this->assertSame(1, $code);
        $this->assertFileDoesNotExist(base_path('app/http/contact_handler.php'), 'Sem geração parcial.');
        $this->assertSame('minha view', $this->read('themes/default/contact.mucrm.php'));
        $this->assertSame(
            "Não foi possível gerar os arquivos.\n\n"
            . "Os seguintes arquivos já existem:\n\n"
            . "- themes/default/contact.mucrm.php\n\n"
            . 'Nenhum arquivo foi alterado.',
            $output
        );
    }

    public function test_view_in_legacy_php_folder_blocks_generation(): void
    {
        // Projeto 2.3 a 2.5: a view já está em themes/default/php/; uma nova na raiz a esconderia.
        config::set('system.stack', 'php');
        $this->put('themes/default/php/legacy_page.mucrm.php', 'antiga');

        [$code, $output] = $this->make('LegacyPage');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('- themes/default/php/legacy_page.mucrm.php', $output);
        $this->assertFileDoesNotExist(base_path('themes/default/legacy_page.mucrm.php'));
        $this->assertFileDoesNotExist(base_path('app/http/legacy_page_handler.php'));
    }

    public function test_lists_every_existing_file(): void
    {
        config::set('system.stack', 'php');
        $this->put('app/http/about_handler.php', '<?php // meu');
        $this->put('themes/default/about.mucrm.php', 'minha');

        [$code, $output] = $this->make('About');

        $this->assertSame(1, $code);
        $this->assertStringContainsString("- app/http/about_handler.php\n- themes/default/about.mucrm.php", $output);
        $this->assertSame('<?php // meu', $this->read('app/http/about_handler.php'));
    }

    public function test_invalid_input(): void
    {
        config::set('system.stack', 'php');

        $this->assertSame(1, $this->make()[0]);
        $this->assertSame(1, $this->make('../evil')[0]);
        $this->assertSame(1, $this->make('Home', '--module=Bad Name')[0]);
        $this->assertSame(1, $this->make('Home', '--force')[0], 'Não existe --force.');

        config::set('system.stack', 'svelte');
        [$code, $output] = $this->make('Home');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Stack inválida', $output);
        $this->assertFileDoesNotExist(base_path('app/http/home_handler.php'));
    }
}
