<?php

namespace MUCRM\Tests\inertia;

use MUCRM\engine\core\config;
use MUCRM\engine\support\vite;

class vite_test extends inertia_case
{
    private const MANIFEST = [
        'themes/default/vue/app.js' => [
            'file'    => 'assets/app-abc.js',
            'src'     => 'themes/default/vue/app.js',
            'isEntry' => true,
            'css'     => ['assets/app-abc.css'],
            'imports' => ['_vendor-1.js'],
        ],
        '_vendor-1.js' => [
            'file' => 'assets/vendor-1.js',
            'css'  => ['assets/vendor-1.css'],
        ],
        'themes/default/vue/extra.css' => [
            'file' => 'assets/extra-9.css',
            'src'  => 'themes/default/vue/extra.css',
        ],
    ];

    public function test_build_tags_from_manifest(): void
    {
        $this->project_file('public/build/manifest.json', json_encode(self::MANIFEST));

        $html = vite(['themes/default/vue/app.js', 'themes/default/vue/extra.css']);

        $this->assertSame(implode("\n", [
            '<link rel="stylesheet" href="http://127.0.0.1/app/build/assets/app-abc.css">',
            '<link rel="stylesheet" href="http://127.0.0.1/app/build/assets/vendor-1.css">',
            '<link rel="stylesheet" href="http://127.0.0.1/app/build/assets/extra-9.css">',
            '<link rel="modulepreload" href="http://127.0.0.1/app/build/assets/vendor-1.js">',
            '<script type="module" src="http://127.0.0.1/app/build/assets/app-abc.js"></script>',
        ]), $html);

        $this->assertSame(md5_file(base_path('public/build/manifest.json')), vite::manifest_hash());
        $this->assertSame(vite::manifest_hash(), inertia()->get_version());
        $this->assertSame('http://127.0.0.1/app/build/assets/app-abc.js', vite::asset('themes/default/vue/app.js'));
    }

    public function test_dev_server_tags(): void
    {
        $server = $this->fake_dev_server();
        $url    = 'http://localhost:' . $server['port'];

        $this->project_file('public/hot', $url . "\n");

        $this->assertTrue(vite::is_running_hot());
        $this->assertSame(implode("\n", [
            '<script type="module" src="' . $url . '/@vite/client"></script>',
            '<script type="module" src="' . $url . '/themes/default/vue/app.js"></script>',
        ]), vite('themes/default/vue/app.js'));

        $react = vite('themes/default/react/app.jsx');

        $this->assertStringContainsString('import RefreshRuntime from "' . $url . '/@react-refresh"', $react);
        $this->assertStringContainsString('__vite_plugin_react_preamble_installed__', $react);
        $this->assertStringEndsWith('<script type="module" src="' . $url . '/themes/default/react/app.jsx"></script>', $react);

        fclose($server['socket']);
    }

    public function test_stale_hot_file_falls_back_to_build(): void
    {
        // Porta que estava aberta e foi fechada: o dev server "morreu" sem apagar o hot.
        $server = $this->fake_dev_server();
        fclose($server['socket']);

        $this->project_file('public/hot', 'http://127.0.0.1:' . $server['port']);
        $this->project_file('public/build/manifest.json', json_encode(self::MANIFEST));

        $this->assertFalse(vite::is_running_hot());
        $this->assertFileDoesNotExist(base_path('public/hot'));
        $this->assertStringContainsString('build/assets/app-abc.js', vite('themes/default/vue/app.js'));
    }

    public function test_remote_hot_url_is_trusted(): void
    {
        // Fora do localhost o PHP pode não enxergar o dev server (Docker etc.): não testa.
        $this->project_file('public/hot', 'http://vite.mucrm.test:5173');

        $this->assertSame('http://vite.mucrm.test:5173', vite::hot_url());
    }

