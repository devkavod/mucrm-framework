<?php

namespace MUCRM\Tests\http;

use MUCRM\engine\foundation\asset_server;
use PHPUnit\Framework\TestCase;

/**
 * asset_server: assets de temas e módulos ficam fora de public/ e são entregues pelo PHP,
 * sem nunca sair da pasta assets.
 */
class asset_server_test extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mucrm_assets_' . bin2hex(random_bytes(4));

        $files = [
            'themes/default/assets/css/site.css'           => 'body{}',
            'themes/default/assets/img/logo.svg'           => '<svg/>',
            'themes/default/assets/notas.txt'              => 'texto',
            'themes/default/app.mucrm.php'                 => '<?php echo 1;',
            'app/modules/shop/views/assets/cart.js'        => 'cart()',
            'app/modules/shop/views/home.mucrm.php'        => '<?php',
            'config/system.php'                            => '<?php return [];',
        ];

        foreach ($files as $path => $contents) {
            @mkdir(dirname($this->root . '/' . $path), 0777, true);
            file_put_contents($this->root . '/' . $path, $contents);
        }
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->root);
    }

    public function test_maps_urls_to_theme_and_module_folders(): void
    {
        $this->assertSame('themes/default/assets/css/site.css', asset_server::source('/themes/default/assets/css/site.css'));
        $this->assertSame('app/modules/shop/views/assets/cart.js', asset_server::source('/modules/shop/assets/cart.js'));
    }

    public function test_other_urls_are_not_assets(): void
    {
        $this->assertNull(asset_server::source('/'));
        $this->assertNull(asset_server::source('/produtos'));
        $this->assertNull(asset_server::source('/themes/default/app.mucrm.php'));
        $this->assertNull(asset_server::source('/themes/../config/assets/x.css'));
        $this->assertNull(asset_server::source('/modules/shop-x/assets/a.js'));
    }

    public function test_finds_existing_asset_files(): void
    {
        $file = asset_server::file($this->root, 'themes/default/assets/css/site.css');

        $this->assertNotNull($file);
        $this->assertSame('body{}', file_get_contents($file));
        $this->assertNotNull(asset_server::file($this->root, 'app/modules/shop/views/assets/cart.js'));
        $this->assertNull(asset_server::file($this->root, 'themes/default/assets/css/nao-existe.css'));
    }

    public function test_never_serves_other_files(): void
    {
        $this->assertNull(asset_server::file($this->root, 'themes/default/assets/notas.txt'), 'extensão fora da lista');
        $this->assertNull(asset_server::file($this->root, 'themes/default/assets/../app.mucrm.php'));
        $this->assertNull(asset_server::file($this->root, 'themes/default/assets/../../../config/system.php'));
        $this->assertNull(asset_server::file($this->root, 'themes/default/assets//css/site.css'));
        $this->assertNull(asset_server::file($this->root, "themes/default/assets/css/site.css\0.png"));
        $this->assertNull(asset_server::file($this->root, 'themes/default/assets\\css\\site.css'));
    }

    public function test_symlink_leaving_the_assets_folder_is_refused(): void
    {
        $link = $this->root . '/themes/default/assets/fora.css';

        if (!@symlink($this->root . '/config/system.php', $link)) {
            $this->markTestSkipped('Sem permissão para criar link simbólico.');
        }

        $this->assertNull(asset_server::file($this->root, 'themes/default/assets/fora.css'));
        unlink($link);
    }

    public function test_content_types(): void
    {
        $this->assertSame('text/css; charset=UTF-8', asset_server::type('a/site.CSS'));
        $this->assertSame('text/javascript; charset=UTF-8', asset_server::type('cart.js'));
        $this->assertSame('image/svg+xml', asset_server::type('logo.svg'));
        $this->assertSame('font/woff2', asset_server::type('f.woff2'));
        $this->assertSame('application/octet-stream', asset_server::type('x.php'));
    }
}
