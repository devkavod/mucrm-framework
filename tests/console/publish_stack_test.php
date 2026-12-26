<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{application, publish_inertia_command};
use MUCRM\engine\core\config;
use MUCRM\engine\support\vite;
use MUCRM\Tests\support\temp_project;

/**
 * publish:stack: o mesmo projeto entregue em PHP, Vue ou React, sem recriar nada.
 */
class publish_stack_test extends console_case
{
    private const SYSTEM = "<?php\n\nreturn [\n    'theme' => 'default',\n    'stack' => 'vue',\n];\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->put('config/system.php', self::SYSTEM);
        config::set('system.theme', 'default');
        config::set('system.stack', 'vue');
    }

    /** @return array{0: int, 1: string} */
    private function publish(string ...$args): array
    {
        return $this->run_command(publish_inertia_command::class, 'publish:stack', ...$args);
    }

    private function publish_vue_project(): void
    {
        [$code, $output] = $this->run_command(publish_inertia_command::class, 'publish:inertia', 'vue');
        $this->assertSame(0, $code, $output);
    }

    public function test_adds_react_to_a_vue_project_without_changing_the_site(): void
    {
        $this->publish_vue_project();
        $entry  = $this->read('themes/default/vue/app.js');
        $config = $this->read('config/system.php');

        [$code, $output] = $this->publish('--react');

        $this->assertSame(0, $code, $output);
        $this->assertFileExists(base_path('themes/default/react/app.jsx'));
        $this->assertSame($entry, $this->read('themes/default/vue/app.js'));
        $this->assertSame($config, $this->read('config/system.php'), 'a stack em uso não muda');

        // Um plugin de cada, e o mucrm() continua primeiro.
        $vite = $this->read('vite.config.js');
        $this->assertSame(1, substr_count($vite, "import vue from '@vitejs/plugin-vue'"));
        $this->assertSame(1, substr_count($vite, "import react from '@vitejs/plugin-react'"));
        $this->assertMatchesRegularExpression('/mucrm\(\),[^\n]*\n\s+react\(\),\n\s+vue\(\),/', $vite);

        $editor = json_decode($this->read('jsconfig.json'), true)['compilerOptions'];
        $this->assertSame(['themes/default/vue/*', 'themes/default/react/*'], $editor['paths']['@/*']);
        $this->assertSame('react-jsx', $editor['jsx']);

        // O package.json é do projeto: o comando mostra o que falta instalar.
        $this->assertStringContainsString('@inertiajs/react@', $output);
        $this->assertStringContainsString('php mucrm publish:stack --react --theme=default --activate', $output);

        // A mesma página raiz serve as duas: vite() segue o config.
        $this->assertSame('themes/default/vue/app.js', vite::theme_entry());
        config::set('system.stack', 'react');
        $this->assertSame('themes/default/react/app.jsx', vite::theme_entry());
    }

    public function test_creates_a_theme_with_two_stacks(): void
    {
        [$code, $output] = $this->publish('--vue', '--react', '--theme=premium');

        $this->assertSame(0, $code, $output);

        foreach (['app.mucrm.php', 'vue/pages/Welcome.vue', 'react/pages/Welcome.jsx'] as $file) {
            $this->assertFileExists(base_path('themes/premium/' . $file));
        }

        $packages = json_decode($this->read('package.json'), true)['devDependencies'];
        $this->assertArrayHasKey('@inertiajs/vue3', $packages);
        $this->assertArrayHasKey('@inertiajs/react', $packages);

        $vite = $this->read('vite.config.js');
        $this->assertStringContainsString("'@vitejs/plugin-vue'", $vite);
        $this->assertStringContainsString("'@vitejs/plugin-react'", $vite);
        $this->assertSame(self::SYSTEM, $this->read('config/system.php'));
        $this->assertSame('default', config::get('system.theme'));
    }

    public function test_activate_writes_theme_and_stack(): void
    {
        [$code, $output] = $this->publish('--react', '--theme=premium', '--activate');

        $this->assertSame(0, $code, $output);
        $this->assertSame("<?php\n\nreturn [\n    'theme' => 'premium',\n    'stack' => 'react',\n];\n", $this->read('config/system.php'));
    }

    public function test_activate_writes_the_theme_in_the_env_when_the_config_reads_it(): void
    {
        $this->put('config/system.php', "<?php\n\nreturn [\n    'theme' => env('APP_THEME', 'default'),\n    'stack' => 'vue',\n];\n");
        $this->put('.env', "APP_NAME=Portal\r\nAPP_THEME=default\r\nDB_HOST=127.0.0.1\r\n");

        [$code, $output] = $this->publish('--react', '--theme=premium', '--activate');

        $this->assertSame(0, $code, $output);
        $this->assertSame("APP_NAME=Portal\r\nAPP_THEME=premium\r\nDB_HOST=127.0.0.1\r\n", $this->read('.env'));
        $this->assertSame("<?php\n\nreturn [\n    'theme' => env('APP_THEME', 'default'),\n    'stack' => 'react',\n];\n", $this->read('config/system.php'));
    }

    public function test_stack_stays_when_the_theme_could_not_be_changed(): void
    {
        $source = "<?php\n\nreturn [\n    'theme' => env('APP_THEME', 'default'),\n    'stack' => 'vue',\n];\n";
        $this->put('config/system.php', $source);

        [$code, $output] = $this->publish('--react', '--theme=premium', '--activate');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('config/system.php was not changed', $output);
        $this->assertSame($source, $this->read('config/system.php'));
    }

    public function test_php_theme_starts_from_the_default_one(): void
    {
        $this->put('themes/default/_layouts/app.mucrm.php', '<html><?= content() ?></html>');
        $this->put('themes/default/home.mucrm.php', '<h1>Início</h1>');

        [$code, $output] = $this->publish('--php', '--theme=premium');

        $this->assertSame(0, $code, $output);
        $this->assertSame('<html><?= content() ?></html>', $this->read('themes/premium/_layouts/app.mucrm.php'));
        $this->assertSame('<h1>Início</h1>', $this->read('themes/premium/home.mucrm.php'));
        $this->assertFileDoesNotExist(base_path('vite.config.js'), 'PHP não precisa do Vite');
    }

    public function test_never_overwrites(): void
    {
        $this->publish_vue_project();
        $this->put('themes/default/react/app.jsx', '// meu');
        $vite = $this->read('vite.config.js');

        [$code, $output] = $this->publish('--react');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('- themes/default/react/app.jsx', $output);
        $this->assertSame('// meu', $this->read('themes/default/react/app.jsx'));
        $this->assertSame($vite, $this->read('vite.config.js'));
        $this->assertFileDoesNotExist(base_path('themes/default/react/layouts/AppLayout.jsx'));
    }

    public function test_custom_vite_config_gets_a_hint_instead_of_a_change(): void
    {
        $this->put('vite.config.js', "export default { plugins: plugins() }\n");

        [$code, $output] = $this->publish('--react');

        $this->assertSame(0, $code, $output);
        $this->assertSame("export default { plugins: plugins() }\n", $this->read('vite.config.js'));
        $this->assertStringContainsString("note     vite.config.js: import react from '@vitejs/plugin-react'", $output);
    }

    public function test_wrong_arguments_create_nothing(): void
    {
        $calls = [[], ['--svelte'], ['react'], ['--help'], ['--react', '--theme=../fora'], ['--react', '--theme='], ['--react', '--theme:premium'], ['--vue', '--react', '--activate']];

        foreach ($calls as $args) {
            [$code, $output] = $this->publish(...$args);

            $this->assertSame(1, $code, implode(' ', $args));
            $this->assertStringContainsString('php mucrm publish:stack --vue', $output);
        }

        $this->assertFileDoesNotExist(base_path('vite.config.js'));
        $this->assertDirectoryDoesNotExist(base_path('themes/default/react'));
        $this->assertSame(self::SYSTEM, $this->read('config/system.php'));
    }

    public function test_without_theme_uses_the_active_theme_of_the_env(): void
    {
        // Em outro processo: aqui o config() já existe, e no terminal ele ainda não foi carregado.
        $root = temp_project::create('mucrm_stack_', [
            'config/system.php' => "<?php\n\nreturn [\n    'theme' => env('APP_THEME', 'default'),\n    'stack' => 'php',\n];\n",
            '.env'              => "APP_THEME=premium\n",
        ]);

        try {
            [$code, $out, $err] = temp_project::cli($root, ['publish:stack', '--vue', '--react']);

            $this->assertSame(0, $code, $out . $err);
            $this->assertStringContainsString('Vue + React added to theme premium:', $out);
            $this->assertFileExists($root . '/themes/premium/vue/app.js');
            $this->assertDirectoryDoesNotExist($root . '/themes/default');

            [$code, $out, $err] = temp_project::cli($root, ['make:page', 'clientes/lista']);
            $this->assertSame(0, $code, $out . $err);
            $this->assertStringContainsString('themes/premium/', $out);

            foreach (['vue/pages/Welcome.vue' => 'vue', 'react/pages/Welcome.jsx' => 'react'] as $file => $stack) {
                $page = (string) file_get_contents($root . '/themes/premium/' . $file);
                $this->assertStringContainsString("themes/premium/{$stack}/pages", $page);
                $this->assertStringNotContainsString('__STACK_PATH__', $page);
            }
        } finally {
            temp_project::remove($root);
        }
    }

    public function test_messages_say_which_stack_they_are_about(): void
    {
        $this->put('themes/default/_layouts/app.mucrm.php', '<html><?= content() ?></html>');
        $this->put('themes/default/home.mucrm.php', '<h1>Início</h1>');
        $this->publish('--vue', '--react', '--theme=premium');
        [, $output] = $this->publish('--php', '--vue', '--react', '--theme=outlet');

        $this->assertStringContainsString('PHP + Vue + React added to theme outlet:', $output);
        $this->assertStringContainsString('Vue Dependencies: package.json already has everything.', $output);
        $this->assertStringContainsString('React Dependencies: package.json already has everything.', $output);
    }

    public function test_command_is_registered_and_does_not_need_the_database(): void
    {
        $this->assertTrue((new application())->has('publish:stack'));
        $this->assertFalse((new application())->requires_boot('publish:stack'));
    }
}
