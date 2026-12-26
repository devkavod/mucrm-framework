<?php

namespace MUCRM\Tests\console;

use MUCRM\engine\foundation\autoload_runtime;
use MUCRM\engine\support\config\config;
use PHPUnit\Framework\TestCase;

/**
 * cache:compile em produção: um arquivo de config com fn () => ... (ex.: 'shared' do
 * config/inertia.php) fica fora do cache e continua sendo lido de config/.
 */
class config_cache_test extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mucrm_config_cache_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/config', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['storage/framework/cache/config.php', 'storage/framework/cache/routes.php', 'config/system.php', 'config/inertia.php'] as $file) {
            @unlink($this->root . '/' . $file);
        }

        foreach (['storage/framework/cache', 'storage/framework', 'storage', 'config'] as $dir) {
            @rmdir($this->root . '/' . $dir);
        }

        @rmdir($this->root);

        config::load(base_path('config'));
    }

    public function test_config_files_with_closures_stay_out_of_the_cache(): void
    {
        file_put_contents($this->root . '/config/system.php', "<?php return ['environment' => 'production'];\n");
        file_put_contents($this->root . '/config/inertia.php', "<?php return ['shared' => ['menu' => fn () => ['Celulares']]];\n");

        autoload_runtime::compile_cache($this->root);

        $cached = require $this->root . '/storage/framework/cache/config.php';

        $this->assertSame(['environment' => 'production'], $cached['system']);
        $this->assertArrayNotHasKey('inertia', $cached);
        $this->assertContains('inertia', $cached['__skipped']);
        $this->assertSame([], glob($this->root . '/storage/framework/cache/*.tmp'), 'o arquivo temporário não fica para trás');
    }

    public function test_file_with_a_closure_is_still_read_when_the_cache_is_used(): void
    {
        file_put_contents($this->root . '/config/system.php', "<?php return ['environment' => 'production', 'name' => 'do cache'];\n");
        file_put_contents($this->root . '/config/inertia.php', "<?php return ['shared' => ['menu' => fn () => ['Celulares']]];\n");
        autoload_runtime::compile_cache($this->root);

        // Prova de que 'system' vem do cache e 'inertia' vem do arquivo.
        file_put_contents($this->root . '/config/system.php', "<?php return ['environment' => 'production', 'name' => 'do arquivo'];\n");

        $base = new \ReflectionProperty(autoload_runtime::class, 'basePath');
        $old  = $base->isInitialized() ? $base->getValue() : null;
        $app  = \MUCRM\engine\core\config::all();
        $test = getenv('APP_ENV');

        try {
            // Em teste o cache nunca é lido.
            putenv('APP_ENV');
            unset($_ENV['APP_ENV']);
            config::set('inertia', null);
            $base->setValue(null, $this->root);
            (new \ReflectionMethod(autoload_runtime::class, 'load_configurations'))->invoke(null);

            foreach ([config::class, \MUCRM\engine\core\config::class] as $config) {
                $this->assertSame('do cache', $config::get('system.name'));
                $this->assertSame(['Celulares'], ($config::get('inertia.shared.menu'))());
                $this->assertNull($config::get('__skipped'));
            }
        } finally {
            $test === false ?: putenv('APP_ENV=' . $test);
            $base->setValue(null, $old ?? $this->root);

            foreach ($app as $key => $value) {
                \MUCRM\engine\core\config::set($key, $value);
            }

            \MUCRM\engine\core\config::set('inertia', $app['inertia'] ?? null);
            \MUCRM\engine\core\config::set('system', $app['system'] ?? null);
        }
    }

    public function test_route_cache_with_a_missing_file_is_ignored(): void
    {
        mkdir($this->root . '/storage/framework/cache', 0777, true);
        file_put_contents($this->root . '/storage/framework/cache/routes.php', "<?php return ['/release/antigo/routes/web.php'];");
        $environment = config('system.environment');
        \MUCRM\engine\core\config::set('system.environment', 'production');

        try {
            $this->assertFalse(autoload_runtime::load_cached_routes($this->root));
        } finally {
            \MUCRM\engine\core\config::set('system.environment', $environment);
        }
    }
}
