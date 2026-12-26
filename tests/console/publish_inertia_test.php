<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\console\{application, publish_inertia_command};
use MUCRM\engine\core\config;

class publish_inertia_test extends console_case
{
    private const SYSTEM = "<?php\r\n\r\nreturn [\r\n    // Tema ativo (pasta em themes/).\r\n    'theme' => 'default',\r\n\r\n    'debug' => true,\r\n];\r\n";

    /** @return array{0: int, 1: string} */
    private function publish(string ...$args): array
    {
        return $this->run_command(publish_inertia_command::class, 'publish:inertia', ...$args);
    }

    public function test_publishes_vue_into_the_active_theme(): void
    {
        $this->put('config/system.php', self::SYSTEM);

        [$code, $output] = $this->publish('vue');

        $this->assertSame(0, $code, $output);

        foreach (['app.mucrm.php', 'vue/app.js', 'vue/app.css', 'vue/layouts/AppLayout.vue', 'vue/pages/Welcome.vue'] as $file) {
            $this->assertFileExists(base_path('themes/default/' . $file));
        }

        $this->assertStringContainsString('<?= vite() ?>', $this->read('themes/default/app.mucrm.php'));
        $this->assertStringContainsString("resolvePage(name, import.meta.glob([", $this->read('themes/default/vue/app.js'));
        $this->assertStringContainsString('"@/*": ["themes/default/vue/*"]', $this->read('jsconfig.json'));

        // Tela branca: o script vem antes do vite() e a sessão vencida vira aviso.
        $this->assertMatchesRegularExpression('/js_recovery\(\) \?>\s+<\?= vite\(\)/', $this->read('themes/default/app.mucrm.php'));
        $this->assertStringContainsString('handleExpiredSession(router, toast.error)', $this->read('themes/default/vue/app.js'));
        $this->assertStringContainsString('mucrm(),', $this->read('vite.config.js'));

        // O layout fica na página, não no app.js.
        $this->assertStringNotContainsString('    layout:', $this->read('themes/default/vue/app.js'));
        $this->assertStringContainsString('defineOptions({ layout: AppLayout })', $this->read('themes/default/vue/pages/Welcome.vue'));

        // config/inertia.php vem junto, com a chave 'shared' para as props de toda página.
        $this->assertStringContainsString("'shared' => [", $this->read('config/inertia.php'));

        // Sem package.json, ele é criado com as dependências; nada é instalado.
        $package = json_decode($this->read('package.json'), true);
        $this->assertSame(['dev' => 'vite', 'build' => 'vite build'], $package['scripts']);
        $this->assertArrayHasKey('@inertiajs/vue3', $package['devDependencies']);
        $this->assertArrayNotHasKey('react', $package['devDependencies']);
        $this->assertDirectoryDoesNotExist(base_path('node_modules'));

        // A stack vai para o config/system.php, logo depois do tema, com o EOL do arquivo.
        $this->assertSame(
            "<?php\r\n\r\nreturn [\r\n    // Tema ativo (pasta em themes/).\r\n    'theme' => 'default',\r\n"
            . "    // View stack: php, vue or react.\r\n    'stack' => 'vue',\r\n\r\n    'debug' => true,\r\n];\r\n",
            $this->read('config/system.php')
        );
        $this->assertSame('vue', config::get('system.stack'));
        $this->assertStringContainsString("Pages: themes/default/vue/pages", $output);

        exec('php -l ' . escapeshellarg(base_path('config/system.php')), $lint, $status);
        $this->assertSame(0, $status);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function home_lines(): array
    {
        return [
            'skeleton atual'   => ["__('app.welcome')", "\r\n"],
            'skeleton antigo'  => ["'Bem-vindo ao MUCRM'", "\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('home_lines')]
    public function test_untouched_home_shows_the_welcome_page(string $title, string $eol): void
    {
        $file = 'app/http/web/handlers/home_handler.php';
        $home = "<?php\n\nclass home_handler\n{\n    public function index()\n    {\n        return \$this->view('home')->title({$title});\n    }\n}\n";
        $this->put('config/system.php', self::SYSTEM);
        $this->put($file, str_replace("\n", $eol, $home));

        [$code, $output] = $this->publish('vue');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("updated  {$file}", $output);

        $new = $this->read($file);
        $this->assertStringContainsString("\$this->title({$title});{$eol}{$eol}        return inertia('Welcome', [{$eol}            'framework' =>", $new);
        $this->assertStringNotContainsString("view('home')", $new);
        $this->assertSame(substr_count($new, "\n"), substr_count($new, $eol), 'a quebra de linha do arquivo continua');

        exec('php -l ' . escapeshellarg(base_path($file)), $lint, $status);
        $this->assertSame(0, $status);
    }

    public function test_changed_home_is_not_touched(): void
    {
        $home = "<?php\nreturn \$this->view('home', ['lojas' => 3])->title(__('app.welcome'));\n";
        $this->put('config/system.php', self::SYSTEM);
        $this->put('app/http/web/handlers/home_handler.php', $home);

        [, $output] = $this->publish('react');

        $this->assertSame($home, $this->read('app/http/web/handlers/home_handler.php'));
        $this->assertStringNotContainsString('home_handler', $output);
    }

    public function test_existing_package_json_is_not_touched(): void
    {
        $this->put('config/system.php', self::SYSTEM);
        $package = json_encode(['name' => 'meu-app', 'scripts' => ['dev' => 'vite'], 'devDependencies' => ['vite' => '^7.0.0', 'react' => '^19.0.0']]);
        $this->put('package.json', $package);
        $this->put('.gitignore', "/vendor/\n/node_modules\n");

        [$code, $output] = $this->publish('react');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('handleExpiredSession(router, toast.error)', $this->read('themes/default/react/app.jsx'));
        $this->assertSame($package, $this->read('package.json'));
        $this->assertSame("/vendor/\n/node_modules\n", $this->read('.gitignore'));
        $this->assertFileExists(base_path('themes/default/react/pages/Welcome.jsx'));

        $this->assertStringContainsString('npm install -D @tailwindcss/vite@^4.3.0 tailwindcss@^4.3.0 @inertiajs/react@^3.11.0 @vitejs/plugin-react@^6.3.0 react-dom@^19.2.0', $output);
        $this->assertStringNotContainsString(' vite@', $output, 'vite já está no package.json: não duplica.');
        $this->assertStringContainsString('"build": "vite build"', $output);
        $this->assertStringContainsString('.gitignore: add /public/build, /public/hot', $output);
    }

    public function test_existing_inertia_config_is_kept(): void
    {
        $this->put('config/system.php', self::SYSTEM);
        $this->put('config/inertia.php', "<?php return ['shared' => ['loja' => 'minha']];\n");

        [$code, $output] = $this->publish('vue');

        $this->assertSame(0, $code, $output);
        $this->assertSame("<?php return ['shared' => ['loja' => 'minha']];\n", $this->read('config/inertia.php'));
        $this->assertStringNotContainsString('config/inertia.php', $output);
    }

    public function test_existing_stack_key_is_replaced(): void
    {
        $this->put('config/system.php', "<?php\nreturn [\n    'theme' => 'default',\n    'stack' => 'php',\n];\n");

        $this->assertSame(0, $this->publish('react')[0]);
        $this->assertSame("<?php\nreturn [\n    'theme' => 'default',\n    'stack' => 'react',\n];\n", $this->read('config/system.php'));
    }

    public function test_stack_is_written_in_a_config_that_reads_the_env(): void
    {
        $this->put('config/system.php', "<?php\nreturn [\n    'theme' => env('APP_THEME', 'default'),\n    'stack' => 'php',\n];\n");
        $this->put('.env', "APP_THEME=default\r\nDB_HOST=127.0.0.1\r\n");

        [$code, $output] = $this->publish('vue');

        $this->assertSame(0, $code, $output);
        $this->assertSame("<?php\nreturn [\n    'theme' => env('APP_THEME', 'default'),\n    'stack' => 'vue',\n];\n", $this->read('config/system.php'));
        $this->assertSame("APP_THEME=default\r\nDB_HOST=127.0.0.1\r\n", $this->read('.env'));
        $this->assertSame('vue', config::get('system.stack'));
    }

    public function test_nothing_changes_when_a_file_exists(): void
    {
        $this->put('config/system.php', self::SYSTEM);
        $this->put('vite.config.js', '// meu');
        $this->put('themes/default/php/app.mucrm.php', 'minha root view');

        [$code, $output] = $this->publish('vue');

        $this->assertSame(1, $code);
        $this->assertStringStartsWith('Could not generate the files.', $output);
        $this->assertStringContainsString('- vite.config.js', $output);
        $this->assertStringContainsString('- themes/default/php/app.mucrm.php', $output);
        $this->assertStringEndsWith('No file was changed.', $output);

        $this->assertSame('// meu', $this->read('vite.config.js'));
        $this->assertSame(self::SYSTEM, $this->read('config/system.php'));
        $this->assertFileDoesNotExist(base_path('themes/default/vue/app.js'));
        $this->assertFileDoesNotExist(base_path('package.json'));
    }

    public function test_publishes_into_custom_active_theme(): void
    {
        $this->put('config/system.php', self::SYSTEM);
        config::set('system.theme', 'loja');

        $this->assertSame(0, $this->publish('vue')[0]);
        $this->assertFileExists(base_path('themes/loja/vue/pages/Welcome.vue'));
        $this->assertStringContainsString('"@/*": ["themes/loja/vue/*"]', $this->read('jsconfig.json'));
    }

    public function test_config_file(): void
    {
        [$code, $output] = $this->publish('--config');

        $this->assertSame(0, $code, $output);
        $config = require base_path('config/inertia.php');
        $this->assertSame('app', $config['root_view']);

        [$code, $output] = $this->publish('--config');
        $this->assertSame(1, $code, 'Não sobrescreve a config.');
        $this->assertStringContainsString('- config/inertia.php', $output);
    }

    public function test_invalid_arguments(): void
    {
        $this->assertSame(1, $this->publish()[0]);
        $this->assertSame(1, $this->publish('svelte')[0]);
        $this->assertSame(1, $this->publish('vue', '--force')[0]);
        $this->assertFileDoesNotExist(base_path('vite.config.js'));
    }

    public function test_old_command_names_still_work(): void
    {
        $this->put('config/system.php', self::SYSTEM);
        $app = new application();

        $this->assertTrue($app->has('publish:inertia'));
        $this->assertFalse($app->requires_boot('publish:inertia'));

        $out = \MUCRM\engine\console\output::buffer();
        $this->assertSame(0, $app->run(['mucrm', 'inertia:install', 'vue'], $out));
        $this->assertFileExists(base_path('themes/default/vue/app.js'));

        unlink(base_path('config/inertia.php'));

        $out = \MUCRM\engine\console\output::buffer();
        $this->assertSame(0, $app->run(['mucrm', 'inertia:publish', '--config'], $out));
        $this->assertFileExists(base_path('config/inertia.php'));
    }
}
