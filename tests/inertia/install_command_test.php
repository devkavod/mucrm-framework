<?php

namespace MUCRM\Tests\inertia;

use MUCRM\engine\console\{inertia_install_command, output};

class install_command_test extends inertia_case
{
    private const FILES = [
        'app/http/middlewares/handle_inertia_requests.php',
        'config/inertia.php',
        'themes/default/app.mucrm.php',
        'themes/default/vue/app.js',
        'themes/default/vue/app.css',
        'themes/default/vue/layouts/AppLayout.vue',
        'themes/default/vue/pages/Welcome.vue',
        'themes/default/react/app.jsx',
        'themes/default/react/app.css',
        'themes/default/react/layouts/AppLayout.jsx',
        'themes/default/react/pages/Welcome.jsx',
        'vite.config.js',
        'jsconfig.json',
        'package.json',
        '.gitignore',
        'bootstrap/app.php',
        'app/http/web/handlers/home_handler.php',
    ];

    protected function tearDown(): void
    {
        foreach (self::FILES as $file) {
            if (is_file(base_path($file))) {
                unlink(base_path($file));
            }
        }

        parent::tearDown();
    }

    private function run_install(string ...$args): array
    {
        $out  = output::buffer();
        $code = (new inertia_install_command())->handle(['mucrm', 'inertia:install', ...$args], $out);

        return [$code, implode("\n", array_column($out->lines(), 'text'))];
    }

    public function test_installs_vue_and_wires_the_project(): void
    {
        file_put_contents(base_path('.gitignore'), "/vendor/\r\n");
        $this->write('bootstrap/app.php', "<?php\n\nkernel::boot(dirname(__DIR__));\n\nreturn kernel::class;\n");
        $this->write('app/http/web/handlers/home_handler.php', "<?php\n    public function index()\n    {\n        return \$this->view('home')->title('Bem-vindo ao MUCRM');\n    }\n");
        file_put_contents(base_path('package.json'), json_encode(['name' => 'meu-app', 'devDependencies' => ['vite' => '^7.0.0']]));

        [$code, $output] = $this->run_install('vue');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("vite('themes/default/vue/app.js')", (string) file_get_contents(base_path('themes/default/app.mucrm.php')));
        $this->assertStringContainsString("mucrm({ input: 'themes/default/vue/app.js' })", (string) file_get_contents(base_path('vite.config.js')));
        $this->assertStringContainsString('"@/*": ["themes/default/vue/*"]', (string) file_get_contents(base_path('jsconfig.json')));

        $package = json_decode((string) file_get_contents(base_path('package.json')), true);
        $this->assertSame('meu-app', $package['name']);
        $this->assertSame('module', $package['type']);
        $this->assertSame(['dev' => 'vite', 'build' => 'vite build'], $package['scripts']);
        $this->assertSame('^7.0.0', $package['devDependencies']['vite'], 'Versão já escolhida não é trocada.');
        $this->assertArrayHasKey('@inertiajs/vue3', $package['devDependencies']);
        $this->assertArrayNotHasKey('react', $package['devDependencies']);

        $this->assertSame("/vendor/\r\n\r\n# Frontend (Vite)\r\n/node_modules\r\n/public/build\r\n/public/hot\r\n", file_get_contents(base_path('.gitignore')));
        $this->assertStringContainsString("kernel::middleware([\n    \MUCRM\http\middlewares\handle_inertia_requests::class,\n]);", (string) file_get_contents(base_path('bootstrap/app.php')));
        $this->assertStringContainsString("return inertia('Welcome', [", (string) file_get_contents(base_path('app/http/web/handlers/home_handler.php')));

        foreach (['themes/default/app.mucrm.php', 'app/http/middlewares/handle_inertia_requests.php', 'config/inertia.php'] as $php) {
            exec('php -l ' . escapeshellarg(base_path($php)), $lint, $status);
            $this->assertSame(0, $status, $php);
        }

        // Segunda execução não duplica nada e não sobrescreve sem --force.
        $before = array_map(fn ($f) => (string) @file_get_contents(base_path($f)), self::FILES);
        [$code, $output] = $this->run_install('vue');
        $after = array_map(fn ($f) => (string) @file_get_contents(base_path($f)), self::FILES);

        $this->assertSame(0, $code);
        $this->assertSame($before, $after);
        $this->assertStringContainsString('mantido  vite.config.js', $output);
    }

    public function test_react_stack_and_custom_theme(): void
    {
        [$code] = $this->run_install('react', '--theme=default');

        $this->assertSame(0, $code);
        $this->assertFileExists(base_path('themes/default/react/pages/Welcome.jsx'));
        $this->assertStringContainsString("vite('themes/default/react/app.jsx')", (string) file_get_contents(base_path('themes/default/app.mucrm.php')));

        $package = json_decode((string) file_get_contents(base_path('package.json')), true);
        $this->assertArrayHasKey('@vitejs/plugin-react', $package['devDependencies']);
        $this->assertArrayHasKey('react-dom', $package['devDependencies']);
    }

    public function test_rejects_unknown_stack_and_bad_theme(): void
    {
        $this->assertSame(1, $this->run_install('svelte')[0]);
        $this->assertSame(1, $this->run_install()[0]);
        $this->assertSame(1, $this->run_install('vue', '--theme=../x')[0]);
        $this->assertFileDoesNotExist(base_path('vite.config.js'));
    }

    private function write(string $relative, string $contents): void
    {
        if (!is_dir(dirname(base_path($relative)))) {
            mkdir(dirname(base_path($relative)), 0777, true);
        }

        file_put_contents(base_path($relative), $contents);
    }
}
