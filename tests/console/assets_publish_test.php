<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{assets_clear_command, assets_publish_command};

/**
 * assets:publish copia os assets de temas e módulos para public/; assets:clear apaga a cópia.
 */
class assets_publish_test extends console_case
{
    public function test_copies_theme_and_module_assets_to_public(): void
    {
        $this->put('themes/sakura/assets/css/site.css', 'body{}');
        $this->put('themes/sakura/assets/notas.txt', 'fica de fora');
        $this->put('themes/sakura/app.mucrm.php', '<?php');
        $this->put('app/modules/shop/views/assets/cart.js', 'cart()');

        [$code, $output] = $this->run_command(assets_publish_command::class, 'assets:publish');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('assets publicados: 2 arquivos', $output);
        $this->assertSame('body{}', $this->read('public/themes/sakura/assets/css/site.css'));
        $this->assertSame('cart()', $this->read('public/modules/shop/assets/cart.js'));
        $this->assertFileDoesNotExist(base_path('public/themes/sakura/assets/notas.txt'));
        $this->assertFileDoesNotExist(base_path('public/themes/sakura/app.mucrm.php'));
    }

    public function test_publish_removes_files_that_left_the_theme(): void
    {
        $this->put('themes/sakura/assets/velho.css', 'x');
        $this->run_command(assets_publish_command::class, 'assets:publish');
        unlink(base_path('themes/sakura/assets/velho.css'));
        $this->put('themes/sakura/assets/novo.css', 'y');

        $this->run_command(assets_publish_command::class, 'assets:publish');

        $this->assertFileDoesNotExist(base_path('public/themes/sakura/assets/velho.css'));
        $this->assertFileExists(base_path('public/themes/sakura/assets/novo.css'));
    }

    public function test_clear_removes_the_published_copies(): void
    {
        $this->put('themes/sakura/assets/site.css', 'x');
        $this->put('public/images/logo.png', 'png');
        $this->run_command(assets_publish_command::class, 'assets:publish');

        [$code, $output] = $this->run_command(assets_clear_command::class, 'assets:clear');

        $this->assertSame(0, $code, $output);
        $this->assertDirectoryDoesNotExist(base_path('public/themes'));
        $this->assertDirectoryDoesNotExist(base_path('public/modules'));
        $this->assertFileExists(base_path('public/images/logo.png'), 'o resto de public/ não é tocado');
    }

    public function test_rejects_arguments(): void
    {
        [$code] = $this->run_command(assets_publish_command::class, 'assets:publish', '--force');
        $this->assertSame(1, $code);

        [$code] = $this->run_command(assets_clear_command::class, 'assets:clear', 'x');
        $this->assertSame(1, $code);
    }
}