    public function test_invalid_hot_file_is_ignored(): void
    {
        $this->project_file('public/hot', 'javascript:alert(1)');

        $this->assertNull(vite::hot_url());
    }

    public function test_missing_manifest_explains_what_to_run(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('npm run build');

        vite('themes/default/vue/app.js');
    }

    public function test_entry_missing_from_manifest(): void
    {
        $this->project_file('public/build/manifest.json', json_encode(self::MANIFEST));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('[themes/default/react/app.jsx]');

        vite('themes/default/react/app.jsx');
    }

    public function test_without_entries_uses_active_theme(): void
    {
        $this->project_file('themes/default/vue/app.js', '');
        $this->project_file('themes/minha_loja/vue/app.js', '');
        config::set('system.theme', 'minha_loja');

        $this->assertSame('themes/minha_loja/vue/app.js', vite::theme_entry());

        $server = $this->fake_dev_server();
        $url    = 'http://localhost:' . $server['port'];
        $this->project_file('public/hot', $url);

        $this->assertStringEndsWith('<script type="module" src="' . $url . '/themes/minha_loja/vue/app.js"></script>', vite());

        fclose($server['socket']);
    }

    public function test_theme_without_entry_falls_back_to_default(): void
    {
        $this->project_file('themes/default/vue/app.js', '');
        $this->project_file('themes/so_views/home.mucrm.php', '');
        config::set('system.theme', 'so_views');

        $this->assertSame('themes/default/vue/app.js', vite::theme_entry());
    }

    public function test_react_theme_entry(): void
    {
        $this->project_file('themes/loja_react/react/app.jsx', '');
        config::set('system.theme', 'loja_react');

        $this->assertSame('themes/loja_react/react/app.jsx', vite::theme_entry());
    }

    public function test_configured_stack_picks_its_own_entry(): void
    {
        $this->project_file('themes/duas_stacks/vue/app.js', '');
        $this->project_file('themes/duas_stacks/react/app.jsx', '');
        config::set('system.theme', 'duas_stacks');

        $this->assertSame('themes/duas_stacks/vue/app.js', vite::theme_entry(), 'Sem system.stack: a primeira entrada.');

        config::set('system.stack', 'react');
        $this->assertSame('themes/duas_stacks/react/app.jsx', vite::theme_entry());

        config::set('system.stack', 'php');
        $this->assertSame('themes/duas_stacks/vue/app.js', vite::theme_entry(), 'Stack php não filtra: vite() com entrada própria.');
    }

    public function test_theme_entry_missing_explains_what_to_create(): void
    {
        config::set('system.theme', 'tema_vazio');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('themes/tema_vazio/vue/app.js');

        vite();
    }

    public function test_framework_root_view_is_used_without_theme_root_view(): void
    {
        $this->project_file('themes/minha_loja/vue/app.js', '');
        config::set('system.theme', 'minha_loja');
        $this->project_file('public/build/manifest.json', json_encode([
            'themes/minha_loja/vue/app.js' => ['file' => 'assets/loja-1.js', 'src' => 'themes/minha_loja/vue/app.js', 'isEntry' => true],
        ]));

        ob_start();
        inertia('Home')->send();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('<script type="module" src="http://127.0.0.1/app/build/assets/loja-1.js"></script>', $html);
        $this->assertMatchesRegularExpression('#<div id="app" data-mucrm="[^"]*"></div>#', $html);
        $this->assertStringNotContainsString('window.MUCRM', $html);
        $this->assertStringNotContainsString('"routes"', $html);
        $this->assertStringNotContainsString('&quot;routes&quot;', $html);
        $this->assertStringContainsString('<script data-page="app" type="application/json">', $html);
    }

    /** @return array{socket: resource, port: int} */
    private function fake_dev_server(): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        $this->assertIsResource($socket, $message);

        $name = (string) stream_socket_get_name($socket, false);

        return ['socket' => $socket, 'port' => (int) substr($name, strrpos($name, ':') + 1)];
    }
}
