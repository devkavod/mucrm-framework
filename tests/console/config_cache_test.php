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
    }
}
